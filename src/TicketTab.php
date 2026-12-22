<?php

declare(strict_types=1);

namespace GlpiPlugin\Slatelemetry;

use Calendar;
use CommonGLPI;
use CommonITILObject;
use DateTimeImmutable;
use Entity;
use SLA;
use Ticket;

class TicketTab extends CommonGLPI
{
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($withtemplate || !($item instanceof Ticket) || !$item->canViewItem()) {
            return '';
        }

        return self::createTabEntry('SLA Telemetry');
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($withtemplate || !($item instanceof Ticket) || !$item->canViewItem()) {
            return false;
        }

        $ticketId = (int) ($item->fields['id'] ?? 0);
        if ($ticketId <= 0) {
            return false;
        }

        $analysisTime = (string) ($_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'));
        $entitiesId   = (int) ($item->fields['entities_id'] ?? 0);
        $slaInfo      = self::fetchSlaInfo((int) ($item->fields['slas_id_ttr'] ?? 0), $entitiesId);
        $transitions  = self::fetchStatusTransitions($ticketId);
        $timeline     = self::buildStateTimeline($item->fields, $transitions, $slaInfo, $analysisTime);
        $evaluation   = self::evaluateSla($item->fields, $timeline, $slaInfo, $analysisTime);

        self::render($item->fields, $timeline, $slaInfo, $evaluation, $analysisTime);

        return true;
    }

