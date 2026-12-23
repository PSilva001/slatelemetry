<?php

declare(strict_types=1);

namespace GlpiPlugin\Slatelemetry;

use CommonITILObject;

final class BatchAnalyzer
{
    public const AGREEMENT_ID_FIELDS = [
        'sla_ttr' => 'slas_id_ttr',
        'sla_tto' => 'slas_id_tto',
        'ola_ttr' => 'olas_id_ttr',
        'ola_tto' => 'olas_id_tto',
    ];

    /**
     * Executa auditoria e comparação (cumpridos vs. em curso vs. falhados) sobre um lote de tickets (só leitura).
     * Utiliza prefetch de glpi_logs em lote e cache de acordos/calendários para evitar queries N+1.
     *
     * @param array{
     *   agreement?: string,
     *   status?: string,
     *   since?: ?string,
     *   until?: ?string,
     *   entity?: ?int,
     *   entities?: ?list<int>,
     *   limit?: int
     * } $filters
     * @return array<string, mixed>
     */
    public static function analyze(array $filters, string $analysisTime): array
    {
        global $DB;

        $agreementKey = (string) ($filters['agreement'] ?? 'sla_ttr');
        if (!isset(self::AGREEMENT_ID_FIELDS[$agreementKey])) {
            throw new \InvalidArgumentException('Acordo inválido: ' . $agreementKey);
        }

        $idField  = self::AGREEMENT_ID_FIELDS[$agreementKey];
        $status   = (string) ($filters['status'] ?? 'all');
        $since    = isset($filters['since']) && $filters['since'] !== '' ? (string) $filters['since'] : null;
        $until    = isset($filters['until']) && $filters['until'] !== '' ? (string) $filters['until'] : null;
        $entity   = isset($filters['entity']) && $filters['entity'] !== null ? (int) $filters['entity'] : null;
        $entities = isset($filters['entities']) && is_array($filters['entities'])
            ? array_values(array_unique(array_map('intval', $filters['entities'])))
            : null;
        $limit    = max(1, min(5000, (int) ($filters['limit'] ?? 500)));

        $where = [
            'is_deleted' => 0,
            $idField     => ['>', 0],
        ];

        if ($entities !== null && $entities !== []) {
            $where['entities_id'] = $entities;
        } elseif ($entity !== null && $entity >= 0) {
            $where['entities_id'] = $entity;
        }

        if ($status === 'closed') {
            $where['status'] = [CommonITILObject::SOLVED, CommonITILObject::CLOSED];
        } elseif ($status === 'open') {
            $where['NOT'] = ['status' => [CommonITILObject::SOLVED, CommonITILObject::CLOSED]];
        }

        if ($since !== null) {
            $where[] = ['date' => ['>=', strlen($since) === 10 ? $since . ' 00:00:00' : $since]];
        }
        if ($until !== null) {
            $where[] = ['date' => ['<=', strlen($until) === 10 ? $until . ' 23:59:59' : $until]];
        }

        $iterator = $DB->request([
            'SELECT' => [
                'id',
                'name',
                'entities_id',
                'status',
                'date',
                'takeintoaccountdate',
                'slas_id_ttr',
                'slas_id_tto',
                'olas_id_ttr',
                'olas_id_tto',
                'time_to_resolve',
                'time_to_own',
                'internal_time_to_resolve',
                'internal_time_to_own',
                'ola_ttr_begin_date',
                'ola_tto_begin_date',
                'sla_waiting_duration',
                'ola_waiting_duration',
            ],
            'FROM'  => 'glpi_tickets',
            'WHERE' => $where,
            'ORDER' => ['id ASC'],
            'LIMIT' => $limit,
        ]);

        $tickets   = [];
        $ticketIds = [];
        foreach ($iterator as $row) {
            $tickets[]   = $row;
            $ticketIds[] = (int) $row['id'];
        }

        $transitionsByTicket = SlaCalculator::fetchStatusTransitionsBatch($ticketIds);
        $agreementCache      = [];

        $compliant  = self::emptyBucket();
        $inProgress = self::emptyBucket();
        $breached   = self::emptyBucket();

        $totalTickets      = 0;
        $exactMatches      = 0;
        $noDiffComparable  = 0;
        $unclassifiedCount = 0;
        $drifts            = [];
        $invalidTickets    = [];

        foreach ($tickets as $row) {
            $totalTickets++;
            $ticketId       = (int) $row['id'];
            $transitionData = $transitionsByTicket[$ticketId] ?? [
                'valid'        => true,
                'transitions'  => [],
                'invalid_rows' => 0,
            ];

            $result   = SlaCalculator::analyze(
                $row,
                $analysisTime,
                [$agreementKey],
                $transitionData,
                $agreementCache
            );
            $agree    = $result['agreements'][$agreementKey];
            $eval     = $agree['evaluation'];
            $timeline = $agree['timeline'];
            $mode     = (string) ($agree['mode'] ?? 'ttr');

            $diff = $eval['diff_vs_glpi_seconds'];
            if ($diff === 0) {
                $exactMatches++;
            } elseif ($diff !== null) {
                $drifts[] = [
                    'ticket_id'           => $ticketId,
                    'name'                => (string) ($row['name'] ?? ''),
                    'status'              => (int) ($row['status'] ?? 0),
                    'glpi_deadline'       => (string) ($eval['glpi_deadline'] ?? ''),
                    'calculated_deadline' => (string) ($eval['calculated_deadline'] ?? ''),
                    'diff_seconds'        => (int) $diff,
                ];
            } else {
                $noDiffComparable++;
            }

            if (!$result['transitions_valid'] || $eval['margin_seconds'] === null) {
                $unclassifiedCount++;
                $invalidTickets[] = [
                    'ticket_id' => $ticketId,
                    'name'      => (string) ($row['name'] ?? ''),
                    'reason'    => (string) ($eval['status_note'] ?? 'sem dados'),
                ];
                continue;
            }

            $pauseCount  = 0;
            $reopenCount = 0;
            $isConcluded = false;

            if ($mode === 'ttr') {
                if (is_array($timeline) && isset($timeline['intervals']) && $timeline['intervals'] !== []) {
                    foreach ($timeline['intervals'] as $span) {
                        if ($span['role'] === 'waiting') {
                            $pauseCount++;
                        } elseif ($span['role'] === 'waiting_reopen') {
                            $pauseCount++;
                            $reopenCount++;
                        }
                    }
                    $lastSpan    = $timeline['intervals'][count($timeline['intervals']) - 1];
                    $isConcluded = ($lastSpan['role'] === 'terminal');
                }
            } else {
                $takeIntoAccount = (string) ($row['takeintoaccountdate'] ?? '');
                $isConcluded     = $takeIntoAccount !== '' && SlaCalculator::parseDateTime($takeIntoAccount) !== null;
            }

            $margin = (int) $eval['margin_seconds'];
            if ($margin < 0) {
                self::pushToBucket($breached, $eval, $pauseCount, $reopenCount);
            } elseif ($isConcluded) {
                self::pushToBucket($compliant, $eval, $pauseCount, $reopenCount);
            } else {
                self::pushToBucket($inProgress, $eval, $pauseCount, $reopenCount);
            }
        }

        return [
            'meta' => [
                'agreement'     => $agreementKey,
                'analysis_time' => $analysisTime,
                'filters'       => [
                    'status'   => $status,
                    'since'    => $since,
                    'until'    => $until,
                    'entity'   => $entity,
                    'entities' => $entities,
                    'limit'    => $limit,
                ],
            ],
            'integrity' => [
                'total_tickets'      => $totalTickets,
                'exact_matches'      => $exactMatches,
                'drift_count'        => count($drifts),
                'no_diff_comparable' => $noDiffComparable,
                'unclassified_count' => $unclassifiedCount,
                'drifts'             => $drifts,
                'invalid_tickets'    => $invalidTickets,
            ],
            'comparison' => [
                'compliant'   => self::summarizeBucket($compliant),
                'in_progress' => self::summarizeBucket($inProgress),
                'breached'    => self::summarizeBucket($breached),
            ],
        ];
    }

