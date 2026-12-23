<?php

declare(strict_types=1);

namespace GlpiPlugin\Slatelemetry;

use Calendar;
use CommonITILObject;
use DateTimeImmutable;
use Entity;
use LevelAgreement;
use OLA;
use SLA;

final class SlaCalculator
{
    /**
     * Executa a análise (só leitura) de SLA (TTR/TTO) e OLA (TTR/TTO) de um ticket.
     *
     * @param array<string, mixed> $ticketFields
     * @param ?list<string> $onlyAgreements Lista opcional de acordos a avaliar (ex.: ['sla_ttr'])
     * @param ?array{valid:bool, transitions:list<array{id:int, date_mod:string, old_value:int, new_value:int}>, invalid_rows:int} $preloadedTransitionData
     * @param ?array<string, array<string, mixed>> $agreementCache Cache em memória opcional para modo batch
     * @return array{
     *   agreements: array<string, array<string, mixed>>,
     *   transitions: list<array{id:int, date_mod:string, old_value:int, new_value:int}>,
     *   transitions_valid: bool,
     *   base_timeline: array{
     *     valid: bool,
     *     intervals: list<array{status:int, start:string, end:string, wall_seconds:?int, role:string, ongoing:bool}>,
     *     active_wall_seconds: ?int,
     *     waiting_wall_seconds: ?int
     *   }
     * }
     */
    public static function analyze(
        array $ticketFields,
        string $analysisTime,
        ?array $onlyAgreements = null,
        ?array $preloadedTransitionData = null,
        ?array &$agreementCache = null
    ): array {
        $ticketId       = (int) ($ticketFields['id'] ?? 0);
        $entitiesId     = (int) ($ticketFields['entities_id'] ?? 0);
        $transitionData = $preloadedTransitionData ?? (
            $ticketId > 0
                ? self::fetchStatusTransitions($ticketId)
                : ['valid' => true, 'transitions' => [], 'invalid_rows' => 0]
        );
        $transitions    = $transitionData['transitions'];
        $baseTimeline   = self::buildBaseTimeline(
            $ticketFields,
            $transitions,
            $analysisTime,
            $transitionData['valid']
        );

        $definitions = [
            'sla_ttr' => [
                'key'            => 'sla_ttr',
                'label'          => 'SLA TTR (Resolução)',
                'class'          => SLA::class,
                'mode'           => 'ttr',
                'id_field'       => 'slas_id_ttr',
                'deadline_field' => 'time_to_resolve',
                'begin_field'    => 'date',
                'waiting_field'  => 'sla_waiting_duration',
            ],
            'sla_tto' => [
                'key'            => 'sla_tto',
                'label'          => 'SLA TTO (Atendimento)',
                'class'          => SLA::class,
                'mode'           => 'tto',
                'id_field'       => 'slas_id_tto',
                'deadline_field' => 'time_to_own',
                'begin_field'    => 'date',
                'waiting_field'  => null,
            ],
            'ola_ttr' => [
                'key'            => 'ola_ttr',
                'label'          => 'OLA TTR (Resolução Interna)',
                'class'          => OLA::class,
                'mode'           => 'ttr',
                'id_field'       => 'olas_id_ttr',
                'deadline_field' => 'internal_time_to_resolve',
                'begin_field'    => 'ola_ttr_begin_date',
                'waiting_field'  => 'ola_waiting_duration',
            ],
            'ola_tto' => [
                'key'            => 'ola_tto',
                'label'          => 'OLA TTO (Atendimento Interno)',
                'class'          => OLA::class,
                'mode'           => 'tto',
                'id_field'       => 'olas_id_tto',
                'deadline_field' => 'internal_time_to_own',
                'begin_field'    => 'ola_tto_begin_date',
                'waiting_field'  => null,
            ],
        ];

        $agreements = [];
        foreach ($definitions as $key => $def) {
            if ($onlyAgreements !== null && !in_array($key, $onlyAgreements, true)) {
                continue;
            }

            $agreementId = (int) ($ticketFields[$def['id_field']] ?? 0);
            $cacheKey    = $def['class'] . ':' . $agreementId . ':' . $entitiesId;

            if ($agreementCache !== null && array_key_exists($cacheKey, $agreementCache)) {
                $info = $agreementCache[$cacheKey];
            } else {
                $info = self::fetchAgreementInfo($def['class'], $agreementId, $entitiesId, $def['label']);
                if ($agreementCache !== null) {
                    $agreementCache[$cacheKey] = $info;
                }
            }

            $beginDate = self::resolveBeginDate($ticketFields, $def['begin_field']);

            if ($def['mode'] === 'ttr') {
                $timeline   = self::buildAgreementTimeline($baseTimeline, $info, $beginDate);
                $evaluation = self::evaluateTtr($ticketFields, $timeline, $info, $beginDate, $def['deadline_field'], $analysisTime);
            } else {
                $timeline   = null;
                $evaluation = self::evaluateTto($ticketFields, $info, $beginDate, $def['deadline_field'], $analysisTime);
            }

            $agreements[$key] = [
                'key'            => $key,
                'label'          => $def['label'],
                'mode'           => $def['mode'],
                'begin_date'     => $beginDate,
                'deadline_field' => $def['deadline_field'],
                'waiting_field'  => $def['waiting_field'],
                'info'           => $info,
                'timeline'       => $timeline,
                'evaluation'     => $evaluation,
            ];
        }

        return [
            'agreements'        => $agreements,
            'transitions'       => $transitions,
            'transitions_valid' => $transitionData['valid'],
            'base_timeline'     => $baseTimeline,
        ];
    }

