<?php

declare(strict_types=1);

if (!class_exists('CommonITILObject')) {
    class CommonITILObject
    {
        public const INCOMING = 1;
        public const ASSIGNED = 2;
        public const PLANNED  = 3;
        public const WAITING  = 4;
        public const SOLVED   = 5;
        public const CLOSED   = 6;
    }
}

if (!class_exists('LevelAgreement')) {
    class LevelAgreement
    {
        private int $durationSeconds;

        public function __construct(int $durationSeconds = 0)
        {
            $this->durationSeconds = $durationSeconds;
        }

        public function getActiveTimeBetween(string $start, string $end): int
        {
            $s = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $start);
            $e = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $end);
            if (!$s || !$e) {
                return 0;
            }
            return max(0, $e->getTimestamp() - $s->getTimestamp());
        }

        public function computeDate(string $startDate, int $additionalDelay = 0): string
        {
            $s = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $startDate);
            if (!$s) {
                return '';
            }
            return $s->modify('+' . ($this->durationSeconds + $additionalDelay) . ' seconds')->format('Y-m-d H:i:s');
        }
    }
}

require_once dirname(__DIR__) . '/src/SlaCalculator.php';
require_once dirname(__DIR__) . '/src/BatchAnalyzer.php';

use GlpiPlugin\Slatelemetry\BatchAnalyzer;
use GlpiPlugin\Slatelemetry\SlaCalculator;

$passed = 0;
$failed = 0;

function assertSameValue(mixed $expected, mixed $actual, string $label): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        echo "[PASS] {$label}\n";
        return;
    }

    $failed++;
    echo "[FAIL] {$label}\n";
    echo '       Esperado: ' . var_export($expected, true) . "\n";
    echo '       Obtido:   ' . var_export($actual, true) . "\n";
}

// 1. Classificação de estados (inclui reabertura vs. fecho)
assertSameValue('active', SlaCalculator::classifyIntervalStatus(CommonITILObject::ASSIGNED, CommonITILObject::WAITING), 'ASSIGNED -> active');
assertSameValue('waiting', SlaCalculator::classifyIntervalStatus(CommonITILObject::WAITING, CommonITILObject::ASSIGNED), 'WAITING -> waiting');
assertSameValue('waiting_reopen', SlaCalculator::classifyIntervalStatus(CommonITILObject::SOLVED, CommonITILObject::ASSIGNED), 'SOLVED seguido de ASSIGNED -> waiting_reopen');
assertSameValue('terminal', SlaCalculator::classifyIntervalStatus(CommonITILObject::SOLVED, CommonITILObject::CLOSED), 'SOLVED seguido de CLOSED -> terminal');
assertSameValue('terminal', SlaCalculator::classifyIntervalStatus(CommonITILObject::SOLVED, null), 'SOLVED final -> terminal');
assertSameValue('terminal', SlaCalculator::classifyIntervalStatus(CommonITILObject::CLOSED, null), 'CLOSED final -> terminal');
assertSameValue(true, SlaCalculator::isWaitingRole('waiting'), 'isWaitingRole(waiting) === true');
assertSameValue(true, SlaCalculator::isWaitingRole('waiting_reopen'), 'isWaitingRole(waiting_reopen) === true');
assertSameValue(false, SlaCalculator::isWaitingRole('active'), 'isWaitingRole(active) === false');

// 2. Parsing e diferença de datas
assertSameValue(120, SlaCalculator::diffSeconds('2026-12-23 10:00:00', '2026-12-23 10:02:00'), 'diffSeconds positivo');
assertSameValue(-60, SlaCalculator::diffSeconds('2026-12-23 10:02:00', '2026-12-23 10:01:00'), 'diffSeconds negativo');
assertSameValue(null, SlaCalculator::diffSeconds('data-invalida', '2026-12-23 10:01:00'), 'diffSeconds com data inválida devolve null');

