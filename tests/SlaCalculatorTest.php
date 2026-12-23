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

require_once dirname(__DIR__) . '/src/SlaCalculator.php';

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

// 4. Linha temporal: Solved -> Closed (sem reabertura não soma pausa nem tempo ativo)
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

// 5. Fail-closed: histórico marcado como inválido (ex.: registo não numérico em glpi_logs)
$tlInvalidLogs = SlaCalculator::buildBaseTimeline($ticketReopen, [], '2026-12-23 11:00:00', false);
assertSameValue(false, $tlInvalidLogs['valid'], 'Fail-closed (glpi_logs inválido): valid === false');
assertSameValue([], $tlInvalidLogs['intervals'], 'Fail-closed (glpi_logs inválido): intervalos vazios');
assertSameValue(null, $tlInvalidLogs['active_wall_seconds'], 'Fail-closed (glpi_logs inválido): active === null');
assertSameValue(null, $tlInvalidLogs['waiting_wall_seconds'], 'Fail-closed (glpi_logs inválido): waiting === null');

// 6. Fail-closed: transição com timestamp anterior à abertura do ticket
$transitionsOutOfOrder = [
    ['id' => 20, 'date_mod' => '2026-12-23 08:59:00', 'old_value' => CommonITILObject::ASSIGNED, 'new_value' => CommonITILObject::WAITING],
];
$tlOutOfOrder = SlaCalculator::buildBaseTimeline($ticketClosed, $transitionsOutOfOrder, '2026-12-23 11:00:00', true);
assertSameValue(false, $tlOutOfOrder['valid'], 'Fail-closed (ordem temporal inválida): valid === false');
assertSameValue(null, $tlOutOfOrder['active_wall_seconds'], 'Fail-closed (ordem temporal inválida): active === null');

// 7. Ticket sem transições (estado único desde a abertura)
$ticketSingle = [
    'date'   => '2026-12-23 09:00:00',
    'status' => CommonITILObject::ASSIGNED,
];
$tlSingle = SlaCalculator::buildBaseTimeline($ticketSingle, [], '2026-12-23 10:00:00', true);
assertSameValue(true, $tlSingle['valid'], 'Sem transições: timeline válida');
assertSameValue(1, count($tlSingle['intervals']), 'Sem transições: 1 intervalo');
assertSameValue(3600, $tlSingle['active_wall_seconds'], 'Sem transições: 3600s ativos');
assertSameValue(0, $tlSingle['waiting_wall_seconds'], 'Sem transições: 0s pausa');

// 8. Agrupamento em lote (fail-closed isolado por ticket)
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

echo "\nResumo: {$passed} passou, {$failed} falhou.\n";
exit($failed > 0 ? 1 : 0);
