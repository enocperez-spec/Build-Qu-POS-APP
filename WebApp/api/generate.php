<?php
declare(strict_types=1);

require_once __DIR__ . '/ReportService.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/AuthService.php';

header('Content-Type: application/json');

$started = microtime(true);
$logId = null;
$lockAcquired = false;
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Use POST to generate a report.']);
        exit;
    }

    if (!isset($_FILES['currentCsv']) || !is_uploaded_file($_FILES['currentCsv']['tmp_name'])) {
        throw new RuntimeException('Upload a current terminal CSV first.');
    }

    $pdo = Database::fromConfig();
    if (!$pdo) {
        throw new RuntimeException('Database configuration is required for CSV uploads.');
    }
    $actingUser = Auth::requireSection($pdo, Database::SECTION_UPLOAD);
    if (!Database::acquireApiLock($pdo, Database::JOB_TERMINALS, 'manual-terminal-import')) {
        throw new RuntimeException('A QU EI terminal data import is already running.');
    }
    $lockAcquired = true;
    $logId = Database::startApiLog($pdo, 'Manual Import', $actingUser, 1, Database::JOB_TERMINALS);

    $result = ReportService::generate($_FILES['currentCsv'], null, dirname(__DIR__), $pdo);
    Database::saveReport($pdo, $result);
    $upload = Database::getCsvUpload($pdo, (int)$result['currentUploadId']);
    $records = (int)($upload['rowCount'] ?? 0);
    Database::finishApiLog($pdo, $logId, 'Successful', [
        'attempts' => 1,
        'recordsReceived' => $records,
        'recordsAdded' => $records,
        'recordsUpdated' => 0,
        'recordsSkipped' => 0,
        'durationMs' => (int)((microtime(true) - $started) * 1000),
    ], Database::JOB_TERMINALS);
    Database::releaseApiLock($pdo, Database::JOB_TERMINALS);
    $lockAcquired = false;
    SecurityService::audit($pdo, $actingUser, 'file_upload', 'Terminal CSV uploaded and report generated', 'csv_upload', (string)($result['currentUploadId'] ?? ''), (string)$_FILES['currentCsv']['name'], 'successful', [
        'terminalCount' => (int)($result['report']['summary']['posAppTerminals'] ?? 0),
        'reportName' => $result['htmlFile'] ?? null,
    ]);
    $result['databaseSaved'] = true;
    echo json_encode(['ok' => true] + $result);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $logId) {
        Database::finishApiLog($pdo, $logId, 'Failed', [
            'attempts' => 1,
            'durationMs' => (int)((microtime(true) - $started) * 1000),
            'errorMessage' => $exception->getMessage(),
        ], Database::JOB_TERMINALS);
    }
    if (isset($pdo) && $pdo instanceof PDO && $lockAcquired) {
        Database::releaseApiLock($pdo, Database::JOB_TERMINALS);
    }
    if (isset($pdo, $actingUser) && $pdo instanceof PDO) {
        SecurityService::audit($pdo, $actingUser, 'file_upload', 'Terminal CSV upload and report generation', 'csv_file', null, $_FILES['currentCsv']['name'] ?? null, 'failed', [], $exception->getMessage());
    }
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $exception->getMessage()]);
}
