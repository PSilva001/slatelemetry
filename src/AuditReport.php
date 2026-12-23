<?php

declare(strict_types=1);

namespace GlpiPlugin\Slatelemetry;

use CommonGLPI;
use Session;
use Ticket;

class AuditReport extends CommonGLPI
{
    public static function canView(): bool
    {
        return Session::getCurrentInterface() === 'central'
            && Session::haveRight('ticket', Ticket::READALL);
    }

    public static function getMenuName(): string
    {
        return 'SLA Telemetry Audit';
    }

    public static function getMenuContent(): array|false
    {
        if (!self::canView()) {
            return false;
        }

        return [
            'title' => self::getMenuName(),
            'page'  => '/plugins/slatelemetry/front/audit.php',
            'icon'  => 'ti ti-clock-check',
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $report
     */
    public static function render(array $filters, array $report): void
    {
        $agreement = (string) ($filters['agreement'] ?? 'sla_ttr');
        $status    = (string) ($filters['status'] ?? 'all');
        $since     = (string) ($filters['since'] ?? '');
        $until     = (string) ($filters['until'] ?? '');
        $limit     = (int) ($filters['limit'] ?? 500);

        $integrity = $report['integrity'];
        $comp      = $report['comparison'];
        $meta      = $report['meta'];

        $exportParams           = [
            'agreement' => $agreement,
            'status'    => $status,
            'since'     => $since,
            'until'     => $until,
            'limit'     => $limit,
            'export'    => 'json',
        ];
        $exportUrl = '/plugins/slatelemetry/front/audit.php?' . http_build_query($exportParams);

        $agreementOptions = [
            'sla_ttr' => 'SLA TTR (Resolução)',
            'sla_tto' => 'SLA TTO (Atendimento)',
            'ola_ttr' => 'OLA TTR (Resolução Interna)',
            'ola_tto' => 'OLA TTO (Atendimento Interno)',
        ];
        $statusOptions = [
            'all'    => 'Todos',
            'open'   => 'Abertos',
            'closed' => 'Fechados (Solved / Closed)',
        ];

        echo '<div class="container-fluid py-3">';
        echo '<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">';
        echo '<h2 class="mb-0">SLA Telemetry — Auditoria e Comparação em Lote</h2>';
        echo '<a class="btn btn-outline-secondary btn-sm" href="' . self::esc($exportUrl) . '">Exportar JSON</a>';
        echo '</div>';

        echo '<form method="get" action="/plugins/slatelemetry/front/audit.php" class="card card-body mb-4">';
        echo '<div class="row g-3 align-items-end">';

        echo '<div class="col-md-3">';
        echo '<label class="form-label" for="sla_agreement">Acordo</label>';
        echo '<select class="form-select" id="sla_agreement" name="agreement">';
        foreach ($agreementOptions as $key => $label) {
            $sel = $key === $agreement ? ' selected' : '';
            echo '<option value="' . self::esc($key) . '"' . $sel . '>' . self::esc($label) . '</option>';
        }
        echo '</select></div>';

        echo '<div class="col-md-2">';
        echo '<label class="form-label" for="sla_status">Estado</label>';
        echo '<select class="form-select" id="sla_status" name="status">';
        foreach ($statusOptions as $key => $label) {
            $sel = $key === $status ? ' selected' : '';
            echo '<option value="' . self::esc($key) . '"' . $sel . '>' . self::esc($label) . '</option>';
        }
        echo '</select></div>';

        echo '<div class="col-md-2">';
        echo '<label class="form-label" for="sla_since">Desde</label>';
        echo '<input class="form-control" type="date" id="sla_since" name="since" value="' . self::esc($since) . '">';
        echo '</div>';

        echo '<div class="col-md-2">';
        echo '<label class="form-label" for="sla_until">Até</label>';
        echo '<input class="form-control" type="date" id="sla_until" name="until" value="' . self::esc($until) . '">';
        echo '</div>';

        echo '<div class="col-md-1">';
        echo '<label class="form-label" for="sla_limit">Limite</label>';
        echo '<input class="form-control" type="number" min="1" max="5000" id="sla_limit" name="limit" value="' . $limit . '">';
        echo '</div>';

        echo '<div class="col-md-2">';
        echo '<button type="submit" class="btn btn-primary w-100">Auditar</button>';
        echo '</div>';

        echo '</div>';
        echo '<div class="text-muted small mt-2">Instante de análise: ' . self::esc((string) $meta['analysis_time']) . ' · Âmbito restrito às entidades ativas da sessão (só leitura).</div>';
        echo '</form>';

        echo '<h4 class="mb-2">1. Integridade da Reconstrução (glpi_logs vs. GLPI)</h4>';
        echo '<table class="table table-sm table-bordered mb-4">';
        echo '<tbody>';
        echo '<tr><th style="width:360px;">Tickets analisados</th><td>' . (int) $integrity['total_tickets'] . '</td></tr>';
        echo '<tr><th>Coincidência exata (0 s)</th><td>' . (int) $integrity['exact_matches'] . '</td></tr>';
        echo '<tr><th>Desvios (!= 0 s)</th><td>' . (int) $integrity['drift_count'] . '</td></tr>';
        echo '<tr><th>Sem comparação de prazo (ex.: em pausa)</th><td>' . (int) $integrity['no_diff_comparable'] . '</td></tr>';
        echo '<tr><th>Não classificados / glpi_logs inválidos</th><td>' . (int) $integrity['unclassified_count'] . '</td></tr>';
        echo '</tbody></table>';

        echo '<h4 class="mb-2">2. Comparação: Cumpridos vs. Em Curso vs. Falhados</h4>';
        echo '<table class="table table-sm table-striped table-bordered mb-4">';
        echo '<thead><tr>';
        echo '<th>Métrica</th>';
        echo '<th>Cumpridos (concluídos)</th>';
        echo '<th>Em curso (no prazo)</th>';
        echo '<th>Falhados (excedidos)</th>';
        echo '</tr></thead><tbody>';

        $rows = [
            ['Quantidade de tickets', (string) $comp['compliant']['count'], (string) $comp['in_progress']['count'], (string) $comp['breached']['count']],
            ['Tempo ativo (média)', self::fmtDur($comp['compliant']['avg_active_seconds']), self::fmtDur($comp['in_progress']['avg_active_seconds']), self::fmtDur($comp['breached']['avg_active_seconds'])],
            ['Tempo ativo (mediana)', self::fmtDur($comp['compliant']['med_active_seconds']), self::fmtDur($comp['in_progress']['med_active_seconds']), self::fmtDur($comp['breached']['med_active_seconds'])],
            ['Tempo em pausa (média)', self::fmtDur($comp['compliant']['avg_waiting_seconds']), self::fmtDur($comp['in_progress']['avg_waiting_seconds']), self::fmtDur($comp['breached']['avg_waiting_seconds'])],
            ['Tempo em pausa (mediana)', self::fmtDur($comp['compliant']['med_waiting_seconds']), self::fmtDur($comp['in_progress']['med_waiting_seconds']), self::fmtDur($comp['breached']['med_waiting_seconds'])],
            ['Margem útil (média)', self::fmtDur($comp['compliant']['avg_margin_seconds'], true), self::fmtDur($comp['in_progress']['avg_margin_seconds'], true), self::fmtDur($comp['breached']['avg_margin_seconds'], true)],
            ['Margem útil (mediana)', self::fmtDur($comp['compliant']['med_margin_seconds'], true), self::fmtDur($comp['in_progress']['med_margin_seconds'], true), self::fmtDur($comp['breached']['med_margin_seconds'], true)],
            ['Pausas por ticket (média)', self::fmtFloat($comp['compliant']['avg_pauses']), self::fmtFloat($comp['in_progress']['avg_pauses']), self::fmtFloat($comp['breached']['avg_pauses'])],
            ['Reaberturas por ticket (média)', self::fmtFloat($comp['compliant']['avg_reopens']), self::fmtFloat($comp['in_progress']['avg_reopens']), self::fmtFloat($comp['breached']['avg_reopens'])],
        ];

        foreach ($rows as $row) {
            echo '<tr>';
            echo '<th>' . self::esc($row[0]) . '</th>';
            echo '<td>' . self::esc($row[1]) . '</td>';
            echo '<td>' . self::esc($row[2]) . '</td>';
            echo '<td>' . self::esc($row[3]) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';

        if ($integrity['drifts'] !== []) {
            echo '<h4 class="mb-2">3. Tickets com Desvio (!= 0 s)</h4>';
            echo '<table class="table table-sm table-striped table-bordered mb-4">';
            echo '<thead><tr><th>Ticket</th><th>Prazo GLPI</th><th>Prazo Reconstruído</th><th>Diferença</th></tr></thead><tbody>';
            foreach ($integrity['drifts'] as $d) {
                $tid   = (int) $d['ticket_id'];
                $title = '#' . $tid . ' — ' . (string) $d['name'];
                echo '<tr>';
                echo '<td><a href="/front/ticket.form.php?id=' . $tid . '">' . self::esc($title) . '</a></td>';
                echo '<td>' . self::esc((string) $d['glpi_deadline']) . '</td>';
                echo '<td>' . self::esc((string) $d['calculated_deadline']) . '</td>';
                echo '<td>' . self::esc(self::fmtDur((int) $d['diff_seconds'], true)) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }

        if ($integrity['invalid_tickets'] !== []) {
            echo '<h4 class="mb-2">4. Tickets Não Classificados / Erro de Histórico</h4>';
            echo '<table class="table table-sm table-striped table-bordered mb-4">';
            echo '<thead><tr><th>Ticket</th><th>Motivo</th></tr></thead><tbody>';
            foreach ($integrity['invalid_tickets'] as $inv) {
                $tid   = (int) $inv['ticket_id'];
                $title = '#' . $tid . ' — ' . (string) $inv['name'];
                echo '<tr>';
                echo '<td><a href="/front/ticket.form.php?id=' . $tid . '">' . self::esc($title) . '</a></td>';
                echo '<td>' . self::esc((string) $inv['reason']) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }

        echo '</div>';
    }

    private static function fmtDur(?int $seconds, bool $signed = false): string
    {
        if ($seconds === null) {
            return 'n/a';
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

        return sprintf('%s%dh %02dm %02ds', $prefix, $hours, $mins, $secs);
    }

    private static function fmtFloat(?float $value): string
    {
        return $value === null ? 'n/a' : number_format($value, 2, '.', '');
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
