<?php
declare(strict_types=1);

require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/AutomationService.php';

header('Content-Type: application/json');

try {
    $pdo = Database::fromConfig();
    if (!$pdo) {
        throw new RuntimeException('Database configuration is required for settings.');
    }
    Database::initialize($pdo);
    $actingUser = Auth::requireAdmin();

    $action = $_GET['action'] ?? $_POST['action'] ?? 'overview';
    $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];

    if ($action === 'permissions') {
        echo json_encode([
            'ok' => true,
            'roles' => array_map(static fn(string $role): array => [
                'key' => $role,
                'label' => Database::roleLabel($role),
            ], Database::roles()),
            'sections' => Database::navigationSections(),
            'permissions' => Database::listRolePermissions($pdo),
        ]);
        exit;
    }

    if ($action === 'save-permissions') {
        $role = (string)($input['role'] ?? '');
        $permissions = (array)($input['permissions'] ?? []);
        Database::setRolePermissions($pdo, $role, $permissions);
        SecurityService::audit($pdo, $actingUser, 'permissions', 'Role permissions updated', 'role', Database::normalizeRole($role), Database::roleLabel($role), 'successful', ['permissions' => $permissions]);
        echo json_encode(['ok' => true, 'permissions' => Database::listRolePermissions($pdo)]);
        exit;
    }

    if ($action === 'schedules') {
        echo json_encode(['ok' => true, 'schedules' => Database::listApiSchedules($pdo)]);
        exit;
    }

    if ($action === 'add-schedule') {
        $jobKey = (string)($input['jobKey'] ?? Database::JOB_TERMINALS);
        $scheduledTime = (string)($input['scheduledTime'] ?? '');
        Database::addApiSchedule($pdo, $scheduledTime, $jobKey);
        SecurityService::audit($pdo, $actingUser, 'automation', 'Automation schedule added', 'automation_job', $jobKey, $jobKey, 'successful', ['scheduledTime' => $scheduledTime]);
        echo json_encode(['ok' => true, 'schedules' => Database::listApiSchedules($pdo)]);
        exit;
    }

    if ($action === 'update-schedule') {
        $id = (int)($input['id'] ?? 0);
        $scheduledTime = (string)($input['scheduledTime'] ?? '');
        Database::updateApiSchedule($pdo, $id, $scheduledTime);
        SecurityService::audit($pdo, $actingUser, 'automation', 'Automation schedule updated', 'api_schedule', (string)$id, "Schedule $id", 'successful', ['scheduledTime' => $scheduledTime]);
        echo json_encode(['ok' => true, 'schedules' => Database::listApiSchedules($pdo)]);
        exit;
    }

    if ($action === 'api-logs') {
        echo json_encode(['ok' => true, 'logs' => Database::listApiLogs($pdo)]);
        exit;
    }

    if ($action === 'retrieve-data') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new RuntimeException('Use POST to request an export.');
        $jobKey = AutomationService::job((string)($input['jobKey'] ?? Database::JOB_TERMINALS));
        $request = AutomationService::request($pdo, $jobKey, $actingUser);
        SecurityService::audit($pdo, $actingUser, 'process_run', 'Manual QU EI retrieval queued', 'automation_job', $jobKey, $jobKey, 'queued', ['logId' => (int)$request['log_id']]);
        echo json_encode(['ok' => true, 'status' => $request['status'], 'message' => 'Retrieval queued. The export worker checks about every five minutes; GitHub scheduling can delay pickup. Refresh API Logs to see progress and the imported record count.', 'logs' => Database::listApiLogs($pdo)]);
        exit;
    }

    throw new RuntimeException('Unknown settings action.');
} catch (Throwable $exception) {
    if (isset($pdo, $actingUser, $action) && $pdo instanceof PDO && !in_array($action, ['overview', 'permissions', 'schedules', 'api-logs'], true)) {
        SecurityService::audit($pdo, $actingUser, 'settings', 'Settings action failed', 'settings_action', (string)$action, (string)$action, 'failed', [], $exception->getMessage());
    }
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $exception->getMessage()]);
}
