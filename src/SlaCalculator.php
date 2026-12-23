<?php

declare(strict_types=1);

namespace GlpiPlugin\Slatelemetry;

use Calendar;
use CommonITILObject;
use DateTimeImmutable;
use Entity;
use SLA;

final class SlaCalculator
{
    /**
     * Executa a análise completa (só leitura) de um ticket para o SLA TTR.
     *
     * @param array<string, mixed> $ticketFields
     * @return array{
     *   sla: array{
     *     has_sla: bool,
     *     supported: bool,
     *     id: int,
     *     name: string,
     *     sla_object: ?SLA,
     *     duration_seconds: ?int,
     *     definition_time: string,
     *     work_in_days: bool,
     *     calendar_id: int,
     *     calendar_name: string,
     *     unsupported_reason: ?string
     *   },
     *   timeline: array{
     *     valid: bool,
     *     intervals: list<array{status:int, start:string, end:string, wall_seconds:?int, sla_seconds:?int, role:string, ongoing:bool}>,
     *     active_wall_seconds: ?int,
     *     waiting_wall_seconds: ?int,
     *     active_sla_seconds: ?int,
     *     waiting_sla_seconds: ?int
     *   },
     *   evaluation: array{
     *     status_note: string,
     *     margin_seconds: ?int,
     *     calculated_deadline: ?string,
     *     deadline_label: string,
     *     diff_vs_glpi_seconds: ?int
     *   }
     * }
     */
    public static function analyze(array $ticketFields, string $analysisTime): array
    {
        $ticketId    = (int) ($ticketFields['id'] ?? 0);
        $entitiesId  = (int) ($ticketFields['entities_id'] ?? 0);
        $slaId       = (int) ($ticketFields['slas_id_ttr'] ?? 0);
        $slaInfo     = self::fetchSlaInfo($slaId, $entitiesId);
        $transitions = $ticketId > 0 ? self::fetchStatusTransitions($ticketId) : [];
        $timeline    = self::buildStateTimeline($ticketFields, $transitions, $slaInfo, $analysisTime);
        $evaluation  = self::evaluateSla($ticketFields, $timeline, $slaInfo, $analysisTime);

        return [
            'sla'        => $slaInfo,
            'timeline'   => $timeline,
            'evaluation' => $evaluation,
        ];
    }