    /**
     * Ingestão só de leitura: transições de estado (id_search_option = 12, linked_action = 0) em glpi_logs.
     *
     * @return list<array{id:int, date_mod:string, old_value:int, new_value:int}>
     */
    private static function fetchStatusTransitions(int $ticketId): array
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
    private static function fetchSlaInfo(int $slaId, int $entitiesId): array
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
    private static function buildStateTimeline(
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
    private static function evaluateSla(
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

        // Data-limite independente: abertura + SLA + tempo de espera útil acumulado (excluindo espera em curso se estiver em Pending)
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

    private static function classifyStatus(int $status): string
    {
        if ($status === CommonITILObject::WAITING) {
            return 'waiting';
        }
        if ($status === CommonITILObject::SOLVED || $status === CommonITILObject::CLOSED) {
            return 'terminal';
        }
        return 'active';
    }

    private static function statusLabel(int $status): string
    {
        $labels = Ticket::getAllStatusArray();
        return isset($labels[$status]) ? (string) $labels[$status] : 'Desconhecido';
    }

    private static function parseDateTime(string $datetime): ?DateTimeImmutable
    {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $datetime);
        return $dt instanceof DateTimeImmutable ? $dt : null;
    }

    private static function diffSeconds(string $start, string $end): ?int
    {
        $dtStart = self::parseDateTime($start);
        $dtEnd   = self::parseDateTime($end);
        if ($dtStart === null || $dtEnd === null) {
            return null;
        }
        return $dtEnd->getTimestamp() - $dtStart->getTimestamp();
    }

    private static function formatDuration(?int $seconds, bool $signed = false): string
    {
        if ($seconds === null) {
            return 'sem dados';
        }
        $prefix = '';
        if ($seconds < 0) {
            $prefix = '-';
        } elseif ($signed) {
            $prefix = '+';
        }

        $abs   = abs($seconds);
        $hours = intdiv($abs, 3600);
        $mins  = intdiv($abs % 3600, 60);
        $secs  = $abs % 60;

        return sprintf('%s%dh %02dm %02ds (%s%d s)', $prefix, $hours, $mins, $secs, $prefix, $abs);
    }

    private static function roleLabel(string $role): string
    {
        return match ($role) {
            'active'   => 'Ativo (conta SLA)',
            'waiting'  => 'Pausa (suspende SLA)',
            'terminal' => 'Terminado',
            default    => 'sem dados',
        };
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array<string, mixed> $ticketFields
     * @param array{valid:bool, intervals:list<array{status:int, start:string, end:string, wall_seconds:?int, sla_seconds:?int, role:string, ongoing:bool}>, active_wall_seconds:?int, waiting_wall_seconds:?int, active_sla_seconds:?int, waiting_sla_seconds:?int} $timeline
     * @param array{has_sla:bool, supported:bool, id:int, name:string, duration_seconds:?int, calendar_name:string} $slaInfo
     * @param array{status_note:string, margin_seconds:?int, calculated_deadline:?string, deadline_label:string, diff_vs_glpi_seconds:?int} $evaluation
     */
    private static function render(
        array $ticketFields,
        array $timeline,
        array $slaInfo,
        array $evaluation,
        string $analysisTime
    ): void {
        $openDate       = (string) ($ticketFields['date'] ?? '');
        $ttr            = (string) ($ticketFields['time_to_resolve'] ?? '');
        $glpiSlaWaiting = isset($ticketFields['sla_waiting_duration']) ? (int) $ticketFields['sla_waiting_duration'] : null;
        $currentStatus  = (int) ($ticketFields['status'] ?? 0);

        $slaLabel = $slaInfo['has_sla']
            ? $slaInfo['name'] . ' (ID ' . $slaInfo['id'] . ') — ' . self::formatDuration($slaInfo['duration_seconds'])
            : 'sem dados';

        $diffLabel = $evaluation['diff_vs_glpi_seconds'] === null
            ? 'sem dados'
            : ($evaluation['diff_vs_glpi_seconds'] === 0
                ? '0 s (coincide exatamente)'
                : self::formatDuration($evaluation['diff_vs_glpi_seconds'], true));

        echo '<div class="container-fluid py-3">';
        echo '<h3 class="mb-3">SLA Telemetry — Diagnóstico e validação TTR (só leitura)</h3>';

        echo '<table class="table table-sm table-bordered mb-4">';
        echo '<tbody>';
        echo '<tr><th style="width:280px;">Abertura (GLPI)</th><td>' . self::esc($openDate !== '' ? $openDate : 'sem dados') . '</td></tr>';
        echo '<tr><th>Instante de análise</th><td>' . self::esc($analysisTime) . '</td></tr>';
        echo '<tr><th>Estado atual</th><td>' . self::esc(self::statusLabel($currentStatus)) . ' (' . $currentStatus . ')</td></tr>';
        echo '<tr><th>SLA TTR</th><td>' . self::esc($slaLabel) . '</td></tr>';
        echo '<tr><th>Calendário SLA</th><td>' . self::esc($slaInfo['calendar_name']) . '</td></tr>';
        echo '<tr><th>Situação do cálculo</th><td>' . self::esc($evaluation['status_note']) . '</td></tr>';
        echo '<tr><th>Tempo ativo (calendário SLA)</th><td>' . self::esc(self::formatDuration($timeline['active_sla_seconds'])) . '</td></tr>';
        echo '<tr><th>Tempo ativo (relógio corrido)</th><td>' . self::esc(self::formatDuration($timeline['active_wall_seconds'])) . '</td></tr>';
        echo '<tr><th>Tempo em pausa (calendário SLA)</th><td>' . self::esc(self::formatDuration($timeline['waiting_sla_seconds'])) . '</td></tr>';
        echo '<tr><th>Espera SLA registada pelo GLPI</th><td>' . self::esc(self::formatDuration($glpiSlaWaiting)) . '</td></tr>';
        echo '<tr><th>Margem útil exata (calculada)</th><td>' . self::esc(self::formatDuration($evaluation['margin_seconds'], true)) . '</td></tr>';
        echo '<tr><th>Data-limite calculada (independente)</th><td><strong>' . self::esc($evaluation['deadline_label']) . '</strong></td></tr>';
        echo '<tr><th>TTR (calculado pelo GLPI)</th><td><strong>' . self::esc($ttr !== '' ? $ttr : 'sem dados') . '</strong></td></tr>';
        echo '<tr><th>Diferença (Calculado vs. GLPI)</th><td>' . self::esc($diffLabel) . '</td></tr>';
        echo '</tbody>';
        echo '</table>';

        echo '<table class="table table-sm table-striped table-bordered">';
        echo '<thead><tr>';
        echo '<th>#</th><th>Estado</th><th>Início</th><th>Fim</th><th>Duração (relógio)</th><th>Duração (calendário SLA)</th><th>Regra SLA</th>';
        echo '</tr></thead>';
        echo '<tbody>';

        if ($timeline['intervals'] === []) {
            echo '<tr><td colspan="7">sem dados</td></tr>';
        } else {
            foreach ($timeline['intervals'] as $idx => $span) {
                $endLabel = $span['ongoing'] ? $span['end'] . ' (atual)' : $span['end'];

                echo '<tr>';
                echo '<td>' . ($idx + 1) . '</td>';
                echo '<td>' . self::esc(self::statusLabel($span['status'])) . ' (' . $span['status'] . ')</td>';
                echo '<td>' . self::esc($span['start']) . '</td>';
                echo '<td>' . self::esc($endLabel) . '</td>';
                echo '<td>' . self::esc(self::formatDuration($span['wall_seconds'])) . '</td>';
                echo '<td>' . self::esc(self::formatDuration($span['sla_seconds'])) . '</td>';
                echo '<td>' . self::esc(self::roleLabel($span['role'])) . '</td>';
                echo '</tr>';
            }
        }

        echo '</tbody>';
        echo '</table>';
        echo '</div>';
    }
}
