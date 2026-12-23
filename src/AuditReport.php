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
        $groups    = $report['comparison_groups'];
        $meta      = $report['meta'];

        $exportParams = [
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
        echo '<h2 class="mb-0">SLA Telemetry — Auditoria e Comparação por Etapa</h2>';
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
        echo '<div class="text-muted small mt-2">Instante de análise: ' . self::esc((string) $meta['analysis_time']) . ' · Ordenado pelos tickets mais recentes · Âmbito restrito às entidades ativas da sessão (só leitura).</div>';
        echo '</form>';

        if ($meta['truncated']) {
            echo '<div class="alert alert-warning" role="alert">';
            echo '<strong>Aviso:</strong> os resultados foram cortados no limite de ' . (int) $meta['limit'] . ' tickets mais recentes. Existem mais registos correspondentes aos filtros; reduza o intervalo de datas ou aumente o limite.';
            echo '</div>';
        }

        if (!$meta['uses_log_history']) {
            echo '<div class="alert alert-info" role="alert">';
            echo '<strong>Nota (TTO):</strong> a coincidência de prazo valida o cálculo do acordo/calendário, mas não valida transições de estados em <code>glpi_logs</code>.';
            echo '</div>';
        }

        echo '<h4 class="mb-2">1. Integridade da Reconstrução</h4>';
        echo '<table class="table table-sm table-bordered mb-4">';
        echo '<tbody>';
        echo '<tr><th style="width:360px;">Tickets analisados</th><td>' . (int) $integrity['total_tickets'] . '</td></tr>';
        echo '<tr><th>Coincidência exata (0 s)</th><td>' . (int) $integrity['exact_matches'] . '</td></tr>';
        echo '<tr><th>Desvios (!= 0 s)</th><td>' . (int) $integrity['drift_count'] . '</td></tr>';
        echo '<tr><th>Sem comparação de prazo (ex.: em pausa)</th><td>' . (int) $integrity['no_diff_comparable'] . '</td></tr>';
        echo '<tr><th>Não classificados / glpi_logs inválidos</th><td>' . (int) $integrity['unclassified_count'] . '</td></tr>';
        echo '<tr><th>Concluídos incluídos na comparação</th><td>' . (int) $integrity['concluded_count'] . '</td></tr>';
        echo '<tr><th>Abertos excluídos da comparação</th><td>' . (int) $integrity['excluded_open_count'] . '</td></tr>';
        echo '</tbody></table>';

        echo '<h4 class="mb-2">2. Comparação de Concluídos (Cumpridos vs. Falhados) por Acordo, Calendário e Categoria</h4>';
        if ($groups === []) {
            echo '<div class="alert alert-secondary" role="alert">Sem tickets concluídos nos filtros selecionados (' . (int) $integrity['excluded_open_count'] . ' abertos excluídos da comparação).</div>';
        } else {
            foreach ($groups as $g) {
                echo '<div class="card mb-3">';
                echo '<div class="card-header fw-semibold">';
                echo self::esc((string) $g['agreement_name'])
                    . ' <span class="text-muted fw-normal">[' . self::esc((string) $g['calendar_name']) . ']</span>'
                    . ' — ' . self::esc((string) $g['category_name']);
                echo '</div>';
                echo '<div class="table-responsive">';
                echo '<table class="table table-sm table-striped table-bordered mb-0">';
                echo '<thead><tr>';
                echo '<th>Etapa / Estado</th>';
                echo '<th>Cumpridos (n=' . (int) $g['compliant']['count'] . ')</th>';
                echo '<th>Falhados (n=' . (int) $g['breached']['count'] . ')</th>';
                echo '</tr></thead><tbody>';

                if ($meta['mode'] === 'ttr') {
                    foreach (BatchAnalyzer::STATE_LABELS as $stateKey => $stateLabel) {
                        $cState = $g['compliant']['states'][$stateKey];
                        $bState = $g['breached']['states'][$stateKey];
                        echo '<tr>';
                        echo '<th>' . self::esc($stateLabel) . '</th>';
                        echo '<td>' . self::esc(self::fmtStateCell($cState['med_seconds'], (int) $cState['cases'])) . '</td>';
                        echo '<td>' . self::esc(self::fmtStateCell($bState['med_seconds'], (int) $bState['cases'])) . '</td>';
                        echo '</tr>';
                    }
                } else {
                    echo '<tr>';
                    echo '<th>Tempo até atendimento (TTO)</th>';
                    echo '<td>' . self::esc(self::fmtStateCell($g['compliant']['med_active_seconds'], (int) $g['compliant']['count'])) . '</td>';
                    echo '<td>' . self::esc(self::fmtStateCell($g['breached']['med_active_seconds'], (int) $g['breached']['count'])) . '</td>';
                    echo '</tr>';
                }

                echo '</tbody></table></div></div>';
            }
        }

        if ($integrity['drifts'] !== []) {
            echo '<h4 class="mb-2 mt-4">3. Tickets com Desvio (!= 0 s)</h4>';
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
            echo '<h4 class="mb-2 mt-4">4. Tickets Não Classificados / Erro de Histórico</h4>';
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

    private static function fmtStateCell(?int $medSeconds, int $cases): string
    {
        if ($cases === 0 || $medSeconds === null) {
            return '— (n=0)';
        }
        return sprintf('%s (n=%d)', self::fmtDur($medSeconds), $cases);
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

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
