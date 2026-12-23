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
        $this->setDescription('Audita SLA/OLA nos tickets mais recentes e compara concluídos por SLA, categoria e estado (só leitura).');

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
            'Número máximo de tickets mais recentes a analisar (1..5000)',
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

        $meta      = $report['meta'];
        $integrity = $report['integrity'];
        $groups    = $report['comparison_groups'];

        $output->writeln(sprintf(
            '<info>SLA Telemetry Audit — %s | Instante: %s | Estado: %s | Ordenação: mais recentes primeiro</info>',
            strtoupper($agreement),
            $analysisTime,
            $status
        ));

        if ($meta['truncated']) {
            $output->writeln(sprintf(
                '<comment>Aviso: resultados cortados no limite de %d tickets mais recentes (existem mais registos para estes filtros).</comment>',
                (int) $meta['limit']
            ));
        }

        if (!$meta['uses_log_history']) {
            $output->writeln('<comment>Nota (TTO): a coincidência de prazo valida o cálculo do acordo/calendário, mas não valida transições em glpi_logs.</comment>');
        }

        $output->writeln('');

        $integrityTable = new Table($output);
        $integrityTable->setHeaderTitle('1. Integridade da Reconstrução');
        $integrityTable->setHeaders(['Métrica', 'Valor']);
        $integrityTable->setRows([
            ['Tickets analisados', $integrity['total_tickets']],
            ['Coincidência exata (0 s)', $integrity['exact_matches']],
            ['Desvios (!= 0 s)', $integrity['drift_count']],
            ['Sem comparação de prazo (ex.: em pausa)', $integrity['no_diff_comparable']],
            ['Não classificados / glpi_logs inválidos', $integrity['unclassified_count']],
            ['Concluídos incluídos na comparação', $integrity['concluded_count']],
            ['Abertos excluídos da comparação', $integrity['excluded_open_count']],
        ]);
        $integrityTable->render();
        $output->writeln('');

        $output->writeln('<info>2. Comparação de Concluídos (Cumpridos vs. Falhados) por Acordo, Calendário e Categoria</info>');
        if ($groups === []) {
            $output->writeln(sprintf(
                'Sem tickets concluídos nos filtros selecionados (%d abertos excluídos).',
                (int) $integrity['excluded_open_count']
            ));
        } else {
            foreach ($groups as $g) {
                $compTable = new Table($output);
                $compTable->setHeaderTitle(sprintf(
                    '%s [%s] — %s',
                    $g['agreement_name'],
                    $g['calendar_name'],
                    $g['category_name']
                ));
                $compTable->setHeaders([
                    'Etapa / Estado',
                    sprintf('Cumpridos (n=%d)', (int) $g['compliant']['count']),
                    sprintf('Falhados (n=%d)', (int) $g['breached']['count']),
                ]);

                $rows = [];
                if ($meta['mode'] === 'ttr') {
                    foreach (BatchAnalyzer::STATE_LABELS as $stateKey => $stateLabel) {
                        $cState = $g['compliant']['states'][$stateKey];
                        $bState = $g['breached']['states'][$stateKey];
                        $rows[] = [
                            $stateLabel,
                            self::fmtStateCell($cState['med_seconds'], (int) $cState['cases']),
                            self::fmtStateCell($bState['med_seconds'], (int) $bState['cases']),
                        ];
                    }
                } else {
                    $rows[] = [
                        'Tempo até atendimento (TTO)',
                        self::fmtStateCell($g['compliant']['med_active_seconds'], (int) $g['compliant']['count']),
                        self::fmtStateCell($g['breached']['med_active_seconds'], (int) $g['breached']['count']),
                    ];
                }

                $compTable->setRows($rows);
                $compTable->render();
                $output->writeln('');
            }
        }

        if ($integrity['drifts'] !== []) {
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
            $output->writeln('');
        }

        if ($integrity['invalid_tickets'] !== []) {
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
}