// 3. Linha temporal: pausa em Pending + reabertura após Solved
$ticketReopen = [
    'date'   => '2026-12-23 10:40:10',
    'status' => CommonITILObject::ASSIGNED,
];
$transitionsReopen = [
    ['id' => 1, 'date_mod' => '2026-12-23 10:40:10', 'old_value' => CommonITILObject::INCOMING, 'new_value' => CommonITILObject::ASSIGNED],
    ['id' => 2, 'date_mod' => '2026-12-23 10:52:38', 'old_value' => CommonITILObject::ASSIGNED, 'new_value' => CommonITILObject::WAITING],
    ['id' => 3, 'date_mod' => '2026-12-23 10:54:39', 'old_value' => CommonITILObject::WAITING, 'new_value' => CommonITILObject::SOLVED],
    ['id' => 4, 'date_mod' => '2026-12-23 10:55:05', 'old_value' => CommonITILObject::SOLVED, 'new_value' => CommonITILObject::ASSIGNED],
];
$tlReopen = SlaCalculator::buildBaseTimeline($ticketReopen, $transitionsReopen, '2026-12-23 10:55:34', true);
assertSameValue(true, $tlReopen['valid'], 'Reabertura: timeline válida');
assertSameValue(5, count($tlReopen['intervals']), 'Reabertura: 5 intervalos');
assertSameValue(777, $tlReopen['active_wall_seconds'], 'Reabertura: 748s + 29s = 777s ativos');
assertSameValue(147, $tlReopen['waiting_wall_seconds'], 'Reabertura: 121s Pending + 26s Solved reaberto = 147s pausa');
assertSameValue('waiting_reopen', $tlReopen['intervals'][3]['role'], 'Reabertura: intervalo Solved marcado como waiting_reopen');
assertSameValue(true, $tlReopen['intervals'][4]['ongoing'], 'Reabertura: último intervalo marcado como ongoing');

// 4. Linha temporal: Solved -> Closed
$ticketClosed = [
    'date'   => '2026-12-23 09:00:00',
    'status' => CommonITILObject::CLOSED,
];
$transitionsClosed = [
    ['id' => 10, 'date_mod' => '2026-12-23 09:30:00', 'old_value' => CommonITILObject::ASSIGNED, 'new_value' => CommonITILObject::SOLVED],
    ['id' => 11, 'date_mod' => '2026-12-23 10:00:00', 'old_value' => CommonITILObject::SOLVED, 'new_value' => CommonITILObject::CLOSED],
];
$tlClosed = SlaCalculator::buildBaseTimeline($ticketClosed, $transitionsClosed, '2026-12-23 11:00:00', true);
assertSameValue(true, $tlClosed['valid'], 'Fecho normal: timeline válida');
assertSameValue(1800, $tlClosed['active_wall_seconds'], 'Fecho normal: apenas 1800s ativos antes de Solved');
assertSameValue(0, $tlClosed['waiting_wall_seconds'], 'Fecho normal: 0s em pausa');
assertSameValue('terminal', $tlClosed['intervals'][1]['role'], 'Fecho normal: Solved -> terminal');
assertSameValue('terminal', $tlClosed['intervals'][2]['role'], 'Fecho normal: Closed -> terminal');

// 5. Fail-closed: histórico inválido e ordem temporal inválida
$tlInvalidLogs = SlaCalculator::buildBaseTimeline($ticketReopen, [], '2026-12-23 11:00:00', false);
assertSameValue(false, $tlInvalidLogs['valid'], 'Fail-closed (glpi_logs inválido): valid === false');
assertSameValue([], $tlInvalidLogs['intervals'], 'Fail-closed (glpi_logs inválido): intervalos vazios');
assertSameValue(null, $tlInvalidLogs['active_wall_seconds'], 'Fail-closed (glpi_logs inválido): active === null');
assertSameValue(null, $tlInvalidLogs['waiting_wall_seconds'], 'Fail-closed (glpi_logs inválido): waiting === null');