    /**
     * Ingestão só de leitura para um ticket: delega na leitura em lote.
     *
     * @return array{
     *   valid: bool,
     *   transitions: list<array{id:int, date_mod:string, old_value:int, new_value:int}>,
     *   invalid_rows: int
     * }
     */
    public static function fetchStatusTransitions(int $ticketId): array
    {
        if ($ticketId <= 0) {
            return ['valid' => true, 'transitions' => [], 'invalid_rows' => 0];
        }

        $batch = self::fetchStatusTransitionsBatch([$ticketId]);
        return $batch[$ticketId] ?? ['valid' => true, 'transitions' => [], 'invalid_rows' => 0];
    }

    /**
     * Ingestão em lote (só leitura) das transições de estado em glpi_logs para vários tickets.
     *
     * @param list<int> $ticketIds
     * @return array<int, array{
     *   valid: bool,
     *   transitions: list<array{id:int, date_mod:string, old_value:int, new_value:int}>,
     *   invalid_rows: int
     * }>
     */
    public static function fetchStatusTransitionsBatch(array $ticketIds): array
    {
        global $DB;

        $uniqueIds = array_values(array_unique(array_filter(
            array_map('intval', $ticketIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($uniqueIds === []) {
            return [];
        }

        $result = [];
        foreach (array_chunk($uniqueIds, 500) as $chunk) {
            $iterator = $DB->request([
                'SELECT' => ['id', 'items_id', 'date_mod', 'old_value', 'new_value'],
                'FROM'   => 'glpi_logs',
                'WHERE'  => [
                    'itemtype'         => 'Ticket',
                    'items_id'         => $chunk,
                    'id_search_option' => 12,
                    'linked_action'    => 0,
                ],
                'ORDER'  => ['items_id ASC', 'date_mod ASC', 'id ASC'],
            ]);

            $grouped = self::groupTransitionRows($iterator, $chunk);
            foreach ($grouped as $tid => $data) {
                $result[$tid] = $data;
            }
        }

        return $result;
    }

    /**
     * Agrupa e valida linhas de glpi_logs por ticket (fail-closed isolado por ticket).
     *
     * @param iterable<array<string, mixed>> $rows
     * @param list<int> $ticketIds
     * @return array<int, array{
     *   valid: bool,
     *   transitions: list<array{id:int, date_mod:string, old_value:int, new_value:int}>,
     *   invalid_rows: int
     * }>
     */
    public static function groupTransitionRows(iterable $rows, array $ticketIds = []): array
    {
        $grouped = [];
        foreach ($ticketIds as $id) {
            $tid = (int) $id;
            if ($tid > 0) {
                $grouped[$tid] = [
                    'valid'        => true,
                    'transitions'  => [],
                    'invalid_rows' => 0,
                ];
            }
        }

        foreach ($rows as $row) {
            $tid = (int) ($row['items_id'] ?? 0);
            if ($tid <= 0) {
                continue;
            }
            if (!isset($grouped[$tid])) {
                $grouped[$tid] = [
                    'valid'        => true,
                    'transitions'  => [],
                    'invalid_rows' => 0,
                ];
            }

            $dateMod = (string) ($row['date_mod'] ?? '');
            if (
                !is_numeric($row['old_value'] ?? null)
                || !is_numeric($row['new_value'] ?? null)
                || self::parseDateTime($dateMod) === null
            ) {
                $grouped[$tid]['invalid_rows']++;
                $grouped[$tid]['valid']       = false;
                $grouped[$tid]['transitions'] = [];
                continue;
            }

            if ($grouped[$tid]['valid']) {
                $grouped[$tid]['transitions'][] = [
                    'id'        => (int) ($row['id'] ?? 0),
                    'date_mod'  => $dateMod,
                    'old_value' => (int) $row['old_value'],
                    'new_value' => (int) $row['new_value'],
                ];
            }
        }

        return $grouped;
    }

    /**
     * Carrega um SLA ou OLA (LevelAgreement) e resolve o respetivo calendário.
     *
     * @param class-string<LevelAgreement> $agreementClass
     * @return array{
     *   has_agreement: bool,
     *   supported: bool,
     *   id: int,
     *   name: string,
     *   object: ?LevelAgreement,
     *   duration_seconds: ?int,
     *   definition_time: string,
     *   work_in_days: bool,
     *   calendar_id: int,
     *   calendar_name: string,
     *   unsupported_reason: ?string
     * }
     */
    public static function fetchAgreementInfo(
        string $agreementClass,
        int $agreementId,
        int $entitiesId,
        string $label
    ): array {
        if ($agreementId <= 0) {
            return [
                'has_agreement'      => false,
                'supported'          => false,
                'id'                 => 0,
                'name'               => '',
                'object'             => null,
                'duration_seconds'   => null,
                'definition_time'    => '',
                'work_in_days'       => false,
                'calendar_id'        => 0,
                'calendar_name'      => 'sem dados',
                'unsupported_reason' => 'Sem ' . $label . ' associado',
            ];
        }

        $agreement = new $agreementClass();
        if (!$agreement->getFromDB($agreementId)) {
            return [
                'has_agreement'      => false,
                'supported'          => false,
                'id'                 => $agreementId,
                'name'               => '',
                'object'             => null,
                'duration_seconds'   => null,
                'definition_time'    => '',
                'work_in_days'       => false,
                'calendar_id'        => 0,
                'calendar_name'      => 'sem dados',
                'unsupported_reason' => $label . ' não encontrado (ID ' . $agreementId . ')',
            ];
        }

        $definitionTime    = (string) ($agreement->fields['definition_time'] ?? '');
        $useTicketCalendar = (int) ($agreement->fields['use_ticket_calendar'] ?? 0);
        $durationSeconds   = (int) $agreement->getTime();
        $workInDays        = in_array($definitionTime, ['day', 'month'], true);

        if ($useTicketCalendar === 1) {
            $entityCalendarId = (int) Entity::getUsedConfig(
                'calendars_strategy',
                $entitiesId,
                'calendars_id',
                0
            );
            $agreement->setTicketCalendar($entityCalendarId);
        }

        $calendarId        = (int) ($agreement->fields['calendars_id'] ?? 0);
        $calendarSuffix    = $useTicketCalendar === 1 ? ' [herdado da entidade]' : '';
        $supported         = false;
        $unsupportedReason = null;
        $calendarName      = '24x7 (sem calendário)' . $calendarSuffix;

        if (!in_array($definitionTime, ['minute', 'hour', 'day', 'month'], true) || $durationSeconds <= 0) {
            $unsupportedReason = 'Unidade não suportada (' . $definitionTime . ')';
        } elseif ($calendarId === 0) {
            $supported = true;
        } else {
            $cal = new Calendar();
            if ($cal->getFromDB($calendarId) && $cal->hasAWorkingDay()) {
                $supported    = true;
                $calendarName = (string) ($cal->fields['name'] ?? ('ID ' . $calendarId))
                    . ' (ID ' . $calendarId . ')'
                    . $calendarSuffix;
            } else {
                $unsupportedReason = 'Calendário inválido ou sem dias úteis (ID ' . $calendarId . ')';
                $calendarName      = 'ID ' . $calendarId . ' (inválido)' . $calendarSuffix;
            }
        }

        return [
            'has_agreement'      => true,
            'supported'          => $supported,
            'id'                 => $agreementId,
            'name'               => (string) ($agreement->fields['name'] ?? ''),
            'object'             => $supported ? $agreement : null,
            'duration_seconds'   => $durationSeconds > 0 ? $durationSeconds : null,
            'definition_time'    => $definitionTime,
            'work_in_days'       => $workInDays,
            'calendar_id'        => $calendarId,
            'calendar_name'      => $calendarName,
            'unsupported_reason' => $unsupportedReason,
        ];
    }

    /**
     * Linha temporal base de estados (relógio corrido) a partir da abertura do ticket.
     *
     * @param array<string, mixed> $ticketFields
     * @param list<array{id:int, date_mod:string, old_value:int, new_value:int}> $transitions
     * @return array{
     *   valid: bool,
     *   intervals: list<array{status:int, start:string, end:string, wall_seconds:?int, role:string, ongoing:bool}>,
     *   active_wall_seconds: ?int,
     *   waiting_wall_seconds: ?int
     * }
     */
    public static function buildBaseTimeline(
        array $ticketFields,
        array $transitions,
        string $analysisTime,
        bool $transitionsValid = true
    ): array {
        $openDate = (string) ($ticketFields['date'] ?? '');
        if (
            !$transitionsValid
            || $openDate === ''
            || self::parseDateTime($openDate) === null
            || self::parseDateTime($analysisTime) === null
        ) {
            return [
                'valid'                => false,
                'intervals'            => [],
                'active_wall_seconds'  => null,
                'waiting_wall_seconds' => null,
            ];
        }

        $currentStatus   = $transitions !== [] ? $transitions[0]['old_value'] : (int) ($ticketFields['status'] ?? 0);
        $cursorStart     = $openDate;
        $intervals       = [];
        $activeWallSecs  = 0;
        $waitingWallSecs = 0;
        $hasInvalidSpan  = false;

        foreach ($transitions as $tr) {
            $wallSeconds = self::diffSeconds($cursorStart, $tr['date_mod']);
            $role        = self::classifyIntervalStatus($currentStatus, $tr['new_value']);

            if ($wallSeconds === null || $wallSeconds < 0) {
                $hasInvalidSpan = true;
                $wallSeconds    = null;
            } elseif ($role === 'active') {
                $activeWallSecs += $wallSeconds;
            } elseif (self::isWaitingRole($role)) {
                $waitingWallSecs += $wallSeconds;
            }

            $intervals[] = [
                'status'       => $currentStatus,
                'start'        => $cursorStart,
                'end'          => $tr['date_mod'],
                'wall_seconds' => $wallSeconds,
                'role'         => $role,
                'ongoing'      => false,
            ];

            $currentStatus = $tr['new_value'];
            $cursorStart   = $tr['date_mod'];
        }

        $finalRole = self::classifyIntervalStatus($currentStatus, null);
        $finalWall = self::diffSeconds($cursorStart, $analysisTime);

        if ($finalWall === null || $finalWall < 0) {
            $hasInvalidSpan = true;
            $finalWall      = null;
        } elseif ($finalRole === 'active') {
            $activeWallSecs += $finalWall;
        } elseif (self::isWaitingRole($finalRole)) {
            $waitingWallSecs += $finalWall;
        }

        $intervals[] = [
            'status'       => $currentStatus,
            'start'        => $cursorStart,
            'end'          => $analysisTime,
            'wall_seconds' => $finalWall,
            'role'         => $finalRole,
            'ongoing'      => true,
        ];

        return [
            'valid'                => !$hasInvalidSpan,
            'intervals'            => $intervals,
            'active_wall_seconds'  => $hasInvalidSpan ? null : $activeWallSecs,
            'waiting_wall_seconds' => $hasInvalidSpan ? null : $waitingWallSecs,
        ];
    }

    /**
     * Projeta a linha temporal de estados no calendário e na data de início de um acordo TTR (SLA ou OLA).
     *
     * @param array{valid:bool, intervals:list<array{status:int, start:string, end:string, wall_seconds:?int, role:string, ongoing:bool}>} $baseTimeline
     * @param array{has_agreement:bool, supported:bool, object:?LevelAgreement} $info
     * @return array{
     *   valid: bool,
     *   intervals: list<array{status:int, start:string, end:string, wall_seconds:?int, agreement_seconds:?int, role:string, ongoing:bool}>,
     *   active_wall_seconds: ?int,
     *   waiting_wall_seconds: ?int,
     *   active_agreement_seconds: ?int,
     *   waiting_agreement_seconds: ?int
     * }
     */
    private static function buildAgreementTimeline(
        array $baseTimeline,
        array $info,
        string $beginDate
    ): array {
        $object = $info['object'];
        if (!$baseTimeline['valid'] || $beginDate === '' || self::parseDateTime($beginDate) === null) {
            return [
                'valid'                     => false,
                'intervals'                 => [],
                'active_wall_seconds'       => null,
                'waiting_wall_seconds'      => null,
                'active_agreement_seconds'  => null,
                'waiting_agreement_seconds' => null,
            ];
        }

        $intervals        = [];
        $activeWallSecs   = 0;
        $waitingWallSecs  = 0;
        $activeAgreeSecs  = 0;
        $waitingAgreeSecs = 0;

        foreach ($baseTimeline['intervals'] as $span) {
            if ($span['end'] < $beginDate) {
                continue;
            }
            $effStart  = $span['start'] < $beginDate ? $beginDate : $span['start'];
            $wallSecs  = self::diffSeconds($effStart, $span['end']);
            $agreeSecs = ($object instanceof LevelAgreement)
                ? (int) $object->getActiveTimeBetween($effStart, $span['end'])
                : null;

            if ($wallSecs !== null && $wallSecs >= 0) {
                if ($span['role'] === 'active') {
                    $activeWallSecs += $wallSecs;
                    if ($agreeSecs !== null) {
                        $activeAgreeSecs += $agreeSecs;
                    }
                } elseif (self::isWaitingRole($span['role'])) {
                    $waitingWallSecs += $wallSecs;
                    if ($agreeSecs !== null) {
                        $waitingAgreeSecs += $agreeSecs;
                    }
                }
            }

            $intervals[] = [
                'status'            => $span['status'],
                'start'             => $effStart,
                'end'               => $span['end'],
                'wall_seconds'      => $wallSecs,
                'agreement_seconds' => $agreeSecs,
                'role'              => $span['role'],
                'ongoing'           => $span['ongoing'],
            ];
        }

        $hasCalc = $object instanceof LevelAgreement;

        return [
            'valid'                     => $intervals !== [],
            'intervals'                 => $intervals,
            'active_wall_seconds'       => $activeWallSecs,
            'waiting_wall_seconds'      => $waitingWallSecs,
            'active_agreement_seconds'  => $hasCalc ? $activeAgreeSecs : null,
            'waiting_agreement_seconds' => $hasCalc ? $waitingAgreeSecs : null,
        ];
    }

    /**
     * Avaliação de um acordo TTR (SLA TTR ou OLA TTR) a partir dos estados reconstruídos.
     *
     * @param array<string, mixed> $ticketFields
     * @param array<string, mixed> $timeline
     * @param array<string, mixed> $info
     * @return array<string, mixed>
     */
    private static function evaluateTtr(
        array $ticketFields,
        array $timeline,
        array $info,
        string $beginDate,
        string $deadlineField,
        string $analysisTime
    ): array {
        $object = $info['object'];
        if (!$info['has_agreement'] || !$info['supported'] || !($object instanceof LevelAgreement) || $info['duration_seconds'] === null) {
            return [
                'status_note'          => (string) ($info['unsupported_reason'] ?? 'sem dados'),
                'active_seconds'       => null,
                'active_wall_seconds'  => null,
                'waiting_seconds'      => null,
                'margin_seconds'       => null,
                'calculated_deadline'  => null,
                'deadline_label'       => 'sem dados',
                'glpi_deadline'        => (string) ($ticketFields[$deadlineField] ?? ''),
                'diff_vs_glpi_seconds' => null,
            ];
        }

        if (
            !$timeline['valid']
            || $timeline['active_agreement_seconds'] === null
            || $timeline['waiting_agreement_seconds'] === null
            || $timeline['intervals'] === []
        ) {
            return [
                'status_note'          => 'Historial de estados incompleto ou inválido (glpi_logs)',
                'active_seconds'       => null,
                'active_wall_seconds'  => null,
                'waiting_seconds'      => null,
                'margin_seconds'       => null,
                'calculated_deadline'  => null,
                'deadline_label'       => 'sem dados',
                'glpi_deadline'        => (string) ($ticketFields[$deadlineField] ?? ''),
                'diff_vs_glpi_seconds' => null,
            ];
        }

        $glpiDeadline       = (string) ($ticketFields[$deadlineField] ?? '');
        $intervalCount      = count($timeline['intervals']);
        $lastInterval       = $timeline['intervals'][$intervalCount - 1];
        $lastRole           = $lastInterval['role'];
        $calculatedDeadline = null;
        $diffVsGlpi         = null;

        $completedWaiting = $timeline['waiting_agreement_seconds'];
        if (self::isWaitingRole($lastRole) && $lastInterval['agreement_seconds'] !== null) {
            $completedWaiting -= $lastInterval['agreement_seconds'];
        }

        $computed     = $object->computeDate($beginDate, $completedWaiting);
        $baseDeadline = is_string($computed) && $computed !== '' ? $computed : null;

        if ($info['work_in_days'] && $baseDeadline !== null) {
            $refTime = $analysisTime;
            if ($lastRole === 'terminal') {
                $refTime = $lastInterval['start'];
                for ($i = $intervalCount - 2; $i >= 0; $i--) {
                    if ($timeline['intervals'][$i]['role'] === 'terminal') {
                        $refTime = $timeline['intervals'][$i]['start'];
                    } else {
                        break;
                    }
                }
            } elseif (self::isWaitingRole($lastRole)) {
                $refTime = $lastInterval['start'];
            }

            if ($refTime <= $baseDeadline) {
                $marginSeconds = (int) $object->getActiveTimeBetween($refTime, $baseDeadline);
            } else {
                $marginSeconds = -1 * (int) $object->getActiveTimeBetween($baseDeadline, $refTime);
            }
        } else {
            $marginSeconds = $info['duration_seconds'] - $timeline['active_agreement_seconds'];
        }

        if ($lastRole === 'terminal') {
            $calculatedDeadline = $baseDeadline;
            $statusNote         = $marginSeconds >= 0 ? 'Cumprido' : 'Fora do prazo';
            $deadlineLabel      = $baseDeadline !== null ? $baseDeadline . ' (' . $statusNote . ')' : $statusNote;
        } elseif (self::isWaitingRole($lastRole)) {
            if ($marginSeconds >= 0) {
                $statusNote    = 'Suspenso (em pausa)';
                $deadlineLabel = 'Suspenso (prazo anterior à pausa: ' . ($baseDeadline ?? 'sem dados') . ')';
            } else {
                $calculatedDeadline = $baseDeadline;
                $statusNote         = 'Suspenso (prazo já excedido antes da pausa)';
                $deadlineLabel      = $baseDeadline !== null ? $baseDeadline . ' (excedido antes da pausa)' : 'sem dados';
            }
        } else {
            $calculatedDeadline = $baseDeadline;
            $statusNote         = $marginSeconds >= 0 ? 'Em curso (dentro do prazo)' : 'Em curso (fora do prazo)';
            $deadlineLabel      = $calculatedDeadline ?? 'sem dados';
        }

        if ($calculatedDeadline !== null && $glpiDeadline !== '') {
            $diffVsGlpi = self::diffSeconds($glpiDeadline, $calculatedDeadline);
        }

        return [
            'status_note'          => $statusNote,
            'active_seconds'       => $timeline['active_agreement_seconds'],
            'active_wall_seconds'  => $timeline['active_wall_seconds'],
            'waiting_seconds'      => $timeline['waiting_agreement_seconds'],
            'margin_seconds'       => $marginSeconds,
            'calculated_deadline'  => $calculatedDeadline,
            'deadline_label'       => $deadlineLabel,
            'glpi_deadline'        => $glpiDeadline,
            'diff_vs_glpi_seconds' => $diffVsGlpi,
        ];
    }

    /**
     * Avaliação de um acordo TTO (SLA TTO ou OLA TTO).
     * TTO não suspende em Pending e fecha com takeintoaccountdate.
     *
     * @param array<string, mixed> $ticketFields
     * @param array<string, mixed> $info
     * @return array<string, mixed>
     */
    private static function evaluateTto(
        array $ticketFields,
        array $info,
        string $beginDate,
        string $deadlineField,
        string $analysisTime
    ): array {
        $object       = $info['object'];
        $glpiDeadline = (string) ($ticketFields[$deadlineField] ?? '');

        if (!$info['has_agreement'] || !$info['supported'] || !($object instanceof LevelAgreement) || $info['duration_seconds'] === null) {
            return [
                'status_note'          => (string) ($info['unsupported_reason'] ?? 'sem dados'),
                'active_seconds'       => null,
                'active_wall_seconds'  => null,
                'waiting_seconds'      => null,
                'margin_seconds'       => null,
                'calculated_deadline'  => null,
                'deadline_label'       => 'sem dados',
                'glpi_deadline'        => $glpiDeadline,
                'diff_vs_glpi_seconds' => null,
            ];
        }

        if ($beginDate === '' || self::parseDateTime($beginDate) === null || self::parseDateTime($analysisTime) === null) {
            return [
                'status_note'          => 'Data de início inválida',
                'active_seconds'       => null,
                'active_wall_seconds'  => null,
                'waiting_seconds'      => null,
                'margin_seconds'       => null,
                'calculated_deadline'  => null,
                'deadline_label'       => 'sem dados',
                'glpi_deadline'        => $glpiDeadline,
                'diff_vs_glpi_seconds' => null,
            ];
        }

        $takeIntoAccount = (string) ($ticketFields['takeintoaccountdate'] ?? '');
        $isOwned         = $takeIntoAccount !== '' && self::parseDateTime($takeIntoAccount) !== null;
        $refTime         = $isOwned ? $takeIntoAccount : $analysisTime;

        $computed     = $object->computeDate($beginDate, 0);
        $baseDeadline = is_string($computed) && $computed !== '' ? $computed : null;

        if ($refTime > $beginDate) {
            $activeSeconds = (int) $object->getActiveTimeBetween($beginDate, $refTime);
            $activeWall    = self::diffSeconds($beginDate, $refTime);
        } else {
            $activeSeconds = 0;
            $activeWall    = 0;
        }

        if ($info['work_in_days'] && $baseDeadline !== null) {
            if ($refTime <= $baseDeadline) {
                $marginSeconds = (int) $object->getActiveTimeBetween($refTime, $baseDeadline);
            } else {
                $marginSeconds = -1 * (int) $object->getActiveTimeBetween($baseDeadline, $refTime);
            }
        } else {
            $marginSeconds = $info['duration_seconds'] - $activeSeconds;
        }

        if ($isOwned) {
            $outcome       = $marginSeconds >= 0 ? 'Cumprido' : 'Fora do prazo';
            $statusNote    = $outcome . ' (assumido em ' . $takeIntoAccount . ')';
            $deadlineLabel = $baseDeadline !== null ? $baseDeadline . ' (' . $outcome . ')' : $outcome;
        } else {
            $statusNote    = $marginSeconds >= 0 ? 'Em curso (aguarda atendimento)' : 'Em curso (fora do prazo)';
            $deadlineLabel = $baseDeadline ?? 'sem dados';
        }

        $diffVsGlpi = ($baseDeadline !== null && $glpiDeadline !== '')
            ? self::diffSeconds($glpiDeadline, $baseDeadline)
            : null;

        return [
            'status_note'          => $statusNote,
            'active_seconds'       => $activeSeconds,
            'active_wall_seconds'  => $activeWall,
            'waiting_seconds'      => null,
            'margin_seconds'       => $marginSeconds,
            'calculated_deadline'  => $baseDeadline,
            'deadline_label'       => $deadlineLabel,
            'glpi_deadline'        => $glpiDeadline,
            'diff_vs_glpi_seconds' => $diffVsGlpi,
        ];
    }

    private static function resolveBeginDate(array $ticketFields, string $beginField): string
    {
        $val = (string) ($ticketFields[$beginField] ?? '');
        if ($val !== '' && self::parseDateTime($val) !== null) {
            return $val;
        }
        return (string) ($ticketFields['date'] ?? '');
    }

    public static function classifyIntervalStatus(int $status, ?int $nextStatus = null): string
    {
        if ($status === CommonITILObject::WAITING) {
            return 'waiting';
        }
        if ($status === CommonITILObject::SOLVED) {
            if (
                $nextStatus !== null
                && $nextStatus !== CommonITILObject::SOLVED
                && $nextStatus !== CommonITILObject::CLOSED
            ) {
                return 'waiting_reopen';
            }
            return 'terminal';
        }
        if ($status === CommonITILObject::CLOSED) {
            return 'terminal';
        }
        return 'active';
    }

    public static function isWaitingRole(string $role): bool
    {
        return $role === 'waiting' || $role === 'waiting_reopen';
    }

    public static function parseDateTime(string $datetime): ?DateTimeImmutable
    {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $datetime);
        return $dt instanceof DateTimeImmutable ? $dt : null;
    }

    public static function diffSeconds(string $start, string $end): ?int
    {
        $dtStart = self::parseDateTime($start);
        $dtEnd   = self::parseDateTime($end);
        if ($dtStart === null || $dtEnd === null) {
            return null;
        }
        return $dtEnd->getTimestamp() - $dtStart->getTimestamp();
    }
}
