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

    public const STATE_LABELS = [
        'incoming' => 'Novo',
        'assigned' => 'Atribuído',
        'planned'  => 'Planeado',
        'waiting'  => 'Pendente (pausa)',
        'reopen'   => 'Solucionado → Reaberto (pausa)',
    ];

    /**
     * Executa auditoria (só leitura) sobre os tickets mais recentes e compara apenas tickets concluídos,
     * agrupados por acordo, calendário e categoria ITIL, com mediana por estado e número de casos.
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
        $mode     = str_ends_with($agreementKey, '_tto') ? 'tto' : 'ttr';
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
                'itilcategories_id',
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
            'ORDER' => ['date DESC', 'id DESC'],
            'LIMIT' => $limit + 1,
        ]);

        $tickets     = [];
        $ticketIds   = [];
        $categoryIds = [];
        $truncated   = false;

        foreach ($iterator as $row) {
            if (count($tickets) >= $limit) {
                $truncated = true;
                break;
            }
            $tickets[]     = $row;
            $ticketIds[]   = (int) $row['id'];
            $categoryIds[] = (int) ($row['itilcategories_id'] ?? 0);
        }

        $transitionsByTicket = SlaCalculator::fetchStatusTransitionsBatch($ticketIds);
        $categoryNames       = self::fetchCategoryNames($categoryIds);
        $agreementCache      = [];

        $groups            = [];
        $totalTickets      = 0;
        $exactMatches      = 0;
        $noDiffComparable  = 0;
        $unclassifiedCount = 0;
        $concludedCount    = 0;
        $excludedOpenCount = 0;
        $drifts            = [];
        $invalidTickets    = [];

        foreach ($tickets as $row) {
            $totalTickets++;
            $ticketId       = (int) $row['id'];
            $categoryId     = (int) ($row['itilcategories_id'] ?? 0);
            $categoryName   = $categoryId > 0
                ? ($categoryNames[$categoryId] ?? ('Categoria #' . $categoryId))
                : 'Sem categoria';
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
            $info     = $agree['info'];
            $eval     = $agree['evaluation'];
            $timeline = $agree['timeline'];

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

            $isConcluded = false;
            if ($mode === 'ttr') {
                if (is_array($timeline) && isset($timeline['intervals']) && $timeline['intervals'] !== []) {
                    $lastSpan    = $timeline['intervals'][count($timeline['intervals']) - 1];
                    $isConcluded = ($lastSpan['role'] === 'terminal');
                }
            } else {
                $takeIntoAccount = (string) ($row['takeintoaccountdate'] ?? '');
                $isConcluded     = $takeIntoAccount !== '' && SlaCalculator::parseDateTime($takeIntoAccount) !== null;
            }

            if (!$isConcluded) {
                $excludedOpenCount++;
                continue;
            }

            $concludedCount++;
            $agreementId   = (int) ($info['id'] ?? 0);
            $agreementName = (string) ($info['name'] ?? ('Acordo #' . $agreementId));
            $calendarId    = (int) ($info['calendar_id'] ?? 0);
            $calendarName  = (string) ($info['calendar_name'] ?? 'sem dados');
            $groupKey      = $agreementId . ':' . $calendarId . ':' . $categoryId;

            if (!isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'agreement_id'   => $agreementId,
                    'agreement_name' => $agreementName,
                    'calendar_id'    => $calendarId,
                    'calendar_name'  => $calendarName,
                    'category_id'    => $categoryId,
                    'category_name'  => $categoryName,
                    'compliant'      => self::emptyBucket(),
                    'breached'       => self::emptyBucket(),
                ];
            }

            $stateDurations = ($mode === 'ttr' && is_array($timeline) && isset($timeline['intervals']))
                ? self::extractStateDurations($timeline['intervals'])
                : [];

            $outcomeKey = ((int) $eval['margin_seconds'] >= 0) ? 'compliant' : 'breached';
            self::pushToBucket(
                $groups[$groupKey][$outcomeKey],
                $eval['active_seconds'] !== null ? (int) $eval['active_seconds'] : null,
                $stateDurations
            );
        }

        $comparisonGroups = [];
        foreach ($groups as $g) {
            $comparisonGroups[] = [
                'agreement_id'   => $g['agreement_id'],
                'agreement_name' => $g['agreement_name'],
                'calendar_id'    => $g['calendar_id'],
                'calendar_name'  => $g['calendar_name'],
                'category_id'    => $g['category_id'],
                'category_name'  => $g['category_name'],
                'compliant'      => self::summarizeBucket($g['compliant']),
                'breached'       => self::summarizeBucket($g['breached']),
            ];
        }

        usort(
            $comparisonGroups,
            static function (array $a, array $b): int {
                $totalA = $a['compliant']['count'] + $a['breached']['count'];
                $totalB = $b['compliant']['count'] + $b['breached']['count'];
                if ($totalA !== $totalB) {
                    return $totalB <=> $totalA;
                }
                return strcmp(
                    $a['agreement_name'] . '|' . $a['category_name'],
                    $b['agreement_name'] . '|' . $b['category_name']
                );
            }
        );

        return [
            'meta' => [
                'agreement'        => $agreementKey,
                'mode'             => $mode,
                'uses_log_history' => ($mode === 'ttr'),
                'analysis_time'    => $analysisTime,
                'truncated'        => $truncated,
                'limit'            => $limit,
                'filters'          => [
                    'status'   => $status,
                    'since'    => $since,
                    'until'    => $until,
                    'entity'   => $entity,
                    'entities' => $entities,
                    'limit'    => $limit,
                ],
            ],
            'integrity' => [
                'total_tickets'       => $totalTickets,
                'exact_matches'       => $exactMatches,
                'drift_count'         => count($drifts),
                'no_diff_comparable'  => $noDiffComparable,
                'unclassified_count'  => $unclassifiedCount,
                'concluded_count'     => $concludedCount,
                'excluded_open_count' => $excludedOpenCount,
                'drifts'              => $drifts,
                'invalid_tickets'     => $invalidTickets,
            ],
            'comparison_groups' => $comparisonGroups,
        ];
    }

    /**
     * Extrai os segundos acumulados por estado não terminal a partir dos intervalos de um acordo TTR.
     *
     * @param list<array{status:int, role:string, agreement_seconds:?int}> $intervals
     * @return array<string, int>
     */
    public static function extractStateDurations(array $intervals): array
    {
        $totals = [];
        foreach ($intervals as $span) {
            $secs = $span['agreement_seconds'] ?? null;
            if ($secs === null || $secs < 0) {
                continue;
            }
            $stateKey = self::resolveStateBucketKey((int) $span['status'], (string) $span['role']);
            if ($stateKey === null) {
                continue;
            }
            $totals[$stateKey] = ($totals[$stateKey] ?? 0) + (int) $secs;
        }
        return $totals;
    }

    public static function resolveStateBucketKey(int $status, string $role): ?string
    {
        if ($role === 'terminal') {
            return null;
        }
        if ($role === 'waiting_reopen') {
            return 'reopen';
        }
        return match ($status) {
            CommonITILObject::INCOMING => 'incoming',
            CommonITILObject::ASSIGNED => 'assigned',
            CommonITILObject::PLANNED  => 'planned',
            CommonITILObject::WAITING  => 'waiting',
            default                    => null,
        };
    }

    /**
     * @param list<int> $categoryIds
     * @return array<int, string>
     */
    private static function fetchCategoryNames(array $categoryIds): array
    {
        global $DB;

        $uniqueIds = array_values(array_unique(array_filter(
            array_map('intval', $categoryIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($uniqueIds === []) {
            return [];
        }

        $names    = [];
        $iterator = $DB->request([
            'SELECT' => ['id', 'completename', 'name'],
            'FROM'   => 'glpi_itilcategories',
            'WHERE'  => ['id' => $uniqueIds],
        ]);

        foreach ($iterator as $row) {
            $id    = (int) $row['id'];
            $label = trim((string) ($row['completename'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($row['name'] ?? ''));
            }
            $names[$id] = $label !== '' ? $label : ('Categoria #' . $id);
        }

        return $names;
    }

    /**
     * @return array{count:int, active:list<int>, states:array<string, list<int>>}
     */
    private static function emptyBucket(): array
    {
        $states = [];
        foreach (array_keys(self::STATE_LABELS) as $key) {
            $states[$key] = [];
        }

        return [
            'count'  => 0,
            'active' => [],
            'states' => $states,
        ];
    }

    /**
     * @param array{count:int, active:list<int>, states:array<string, list<int>>} $bucket
     * @param array<string, int> $stateDurations
     */
    private static function pushToBucket(array &$bucket, ?int $activeSeconds, array $stateDurations): void
    {
        $bucket['count']++;
        if ($activeSeconds !== null) {
            $bucket['active'][] = $activeSeconds;
        }
        foreach ($stateDurations as $stateKey => $seconds) {
            if (isset($bucket['states'][$stateKey])) {
                $bucket['states'][$stateKey][] = $seconds;
            }
        }
    }

    /**
     * @param array{count:int, active:list<int>, states:array<string, list<int>>} $bucket
     * @return array<string, mixed>
     */
    private static function summarizeBucket(array $bucket): array
    {
        $statesSummary = [];
        foreach (array_keys(self::STATE_LABELS) as $key) {
            $values              = $bucket['states'][$key];
            $statesSummary[$key] = [
                'cases'       => count($values),
                'med_seconds' => self::median($values),
            ];
        }

        return [
            'count'              => $bucket['count'],
            'med_active_seconds' => self::median($bucket['active']),
            'states'             => $statesSummary,
        ];
    }

    /**
     * @param list<int> $values
     */
    public static function median(array $values): ?int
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