$transitionsOutOfOrder = [
    ['id' => 20, 'date_mod' => '2026-12-23 08:59:00', 'old_value' => CommonITILObject::ASSIGNED, 'new_value' => CommonITILObject::WAITING],
];
$tlOutOfOrder = SlaCalculator::buildBaseTimeline($ticketClosed, $transitionsOutOfOrder, '2026-12-23 11:00:00', true);
assertSameValue(false, $tlOutOfOrder['valid'], 'Fail-closed (ordem temporal inválida): valid === false');
assertSameValue(null, $tlOutOfOrder['active_wall_seconds'], 'Fail-closed (ordem temporal inválida): active === null');

// 6. Ticket sem transições
$ticketSingle = [
    'date'   => '2026-12-23 09:00:00',
    'status' => CommonITILObject::ASSIGNED,
];
$tlSingle = SlaCalculator::buildBaseTimeline($ticketSingle, [], '2026-12-23 10:00:00', true);
assertSameValue(true, $tlSingle['valid'], 'Sem transições: timeline válida');
assertSameValue(1, count($tlSingle['intervals']), 'Sem transições: 1 intervalo');
assertSameValue(3600, $tlSingle['active_wall_seconds'], 'Sem transições: 3600s ativos');
assertSameValue(0, $tlSingle['waiting_wall_seconds'], 'Sem transições: 0s pausa');

// 7. Agrupamento em lote (fail-closed isolado por ticket)
$batchRows = [
    ['id' => 100, 'items_id' => 10, 'date_mod' => '2026-12-23 09:10:00', 'old_value' => '2', 'new_value' => '4'],
    ['id' => 101, 'items_id' => 11, 'date_mod' => '2026-12-23 09:15:00', 'old_value' => 'Assigned', 'new_value' => '4'],
    ['id' => 102, 'items_id' => 11, 'date_mod' => '2026-12-23 09:20:00', 'old_value' => '4', 'new_value' => '2'],
    ['id' => 103, 'items_id' => 10, 'date_mod' => '2026-12-23 09:25:00', 'old_value' => '4', 'new_value' => '2'],
];
$grouped = SlaCalculator::groupTransitionRows($batchRows, [10, 11, 12]);
assertSameValue(true, $grouped[10]['valid'], 'Batch group: ticket 10 válido');
assertSameValue(2, count($grouped[10]['transitions']), 'Batch group: ticket 10 tem 2 transições');
assertSameValue(false, $grouped[11]['valid'], 'Batch group: ticket 11 invalidado (fail-closed isolado)');
assertSameValue([], $grouped[11]['transitions'], 'Batch group: ticket 11 sem transições após erro');
assertSameValue(1, $grouped[11]['invalid_rows'], 'Batch group: ticket 11 contabiliza 1 linha inválida');
assertSameValue(true, $grouped[12]['valid'], 'Batch group: ticket 12 sem registos permanece válido');
assertSameValue([], $grouped[12]['transitions'], 'Batch group: ticket 12 tem 0 transições');

// 8. Avaliação TTR: margem, data-limite, pausa + reabertura, suspensão e desvio
$sla4hInfo = [
    'has_agreement'      => true,
    'supported'          => true,
    'object'             => new LevelAgreement(14400),
    'duration_seconds'   => 14400,
    'work_in_days'       => false,
    'unsupported_reason' => null,
];

