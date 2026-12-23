<?php

declare(strict_types=1);

namespace GlpiPlugin\Slatelemetry;

use CommonGLPI;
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
        $result       = SlaCalculator::analyze($item->fields, $analysisTime);

        self::render(
            $item->fields,
            $result['timeline'],
            $result['sla'],
            $result['evaluation'],
            $analysisTime
        );

        return true;
    }

    private static function statusLabel(int $status): string
    {
        $labels = Ticket::getAllStatusArray();
        return isset($labels[$status]) ? (string) $labels[$status] : 'Desconhecido';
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
