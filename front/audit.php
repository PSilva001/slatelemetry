<?php

declare(strict_types=1);

use GlpiPlugin\Slatelemetry\AuditReport;
use GlpiPlugin\Slatelemetry\BatchAnalyzer;

Session::checkCentralAccess();
if (!AuditReport::canView()) {
    Html::displayRightError();
}

$agreement = (string) ($_GET['agreement'] ?? 'sla_ttr');
if (!isset(BatchAnalyzer::AGREEMENT_ID_FIELDS[$agreement])) {
    $agreement = 'sla_ttr';
}

$status = (string) ($_GET['status'] ?? 'all');
if (!in_array($status, ['all', 'open', 'closed'], true)) {
    $status = 'all';
}

$sinceRaw = trim((string) ($_GET['since'] ?? ''));
$since    = preg_match('/^\d{4}-\d{2}-\d{2}$/', $sinceRaw) === 1 ? $sinceRaw : null;

$untilRaw = trim((string) ($_GET['until'] ?? ''));
$until    = preg_match('/^\d{4}-\d{2}-\d{2}$/', $untilRaw) === 1 ? $untilRaw : null;

$limit = max(1, min(5000, (int) ($_GET['limit'] ?? 500)));

$activeEntities = isset($_SESSION['glpiactiveentities']) && is_array($_SESSION['glpiactiveentities'])
    ? array_values(array_map('intval', $_SESSION['glpiactiveentities']))
    : [0];

$filters = [
    'agreement' => $agreement,
    'status'    => $status,
    'since'     => $since,
    'until'     => $until,
    'entities'  => $activeEntities,
    'limit'     => $limit,
];

$analysisTime = (string) ($_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'));
$report       = BatchAnalyzer::analyze($filters, $analysisTime);

if (($_GET['export'] ?? '') === 'json') {
    $filename = sprintf('slatelemetry-audit-%s-%s.json', $agreement, date('Ymd-His'));
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

Html::header(AuditReport::getMenuName(), $_SERVER['PHP_SELF'], 'helpdesk', AuditReport::class);
AuditReport::render($filters, $report);
Html::footer();