// 8a. TTR cumprido com 10m de pausa + 5m de reabertura -> prazo desloca +15m
$evalTtrCompliant = SlaCalculator::evaluateTtr(
    ['time_to_resolve' => '2026-12-23 13:15:00'],
    [
        'valid'                     => true,
        'active_wall_seconds'       => 3600,
        'active_agreement_seconds'  => 3600,
        'waiting_agreement_seconds' => 900,
        'intervals'                 => [
            ['status' => CommonITILObject::ASSIGNED, 'start' => '2026-12-23 09:00:00', 'end' => '2026-12-23 09:30:00', 'agreement_seconds' => 1800, 'role' => 'active'],
            ['status' => CommonITILObject::WAITING, 'start' => '2026-12-23 09:30:00', 'end' => '2026-12-23 09:40:00', 'agreement_seconds' => 600, 'role' => 'waiting'],
            ['status' => CommonITILObject::SOLVED, 'start' => '2026-12-23 09:40:00', 'end' => '2026-12-23 09:45:00', 'agreement_seconds' => 300, 'role' => 'waiting_reopen'],
            ['status' => CommonITILObject::ASSIGNED, 'start' => '2026-12-23 09:45:00', 'end' => '2026-12-23 10:15:00', 'agreement_seconds' => 1800, 'role' => 'active'],
            ['status' => CommonITILObject::SOLVED, 'start' => '2026-12-23 10:15:00', 'end' => '2026-12-23 11:00:00', 'agreement_seconds' => 2700, 'role' => 'terminal'],
        ],
    ],
    $sla4hInfo,
    '2026-12-23 09:00:00',
    'time_to_resolve',
    '2026-12-23 11:00:00'
);
assertSameValue('2026-12-23 13:15:00', $evalTtrCompliant['calculated_deadline'], 'TTR cumprido: prazo deslocado +15m');
assertSameValue(10800, $evalTtrCompliant['margin_seconds'], 'TTR cumprido: margem +3h (10800s)');
assertSameValue(0, $evalTtrCompliant['diff_vs_glpi_seconds'], 'TTR cumprido: diff 0s face ao GLPI');
assertSameValue('Cumprido', $evalTtrCompliant['status_note'], 'TTR cumprido: estado Cumprido');

// 8b. TTR falhado + deteção de desvio (+60s face ao prazo GLPI)
$evalTtrBreached = SlaCalculator::evaluateTtr(
    ['time_to_resolve' => '2026-12-23 12:59:00'],
    [
        'valid'                     => true,
        'active_wall_seconds'       => 18000,
        'active_agreement_seconds'  => 18000,
        'waiting_agreement_seconds' => 0,
        'intervals'                 => [
            ['status' => CommonITILObject::ASSIGNED, 'start' => '2026-12-23 09:00:00', 'end' => '2026-12-23 14:00:00', 'agreement_seconds' => 18000, 'role' => 'active'],
            ['status' => CommonITILObject::SOLVED, 'start' => '2026-12-23 14:00:00', 'end' => '2026-12-23 14:10:00', 'agreement_seconds' => 600, 'role' => 'terminal'],
        ],
    ],
    $sla4hInfo,
    '2026-12-23 09:00:00',
    'time_to_resolve',
    '2026-12-23 14:10:00'
);
assertSameValue('2026-12-23 13:00:00', $evalTtrBreached['calculated_deadline'], 'TTR falhado: prazo reconstruído 13:00:00');
assertSameValue(-3600, $evalTtrBreached['margin_seconds'], 'TTR falhado: margem -1h (-3600s)');
assertSameValue(60, $evalTtrBreached['diff_vs_glpi_seconds'], 'TTR falhado: desvio +60s detetado');
assertSameValue('Fora do prazo', $evalTtrBreached['status_note'], 'TTR falhado: estado Fora do prazo');

// 8c. TTR em pausa dentro do prazo -> prazo suspenso (null) e sem diff
$evalTtrPaused = SlaCalculator::evaluateTtr(
    ['time_to_resolve' => '2026-12-23 13:00:00'],
    [
        'valid'                     => true,
        'active_wall_seconds'       => 1800,
        'active_agreement_seconds'  => 1800,
        'waiting_agreement_seconds' => 600,
        'intervals'                 => [
            ['status' => CommonITILObject::ASSIGNED, 'start' => '2026-12-23 09:00:00', 'end' => '2026-12-23 09:30:00', 'agreement_seconds' => 1800, 'role' => 'active'],
            ['status' => CommonITILObject::WAITING, 'start' => '2026-12-23 09:30:00', 'end' => '2026-12-23 09:40:00', 'agreement_seconds' => 600, 'role' => 'waiting'],
        ],
    ],
    $sla4hInfo,
    '2026-12-23 09:00:00',
    'time_to_resolve',
    '2026-12-23 09:40:00'
);
assertSameValue(null, $evalTtrPaused['calculated_deadline'], 'TTR em pausa: calculated_deadline === null');
assertSameValue(null, $evalTtrPaused['diff_vs_glpi_seconds'], 'TTR em pausa: diff === null');
assertSameValue(12600, $evalTtrPaused['margin_seconds'], 'TTR em pausa: margem congelada em +3h30m');

