<?php
declare(strict_types=1);
require_once __DIR__ . '/AutomationService.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Use POST.']);
        exit;
    }
    $configFile = dirname(__DIR__) . '/config.local.php';
    $config = is_file($configFile) ? require $configFile : [];
    $expected = (string)($config['automation']['import_token'] ?? '');
    $provided = trim((string)($_SERVER['HTTP_X_QU_IMPORT_TOKEN'] ?? ''));
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized.']);
        exit;
    }
    $pdo = Database::fromConfig();
    if (!$pdo) throw new RuntimeException('Database configuration is required.');
    Database::initialize($pdo);
    $input = json_decode(file_get_contents('php://input') ?: '{}', true, 512, JSON_THROW_ON_ERROR);
    if (($input['action'] ?? '') === 'claim') {
        echo json_encode(['ok' => true, 'claim' => AutomationService::claim($pdo, (string)($input['jobKey'] ?? ''))]);
    } elseif (($input['action'] ?? '') === 'finish') {
        AutomationService::finish($pdo, $input);
        echo json_encode(['ok' => true]);
    } else {
        throw new RuntimeException('Unknown worker action.');
    }
} catch (Throwable $error) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $error->getMessage()]);
}