    /**
     * Ingestão só de leitura: transições de estado (id_search_option = 12, linked_action = 0) em glpi_logs.
     *
     * @return list<array{id:int, date_mod:string, old_value:int, new_value:int}>
     */
    public static function fetchStatusTransitions(int $ticketId): array
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => ['id', 'date_mod', 'old_value', 'new_value'],
            'FROM'   => 'glpi_logs',
            'WHERE'  => [
                'itemtype'         => 'Ticket',
                'items_id'         => $ticketId,
                'id_search_option' => 12,
                'linked_action'    => 0,
            ],
            'ORDER'  => ['date_mod ASC', 'id ASC'],
        ]);

        $transitions = [];
        foreach ($iterator as $row) {
            if (!is_numeric($row['old_value'] ?? null) || !is_numeric($row['new_value'] ?? null)) {
                continue;
            }
            $transitions[] = [
                'id'        => (int) $row['id'],
                'date_mod'  => (string) $row['date_mod'],
                'old_value' => (int) $row['old_value'],
                'new_value' => (int) $row['new_value'],
            ];
        }

        return $transitions;
    }

    /**
     * Ingestão só de leitura: carrega SLA TTR e respetivo calendário (próprio ou herdado da entidade).
     *
     * @return array{
     *   has_sla: bool,
     *   supported: bool,
     *   id: int,
     *   name: string,
     *   sla_object: ?SLA,
     *   duration_seconds: ?int,
     *   definition_time: string,
     *   work_in_days: bool,
     *   calendar_id: int,
     *   calendar_name: string,
     *   unsupported_reason: ?string
     * }
     */
    public static function fetchSlaInfo(int $slaId, int $entitiesId): array
    {
        if ($slaId <= 0) {
            return [
                'has_sla'            => false,
                'supported'          => false,
                'id'                 => 0,
                'name'               => '',
                'sla_object'         => null,
                'duration_seconds'   => null,
                'definition_time'    => '',
                'work_in_days'       => false,
                'calendar_id'        => 0,
                'calendar_name'      => 'sem dados',
                'unsupported_reason' => 'Sem SLA TTR associado',
            ];
        }

        $sla = new SLA();
        if (!$sla->getFromDB($slaId)) {
            return [
                'has_sla'            => false,
                'supported'          => false,
                'id'                 => $slaId,
                'name'               => '',
                'sla_object'         => null,
                'duration_seconds'   => null,
                'definition_time'    => '',
                'work_in_days'       => false,
                'calendar_id'        => 0,
                'calendar_name'      => 'sem dados',
                'unsupported_reason' => 'SLA TTR não encontrado',
            ];
        }

        $definitionTime    = (string) ($sla->fields['definition_time'] ?? '');
        $useTicketCalendar = (int) ($sla->fields['use_ticket_calendar'] ?? 0);
        $durationSeconds   = (int) $sla->getTime();
        $workInDays        = in_array($definitionTime, ['day', 'month'], true);

        if ($useTicketCalendar === 1) {
            $entityCalendarId = (int) Entity::getUsedConfig(
                'calendars_strategy',
                $entitiesId,
                'calendars_id',
                0
            );
            $sla->setTicketCalendar($entityCalendarId);
        }

        $calendarId        = (int) ($sla->fields['calendars_id'] ?? 0);
        $calendarSuffix    = $useTicketCalendar === 1 ? ' [herdado da entidade]' : '';
        $supported         = false;
        $unsupportedReason = null;
        $calendarName      = '24x7 (sem calendário)' . $calendarSuffix;

        if (!in_array($definitionTime, ['minute', 'hour', 'day', 'month'], true) || $durationSeconds <= 0) {
            $unsupportedReason = 'Unidade de SLA não suportada (' . $definitionTime . ')';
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
            'has_sla'            => true,
            'supported'          => $supported,
            'id'                 => $slaId,
            'name'               => (string) ($sla->fields['name'] ?? ''),
            'sla_object'         => $supported ? $sla : null,
            'duration_seconds'   => $durationSeconds > 0 ? $durationSeconds : null,
            'definition_time'    => $definitionTime,
            'work_in_days'       => $workInDays,
            'calendar_id'        => $calendarId,
            'calendar_name'      => $calendarName,
            'unsupported_reason' => $unsupportedReason,
        ];
    }

    /**
     * Cálculo puro da sequência de estados com durações de relógio e de calendário SLA.
     *
     * @param array<string, mixed> $ticketFields
     * @param list<array{id:int, date_mod:string, old_value:int, new_value:int}> $transitions
     * @param array{has_sla:bool, supported:bool, sla_object:?SLA} $slaInfo
     * @return array{
     *   valid: bool,
     *   intervals: list<array{status:int, start:string, end:string, wall_seconds:?int, sla_seconds:?int, role:string, ongoing:bool}>,
     *   active_wall_seconds: ?int,
     *   waiting_wall_seconds: ?int,
     *   active_sla_seconds: ?int,
     *   waiting_sla_seconds: ?int
     * }
     */
    public static function buildStateTimeline(
        array $ticketFields,
        array $transitions,
        array $slaInfo,
        string $analysisTime
    ): array {
        $openDate = (string) ($ticketFields['date'] ?? '');
        if ($openDate === '' || self::parseDateTime($openDate) === null || self::parseDateTime($analysisTime) === null) {
            return [
                'valid'                => false,
                'intervals'            => [],
                'active_wall_seconds'  => null,
                'waiting_wall_seconds' => null,
                'active_sla_seconds'   => null,
                'waiting_sla_seconds'  => null,
            ];
        }

        $slaObject       = $slaInfo['sla_object'];
        $currentStatus   = $transitions !== [] ? $transitions[0]['old_value'] : (int) ($ticketFields['status'] ?? 0);
        $cursorStart     = $openDate;
        $intervals       = [];
        $activeWallSecs  = 0;
        $waitingWallSecs = 0;
        $activeSlaSecs   = 0;
        $waitingSlaSecs  = 0;
        $hasInvalidSpan  = false;

        foreach ($transitions as $tr) {
            $wallSeconds = self::diffSeconds($cursorStart, $tr['date_mod']);
            $role        = self::classifyStatus($currentStatus);
            $slaSeconds  = null;

            if ($wallSeconds === null || $wallSeconds < 0) {
                $hasInvalidSpan = true;
                $wallSeconds    = null;
            } else {
                if ($slaObject instanceof SLA) {
                    $slaSeconds = (int) $slaObject->getActiveTimeBetween($cursorStart, $tr['date_mod']);
                }
                if ($role === 'active') {
                    $activeWallSecs += $wallSeconds;
                    if ($slaSeconds !== null) {
                        $activeSlaSecs += $slaSeconds;
                    }
                } elseif ($role === 'waiting') {
                    $waitingWallSecs += $wallSeconds;
                    if ($slaSeconds !== null) {
                        $waitingSlaSecs += $slaSeconds;
                    }
                }
            }

            $intervals[] = [
                'status'       => $currentStatus,
                'start'        => $cursorStart,
                'end'          => $tr['date_mod'],
                'wall_seconds' => $wallSeconds,
                'sla_seconds'  => $slaSeconds,
                'role'         => $role,
                'ongoing'      => false,
            ];

            $currentStatus = $tr['new_value'];
            $cursorStart   = $tr['date_mod'];
        }

        $finalRole = self::classifyStatus($currentStatus);
        $finalWall = self::diffSeconds($cursorStart, $analysisTime);
        $finalSla  = null;

        if ($finalWall === null || $finalWall < 0) {
            $hasInvalidSpan = true;
            $finalWall      = null;
        } else {
            if ($slaObject instanceof SLA) {
                $finalSla = (int) $slaObject->getActiveTimeBetween($cursorStart, $analysisTime);
            }
            if ($finalRole === 'active') {
                $activeWallSecs += $finalWall;
                if ($finalSla !== null) {
                    $activeSlaSecs += $finalSla;
                }
            } elseif ($finalRole === 'waiting') {
                $waitingWallSecs += $finalWall;
                if ($finalSla !== null) {
                    $waitingSlaSecs += $finalSla;
                }
            }
        }

        $intervals[] = [
            'status'       => $currentStatus,
            'start'        => $cursorStart,
            'end'          => $analysisTime,
            'wall_seconds' => $finalWall,
            'sla_seconds'  => $finalSla,
            'role'         => $finalRole,
            'ongoing'      => true,
        ];

        $hasSlaCalc = !$hasInvalidSpan && ($slaObject instanceof SLA);

        return [
            'valid'                => !$hasInvalidSpan,
            'intervals'            => $intervals,
            'active_wall_seconds'  => $hasInvalidSpan ? null : $activeWallSecs,
            'waiting_wall_seconds' => $hasInvalidSpan ? null : $waitingWallSecs,
            'active_sla_seconds'   => $hasSlaCalc ? $activeSlaSecs : null,
            'waiting_sla_seconds'  => $hasSlaCalc ? $waitingSlaSecs : null,
        ];
    }

    /**
     * Cálculo independente de margem útil, data-limite (com calendário) e comparação com o TTR do GLPI.
     *
     * @param array<string, mixed> $ticketFields
     * @param array{valid:bool, intervals:list<array{status:int, start:string, end:string, wall_seconds:?int, sla_seconds:?int, role:string, ongoing:bool}>, active_sla_seconds:?int, waiting_sla_seconds:?int} $timeline
     * @param array{has_sla:bool, supported:bool, sla_object:?SLA, duration_seconds:?int, work_in_days:bool, unsupported_reason:?string} $slaInfo
     * @return array{
     *   status_note: string,
     *   margin_seconds: ?int,
     *   calculated_deadline: ?string,
     *   deadline_label: string,
     *   diff_vs_glpi_seconds: ?int
     * }
     */
    public static function evaluateSla(
        array $ticketFields,
        array $timeline,
        array $slaInfo,
        string $analysisTime
    ): array {
        $slaObject = $slaInfo['sla_object'];

        if (!$slaInfo['has_sla'] || !$slaInfo['supported'] || !($slaObject instanceof SLA) || $slaInfo['duration_seconds'] === null) {
            return [
                'status_note'          => (string) ($slaInfo['unsupported_reason'] ?? 'sem dados'),
                'margin_seconds'       => null,
                'calculated_deadline'  => null,
                'deadline_label'       => 'sem dados',
                'diff_vs_glpi_seconds' => null,
            ];
        }

        if (
            !$timeline['valid']
            || $timeline['active_sla_seconds'] === null
            || $timeline['waiting_sla_seconds'] === null
            || $timeline['intervals'] === []
        ) {
            return [
                'status_note'          => 'Historial incompleto ou inválido',
                'margin_seconds'       => null,
                'calculated_deadline'  => null,
                'deadline_label'       => 'sem dados',
                'diff_vs_glpi_seconds' => null,
            ];
        }

        $openDate           = (string) ($ticketFields['date'] ?? '');
        $glpiTtr            = (string) ($ticketFields['time_to_resolve'] ?? '');
        $lastInterval       = $timeline['intervals'][count($timeline['intervals']) - 1];
        $lastRole           = $lastInterval['role'];
        $calculatedDeadline = null;
        $diffVsGlpi         = null;

        $completedWaitingSla = $timeline['waiting_sla_seconds'];
        if ($lastRole === 'waiting' && $lastInterval['sla_seconds'] !== null) {
            $completedWaitingSla -= $lastInterval['sla_seconds'];
        }

        $computed     = $slaObject->computeDate($openDate, $completedWaitingSla);
        $baseDeadline = is_string($computed) && $computed !== '' ? $computed : null;

        if ($slaInfo['work_in_days'] && $baseDeadline !== null) {
            $refTime = ($lastRole === 'terminal' || $lastRole === 'waiting') ? $lastInterval['start'] : $analysisTime;
            if ($refTime <= $baseDeadline) {
                $marginSeconds = (int) $slaObject->getActiveTimeBetween($refTime, $baseDeadline);
            } else {
                $marginSeconds = -1 * (int) $slaObject->getActiveTimeBetween($baseDeadline, $refTime);
            }
        } else {
            $marginSeconds = $slaInfo['duration_seconds'] - $timeline['active_sla_seconds'];
        }

        if ($lastRole === 'terminal') {
            $calculatedDeadline = $baseDeadline;
            $statusNote         = $marginSeconds >= 0 ? 'Cumprido' : 'Fora do prazo';
            $deadlineLabel      = $baseDeadline !== null ? $baseDeadline . ' (' . $statusNote . ')' : $statusNote;
        } elseif ($lastRole === 'waiting') {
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

        if ($calculatedDeadline !== null && $glpiTtr !== '') {
            $diffVsGlpi = self::diffSeconds($glpiTtr, $calculatedDeadline);
        }

        return [
            'status_note'          => $statusNote,
            'margin_seconds'       => $marginSeconds,
            'calculated_deadline'  => $calculatedDeadline,
            'deadline_label'       => $deadlineLabel,
            'diff_vs_glpi_seconds' => $diffVsGlpi,
        ];
    }

    public static function classifyStatus(int $status): string
    {
        if ($status === CommonITILObject::WAITING) {
            return 'waiting';
        }
        if ($status === CommonITILObject::SOLVED || $status === CommonITILObject::CLOSED) {
            return 'terminal';
        }
        return 'active';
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