    /**
     * @return array{count:int, active:list<int>, waiting:list<int>, margin:list<int>, pauses:list<int>, reopens:list<int>}
     */
    private static function emptyBucket(): array
    {
        return [
            'count'   => 0,
            'active'  => [],
            'waiting' => [],
            'margin'  => [],
            'pauses'  => [],
            'reopens' => [],
        ];
    }

    /**
     * @param array{count:int, active:list<int>, waiting:list<int>, margin:list<int>, pauses:list<int>, reopens:list<int>} $bucket
     * @param array<string, mixed> $eval
     */
    private static function pushToBucket(array &$bucket, array $eval, int $pauseCount, int $reopenCount): void
    {
        $bucket['count']++;
        if ($eval['active_seconds'] !== null) {
            $bucket['active'][] = (int) $eval['active_seconds'];
        }
        if ($eval['waiting_seconds'] !== null) {
            $bucket['waiting'][] = (int) $eval['waiting_seconds'];
        }
        if ($eval['margin_seconds'] !== null) {
            $bucket['margin'][] = (int) $eval['margin_seconds'];
        }
        $bucket['pauses'][]  = $pauseCount;
        $bucket['reopens'][] = $reopenCount;
    }

    /**
     * @param array{count:int, active:list<int>, waiting:list<int>, margin:list<int>, pauses:list<int>, reopens:list<int>} $bucket
     * @return array<string, mixed>
     */
    private static function summarizeBucket(array $bucket): array
    {
        return [
            'count'               => $bucket['count'],
            'avg_active_seconds'  => self::avg($bucket['active']),
            'med_active_seconds'  => self::median($bucket['active']),
            'avg_waiting_seconds' => self::avg($bucket['waiting']),
            'med_waiting_seconds' => self::median($bucket['waiting']),
            'avg_margin_seconds'  => self::avg($bucket['margin']),
            'med_margin_seconds'  => self::median($bucket['margin']),
            'avg_pauses'          => self::avgFloat($bucket['pauses']),
            'avg_reopens'         => self::avgFloat($bucket['reopens']),
        ];
    }

    /**
     * @param list<int> $values
     */
    private static function avg(array $values): ?int
    {
        if ($values === []) {
            return null;
        }
        return (int) round(array_sum($values) / count($values));
    }

    /**
     * @param list<int> $values
     */
    private static function avgFloat(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        return round(array_sum($values) / count($values), 2);
    }

    /**
     * @param list<int> $values
     */
    private static function median(array $values): ?int
    {
        $count = count($values);
        if ($count === 0) {
            return null;
        }
        sort($values, SORT_NUMERIC);
        $mid = intdiv($count, 2);
        if ($count % 2 === 1) {
            return $values[$mid];
        }
        return (int) round(($values[$mid - 1] + $values[$mid]) / 2);
    }
}
