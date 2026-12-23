<?php

declare(strict_types=1);

namespace GlpiPlugin\Slatelemetry\Console;

use Glpi\Console\AbstractCommand;
use GlpiPlugin\Slatelemetry\BatchAnalyzer;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class AuditCommand extends AbstractCommand
{
    protected function configure(): void
    {
        parent::configure();

        $this->setName('plugins:slatelemetry:audit');
        $this->setDescription('Audita SLA/OLA em lote via glpi_logs e compara tickets cumpridos, em curso e falhados (só leitura).');

        $this->addOption(
            'agreement',
            'a',
            InputOption::VALUE_REQUIRED,
            'Acordo a analisar: sla_ttr, sla_tto, ola_ttr, ola_tto',
            'sla_ttr'
        );
        $this->addOption(
            'status',
            's',
            InputOption::VALUE_REQUIRED,
            'Filtro de estado: all, open, closed',
            'all'
        );
        $this->addOption(
            'since',
            null,
            InputOption::VALUE_REQUIRED,
            'Data mínima de abertura (YYYY-MM-DD)'
        );
        $this->addOption(
            'until',
            null,
            InputOption::VALUE_REQUIRED,
            'Data máxima de abertura (YYYY-MM-DD)'
        );
        $this->addOption(
            'entity',
            'e',
            InputOption::VALUE_REQUIRED,
            'Filtrar por ID de entidade'
        );
        $this->addOption(
            'limit',
            'l',
            InputOption::VALUE_REQUIRED,
            'Número máximo de tickets a analisar (1..5000)',
            '500'
        );
        $this->addOption(
            'format',
            'f',
            InputOption::VALUE_REQUIRED,
            'Formato de saída: table ou json',
            'table'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $agreement = (string) $input->getOption('agreement');
        if (!isset(BatchAnalyzer::AGREEMENT_ID_FIELDS[$agreement])) {
            $output->writeln('<error>Acordo inválido. Use: sla_ttr, sla_tto, ola_ttr ou ola_tto.</error>');
            return self::INVALID;
        }

        $status = (string) $input->getOption('status');
        if (!in_array($status, ['all', 'open', 'closed'], true)) {
            $output->writeln('<error>Estado inválido. Use: all, open ou closed.</error>');
            return self::INVALID;
        }

        $format = (string) $input->getOption('format');
        if (!in_array($format, ['table', 'json'], true)) {
            $output->writeln('<error>Formato inválido. Use: table ou json.</error>');
            return self::INVALID;
        }

        $entityOpt    = $input->getOption('entity');
        $analysisTime = (string) ($_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'));

        $report = BatchAnalyzer::analyze([
            'agreement' => $agreement,
            'status'    => $status,
            'since'     => $input->getOption('since'),
            'until'     => $input->getOption('until'),
            'entity'    => $entityOpt !== null ? (int) $entityOpt : null,
            'limit'     => (int) $input->getOption('limit'),
        ], $analysisTime);

        if ($format === 'json') {
            $output->writeln((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        }

        $integrity = $report['integrity'];
        $comp      = $report['comparison'];

        $output->writeln(sprintf(
            '<info>SLA Telemetry Audit — %s | Instante: %s | Estado: %s</info>',
            strtoupper($agreement),
            $analysisTime,
            $status
        ));
        $output->writeln('');

        $integrityTable = new Table($output);
        $integrityTable->setHeaderTitle('1. Integridade da Reconstrução (glpi_logs vs. GLPI)');
        $integrityTable->setHeaders(['Métrica', 'Valor']);
        $integrityTable->setRows([
            ['Tickets analisados', $integrity['total_tickets']],
            ['Coincidência exata (0 s)', $integrity['exact_matches']],
            ['Desvios (!= 0 s)', $integrity['drift_count']],
            ['Sem comparação de prazo (ex.: em pausa)', $integrity['no_diff_comparable']],
            ['Não classificados / glpi_logs inválidos', $integrity['unclassified_count']],
        ]);
        $integrityTable->render();
        $output->writeln('');

        $compTable = new Table($output);
        $compTable->setHeaderTitle('2. Comparação: Cumpridos vs. Em Curso vs. Falhados');
        $compTable->setHeaders([
            'Métrica',
            'Cumpridos (concluídos)',
            'Em curso (no prazo)',
            'Falhados (excedidos)',
        ]);
        $compTable->setRows([
            [
                'Quantidade de tickets',
                $comp['compliant']['count'],
                $comp['in_progress']['count'],
                $comp['breached']['count'],
            ],
            [
                'Tempo ativo (média)',
                self::fmtDur($comp['compliant']['avg_active_seconds']),
                self::fmtDur($comp['in_progress']['avg_active_seconds']),
                self::fmtDur($comp['breached']['avg_active_seconds']),
            ],
            [
                'Tempo ativo (mediana)',
                self::fmtDur($comp['compliant']['med_active_seconds']),
                self::fmtDur($comp['in_progress']['med_active_seconds']),
                self::fmtDur($comp['breached']['med_active_seconds']),
            ],
            [
                'Tempo em pausa (média)',
                self::fmtDur($comp['compliant']['avg_waiting_seconds']),
                self::fmtDur($comp['in_progress']['avg_waiting_seconds']),
                self::fmtDur($comp['breached']['avg_waiting_seconds']),
            ],
            [
                'Tempo em pausa (mediana)',
                self::fmtDur($comp['compliant']['med_waiting_seconds']),
                self::fmtDur($comp['in_progress']['med_waiting_seconds']),
                self::fmtDur($comp['breached']['med_waiting_seconds']),
            ],
            [
                'Margem útil (média)',
                self::fmtDur($comp['compliant']['avg_margin_seconds'], true),
                self::fmtDur($comp['in_progress']['avg_margin_seconds'], true),
                self::fmtDur($comp['breached']['avg_margin_seconds'], true),
            ],
            [
                'Margem útil (mediana)',
                self::fmtDur($comp['compliant']['med_margin_seconds'], true),
                self::fmtDur($comp['in_progress']['med_margin_seconds'], true),
                self::fmtDur($comp['breached']['med_margin_seconds'], true),
            ],
            [
                'Pausas por ticket (média)',
                self::fmtFloat($comp['compliant']['avg_pauses']),
                self::fmtFloat($comp['in_progress']['avg_pauses']),
                self::fmtFloat($comp['breached']['avg_pauses']),
            ],
            [
                'Reaberturas por ticket (média)',
                self::fmtFloat($comp['compliant']['avg_reopens']),
                self::fmtFloat($comp['in_progress']['avg_reopens']),
                self::fmtFloat($comp['breached']['avg_reopens']),
            ],
        ]);
        $compTable->render();

        if ($integrity['drifts'] !== []) {
            $output->writeln('');
            $driftTable = new Table($output);
            $driftTable->setHeaderTitle('3. Tickets com Desvio (!= 0 s)');
            $driftTable->setHeaders(['Ticket ID', 'Título', 'Prazo GLPI', 'Prazo Reconstruído', 'Diferença']);
            $rows = [];
            foreach ($integrity['drifts'] as $d) {
                $rows[] = [
                    $d['ticket_id'],
                    $d['name'],
                    $d['glpi_deadline'],
                    $d['calculated_deadline'],
                    self::fmtDur($d['diff_seconds'], true),
                ];
            }
            $driftTable->setRows($rows);
            $driftTable->render();
        }

        if ($integrity['invalid_tickets'] !== []) {
            $output->writeln('');
            $invTable = new Table($output);
            $invTable->setHeaderTitle('4. Tickets Não Classificados / Erro de Histórico');
            $invTable->setHeaders(['Ticket ID', 'Título', 'Motivo']);
            $rows = [];
            foreach ($integrity['invalid_tickets'] as $inv) {
                $rows[] = [$inv['ticket_id'], $inv['name'], $inv['reason']];
            }
            $invTable->setRows($rows);
            $invTable->render();
        }

        return self::SUCCESS;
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
}
