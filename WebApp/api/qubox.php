<?php
declare(strict_types=1);
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/QuBoxService.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Use GET.']);
        exit;
    }
    $pdo = Database::fromConfig();
    if (!$pdo) throw new RuntimeException('Database configuration is required for QuBox Dashboard.');
    Auth::requireSection($pdo, Database::SECTION_QUBOX);
    echo json_encode(['ok' => true, 'dashboard' => QuBoxService::dashboard($pdo)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $error->getMessage()]);
}