// 9. Avaliação TTO: cumprido vs. falhado
$slaTto30mInfo = [
    'has_agreement'      => true,
    'supported'          => true,
    'object'             => new LevelAgreement(1800),
    'duration_seconds'   => 1800,
    'work_in_days'       => false,
    'unsupported_reason' => null,
];
$evalTtoOk = SlaCalculator::evaluateTto(
    ['time_to_own' => '2026-12-23 09:30:00', 'takeintoaccountdate' => '2026-12-23 09:10:00'],
    $slaTto30mInfo,
    '2026-12-23 09:00:00',
    'time_to_own',
    '2026-12-23 11:00:00'
);
assertSameValue('2026-12-23 09:30:00', $evalTtoOk['calculated_deadline'], 'TTO cumprido: prazo 09:30:00');
assertSameValue(600, $evalTtoOk['active_seconds'], 'TTO cumprido: 600s até atendimento');
assertSameValue(1200, $evalTtoOk['margin_seconds'], 'TTO cumprido: margem +20m (1200s)');
assertSameValue(0, $evalTtoOk['diff_vs_glpi_seconds'], 'TTO cumprido: diff 0s');

$evalTtoFail = SlaCalculator::evaluateTto(
    ['time_to_own' => '2026-12-23 09:30:00', 'takeintoaccountdate' => '2026-12-23 09:45:00'],
    $slaTto30mInfo,
    '2026-12-23 09:00:00',
    'time_to_own',
    '2026-12-23 11:00:00'
);
assertSameValue(-900, $evalTtoFail['margin_seconds'], 'TTO falhado: margem -15m (-900s)');

// 10. Extração de durações por estado e mediana (BatchAnalyzer)
$stateDurs = BatchAnalyzer::extractStateDurations([
    ['status' => CommonITILObject::INCOMING, 'role' => 'active', 'agreement_seconds' => 300],
    ['status' => CommonITILObject::ASSIGNED, 'role' => 'active', 'agreement_seconds' => 1200],
    ['status' => CommonITILObject::WAITING, 'role' => 'waiting', 'agreement_seconds' => 600],
    ['status' => CommonITILObject::SOLVED, 'role' => 'waiting_reopen', 'agreement_seconds' => 120],
    ['status' => CommonITILObject::ASSIGNED, 'role' => 'active', 'agreement_seconds' => 400],
    ['status' => CommonITILObject::SOLVED, 'role' => 'terminal', 'agreement_seconds' => 5000],
]);
assertSameValue(300, $stateDurs['incoming'], 'Estados: incoming = 300s');
assertSameValue(1600, $stateDurs['assigned'], 'Estados: assigned acumulado = 1200 + 400 = 1600s');
assertSameValue(600, $stateDurs['waiting'], 'Estados: waiting = 600s');
assertSameValue(120, $stateDurs['reopen'], 'Estados: reopen = 120s');
assertSameValue(false, isset($stateDurs['planned']), 'Estados: planned ausente quando não visitado');
assertSameValue(300, BatchAnalyzer::median([900, 100, 300]), 'Mediana ímpar');
assertSameValue(250, BatchAnalyzer::median([400, 100, 300, 200]), 'Mediana par');

echo "\nResumo: {$passed} passou, {$failed} falhou.\n";
exit($failed > 0 ? 1 : 0);
