<?php

declare(strict_types=1);

namespace GlpiPlugin\Slatelemetry;

use CommonGLPI;
use Session;
use Ticket;

class TicketTab extends CommonGLPI
{
    private static function canAccessTab(CommonGLPI $item, $withtemplate = 0): bool
    {
        if (
            $withtemplate
            || !($item instanceof Ticket)
            || Session::getCurrentInterface() !== 'central'
            || !$item->canViewItem()
        ) {
            return false;
        }

        return true;
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!self::canAccessTab($item, $withtemplate)) {
            return '';
        }

        return self::createTabEntry('SLA Telemetry');
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!self::canAccessTab($item, $withtemplate)) {
            return false;
        }

        $ticketId = (int) ($item->fields['id'] ?? 0);
        if ($ticketId <= 0) {
            return false;
        }

        $analysisTime = (string) ($_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'));
        $result       = SlaCalculator::analyze($item->fields, $analysisTime);

        self::render($item->fields, $result, $analysisTime);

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

    private static function formatDiff(?int $diffSeconds): string
    {
        if ($diffSeconds === null) {
            return 'sem dados';
        }
        if ($diffSeconds === 0) {
            return '0 s (coincide exatamente)';
        }
        return self::formatDuration($diffSeconds, true);
    }

    private static function roleLabel(string $role): string
    {
        return match ($role) {
            'active'         => 'Ativo (conta TTR)',
            'waiting'        => 'Pausa (suspende TTR)',
            'waiting_reopen' => 'Pausa em Resolvido (reabertura)',
            'terminal'       => 'Terminado',
            default          => 'sem dados',
        };
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array<string, mixed> $ticketFields
     * @param array<string, mixed> $result
     */
    private static function render(array $ticketFields, array $result, string $analysisTime): void
    {
        $openDate        = (string) ($ticketFields['date'] ?? '');
        $takeIntoAccount = (string) ($ticketFields['takeintoaccountdate'] ?? '');
        $currentStatus   = (int) ($ticketFields['status'] ?? 0);
        $agreements      = $result['agreements'];
        $baseTimeline    = $result['base_timeline'];

        echo '<div class="container-fluid py-3">';
        echo '<h3 class="mb-3">SLA / OLA Telemetry — Diagnóstico e auditoria via glpi_logs (só leitura)</h3>';

        echo '<table class="table table-sm table-bordered mb-4">';
        echo '<tbody>';
        echo '<tr><th style="width:280px;">Abertura (GLPI)</th><td>' . self::esc($openDate !== '' ? $openDate : 'sem dados') . '</td></tr>';
        echo '<tr><th>Instante de análise</th><td>' . self::esc($analysisTime) . '</td></tr>';
        echo '<tr><th>Estado atual</th><td>' . self::esc(self::statusLabel($currentStatus)) . ' (' . $currentStatus . ')</td></tr>';
        echo '<tr><th>Tomada em conta (TTO)</th><td>' . self::esc($takeIntoAccount !== '' ? $takeIntoAccount : 'ainda não assumido') . '</td></tr>';
        echo '</tbody>';
        echo '</table>';

        $activeAgreements = array_filter(
            $agreements,
            static fn (array $item): bool => (bool) ($item['info']['has_agreement'] ?? false)
        );

        if ($activeAgreements === []) {
            echo '<div class="alert alert-secondary mb-4">Sem SLA ou OLA associado a este ticket.</div>';
        } else {
            foreach ($activeAgreements as $agreement) {
                self::renderAgreementCard($ticketFields, $agreement);
            }
        }

        $slaTtrTimeline = ($agreements['sla_ttr']['info']['has_agreement'] ?? false) ? $agreements['sla_ttr']['timeline'] : null;
        $olaTtrTimeline = ($agreements['ola_ttr']['info']['has_agreement'] ?? false) ? $agreements['ola_ttr']['timeline'] : null;

        echo '<h4 class="mb-2">Linha temporal de estados (glpi_logs)</h4>';
        echo '<table class="table table-sm table-striped table-bordered">';
        echo '<thead><tr>';
        echo '<th>#</th><th>Estado</th><th>Início</th><th>Fim</th><th>Duração (relógio)</th>';
        if ($slaTtrTimeline !== null) {
            echo '<th>Duração (SLA TTR)</th>';
        }
        if ($olaTtrTimeline !== null) {
            echo '<th>Duração (OLA TTR)</th>';
        }
        echo '<th>Regra TTR</th>';
        echo '</tr></thead>';
        echo '<tbody>';

        $colspan = 6 + ($slaTtrTimeline !== null ? 1 : 0) + ($olaTtrTimeline !== null ? 1 : 0);

        if ($baseTimeline['intervals'] === []) {
            echo '<tr><td colspan="' . $colspan . '">sem dados</td></tr>';
        } else {
            foreach ($baseTimeline['intervals'] as $idx => $span) {
                $endLabel = $span['ongoing'] ? $span['end'] . ' (atual)' : $span['end'];

                echo '<tr>';
                echo '<td>' . ($idx + 1) . '</td>';
                echo '<td>' . self::esc(self::statusLabel($span['status'])) . ' (' . $span['status'] . ')</td>';
                echo '<td>' . self::esc($span['start']) . '</td>';
                echo '<td>' . self::esc($endLabel) . '</td>';
                echo '<td>' . self::esc(self::formatDuration($span['wall_seconds'])) . '</td>';

                if ($slaTtrTimeline !== null) {
                    $slaSecs = self::findAgreementSecondsForSpan($slaTtrTimeline['intervals'], $span['end']);
                    echo '<td>' . self::esc(self::formatDuration($slaSecs)) . '</td>';
                }
                if ($olaTtrTimeline !== null) {
                    $olaSecs = self::findAgreementSecondsForSpan($olaTtrTimeline['intervals'], $span['end']);
                    echo '<td>' . self::esc(self::formatDuration($olaSecs)) . '</td>';
                }

                echo '<td>' . self::esc(self::roleLabel($span['role'])) . '</td>';
                echo '</tr>';
            }
        }

        echo '</tbody>';
        echo '</table>';
        echo '</div>';
    }

    /**
     * @param array<string, mixed> $ticketFields
     * @param array<string, mixed> $agreement
     */
    private static function renderAgreementCard(array $ticketFields, array $agreement): void
    {
        $info       = $agreement['info'];
        $eval       = $agreement['evaluation'];
        $isTtr      = $agreement['mode'] === 'ttr';
        $waitField  = $agreement['waiting_field'];
        $glpiWait   = ($waitField !== null && isset($ticketFields[$waitField])) ? (int) $ticketFields[$waitField] : null;
        $titleLabel = $info['name'] . ' (ID ' . $info['id'] . ') — ' . self::formatDuration($info['duration_seconds']);

        echo '<h4 class="mb-2">' . self::esc((string) $agreement['label']) . '</h4>';
        echo '<table class="table table-sm table-bordered mb-4">';
        echo '<tbody>';
        echo '<tr><th style="width:280px;">Acordo</th><td>' . self::esc($titleLabel) . '</td></tr>';
        echo '<tr><th>Início do acordo</th><td>' . self::esc((string) $agreement['begin_date']) . '</td></tr>';
        echo '<tr><th>Calendário</th><td>' . self::esc((string) $info['calendar_name']) . '</td></tr>';
        echo '<tr><th>Situação do cálculo</th><td>' . self::esc((string) $eval['status_note']) . '</td></tr>';
        echo '<tr><th>Tempo ativo (calendário)</th><td>' . self::esc(self::formatDuration($eval['active_seconds'])) . '</td></tr>';
        echo '<tr><th>Tempo ativo (relógio corrido)</th><td>' . self::esc(self::formatDuration($eval['active_wall_seconds'])) . '</td></tr>';

        if ($isTtr) {
            echo '<tr><th>Tempo em pausa (calendário)</th><td>' . self::esc(self::formatDuration($eval['waiting_seconds'])) . '</td></tr>';
            echo '<tr><th>Espera registada pelo GLPI</th><td>' . self::esc(self::formatDuration($glpiWait)) . '</td></tr>';
        }

        echo '<tr><th>Margem útil exata (reconstruída)</th><td>' . self::esc(self::formatDuration($eval['margin_seconds'], true)) . '</td></tr>';
        echo '<tr><th>Data-limite reconstruída (via glpi_logs)</th><td><strong>' . self::esc((string) $eval['deadline_label']) . '</strong></td></tr>';
        echo '<tr><th>Data-limite (calculada pelo GLPI)</th><td><strong>' . self::esc($eval['glpi_deadline'] !== '' ? (string) $eval['glpi_deadline'] : 'sem dados') . '</strong></td></tr>';
        echo '<tr><th>Diferença (Reconstruído vs. GLPI)</th><td>' . self::esc(self::formatDiff($eval['diff_vs_glpi_seconds'])) . '</td></tr>';
        echo '</tbody>';
        echo '</table>';
    }

    /**
     * @param list<array{end:string, agreement_seconds:?int}> $intervals
     */
    private static function findAgreementSecondsForSpan(array $intervals, string $end): ?int
    {
        foreach ($intervals as $item) {
            if ($item['end'] === $end) {
                return $item['agreement_seconds'];
            }
        }
        return null;
    }
}
