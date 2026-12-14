<?php
declare(strict_types=1);
require_once __DIR__ . '/Database.php';

final class AutomationService
{
    public static function initialize(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS automation_requests (
            job_key VARCHAR(80) PRIMARY KEY, log_id BIGINT UNSIGNED NOT NULL,
            schedule_id INT UNSIGNED NULL, status VARCHAR(20) NOT NULL,
            claim_token CHAR(64) NULL, created_at DATETIME NOT NULL, claimed_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public static function job(string $job): string
    {
        if (!in_array($job, [Database::JOB_TERMINALS, Database::JOB_STORES], true)) {
            throw new RuntimeException('Invalid automation job.');
        }
        return $job;
    }

    public static function due(array $schedule, DateTimeImmutable $now): bool
    {
        if (!(bool)$schedule['is_active']) return false;
        $zone = new DateTimeZone($schedule['timezone'] ?: 'America/New_York');
        $local = $now->setTimezone($zone);
        $due = $local->setTime(...array_map('intval', explode(':', $schedule['scheduled_time'])));
        $last = empty($schedule['last_run_at']) ? null : new DateTimeImmutable($schedule['last_run_at'], new DateTimeZone(date_default_timezone_get()));
        $created = empty($schedule['created_at']) ? null : new DateTimeImmutable($schedule['created_at'], new DateTimeZone(date_default_timezone_get()));
        return $local >= $due && (!$last || $last < $due) && (!$created || $created <= $due);
    }

    private static function pending(PDO $pdo, string $job): ?array
    {
        $q = $pdo->prepare("SELECT * FROM automation_requests WHERE job_key = ?");
        $q->execute([$job]);
        $row = $q->fetch();
        if (!$row) return null;
        if ($row['status'] === 'Running' && strtotime($row['claimed_at']) < time() - 1800) {
            Database::finishApiLog($pdo, (int)$row['log_id'], 'Failed', ['errorMessage' => 'Export worker timed out before confirming an import.'], $job, $row['schedule_id'] ? (int)$row['schedule_id'] : null);
            $pdo->prepare("DELETE FROM automation_requests WHERE job_key = ?")->execute([$job]);
            return null;
        }
        return $row;
    }

    private static function enqueue(PDO $pdo, string $job, ?array $user, ?int $schedule): array
    {
        $log = Database::startApiLog($pdo, $schedule ? 'Scheduled' : 'Manual', $user, 0, $job);
        $pdo->prepare("UPDATE api_logs SET status = 'Queued' WHERE id = ?")->execute([$log]);
        $pdo->prepare("INSERT INTO automation_requests (job_key, log_id, schedule_id, status, created_at) VALUES (?, ?, ?, 'Queued', ?)")
            ->execute([$job, $log, $schedule, date('Y-m-d H:i:s')]);
        return ['job_key' => $job, 'log_id' => $log, 'schedule_id' => $schedule, 'status' => 'Queued'];
    }

    public static function request(PDO $pdo, string $job, array $user): array
    {
        self::job($job);
        self::initialize($pdo);
        if (!Database::acquireApiLock($pdo, 'queue:' . $job, 'manual')) throw new RuntimeException('Another request is being processed. Try again.');
        try {
            return self::pending($pdo, $job) ?? self::enqueue($pdo, $job, $user, null);
        } finally {
            Database::releaseApiLock($pdo, 'queue:' . $job);
        }
    }

    public static function claim(PDO $pdo, string $job): ?array
    {
        self::job($job);
        self::initialize($pdo);
        if (!Database::acquireApiLock($pdo, 'queue:' . $job, 'worker')) return null;
        try {
            $row = self::pending($pdo, $job);
            if (!$row) {
                $q = $pdo->prepare("SELECT * FROM api_schedules WHERE job_key = ? AND is_active = 1 ORDER BY scheduled_time ASC");
                $q->execute([$job]);
                foreach ($q->fetchAll() as $schedule) {
                    if (self::due($schedule, new DateTimeImmutable())) {
                        $row = self::enqueue($pdo, $job, null, (int)$schedule['id']);
                        break;
                    }
                }
            }
            if (!$row || $row['status'] !== 'Queued') return null;
            $token = bin2hex(random_bytes(32));
            $pdo->prepare("UPDATE automation_requests SET status = 'Running', claim_token = ?, claimed_at = ? WHERE job_key = ?")
                ->execute([$token, date('Y-m-d H:i:s'), $job]);
            $pdo->prepare("UPDATE api_logs SET status = 'In Progress', attempts = 1 WHERE id = ?")->execute([$row['log_id']]);
            return ['jobKey' => $job, 'logId' => (int)$row['log_id'], 'claimToken' => $token, 'triggerType' => $row['schedule_id'] ? 'Scheduled' : 'Manual'];
        } finally {
            Database::releaseApiLock($pdo, 'queue:' . $job);
        }
    }

    public static function finish(PDO $pdo, array $input): void
    {
        $job = self::job((string)($input['jobKey'] ?? ''));
        self::initialize($pdo);
        if (!Database::acquireApiLock($pdo, 'queue:' . $job, 'completion')) throw new RuntimeException('Completion is busy. Retry.');
        try {
            $q = $pdo->prepare("SELECT * FROM automation_requests WHERE job_key = ?");
            $q->execute([$job]);
            $row = $q->fetch();
            if (!$row || $row['status'] !== 'Running' || (int)$row['log_id'] !== (int)($input['logId'] ?? 0) ||
                !hash_equals((string)$row['claim_token'], (string)($input['claimToken'] ?? ''))) {
                throw new RuntimeException('Invalid or expired export claim.');
            }
            // Import endpoints create an independently verified log. Never trust a worker's claimed row count.
            $q = $pdo->prepare("SELECT * FROM api_logs WHERE job_key = ? AND id > ? AND status = 'Successful' AND records_received > 0 AND started_at >= ? ORDER BY id DESC LIMIT 1");
            $q->execute([$job, $row['log_id'], $row['claimed_at']]);
            $import = $q->fetch();
            $success = ($input['success'] ?? false) === true && $import;
            $stats = ['attempts' => 1, 'durationMs' => max(0, (time() - strtotime($row['claimed_at'])) * 1000)];
            if ($success) {
                foreach (['recordsReceived' => 'records_received', 'recordsAdded' => 'records_added', 'recordsUpdated' => 'records_updated', 'recordsSkipped' => 'records_skipped'] as $key => $column) $stats[$key] = (int)$import[$column];
            } else {
                $stats['errorMessage'] = substr((string)($input['error'] ?? 'The export did not confirm a nonempty CSV import.'), 0, 2000);
            }
            Database::finishApiLog($pdo, (int)$row['log_id'], $success ? 'Successful' : 'Failed', $stats, $job, $row['schedule_id'] ? (int)$row['schedule_id'] : null);
            $pdo->prepare("DELETE FROM automation_requests WHERE job_key = ?")->execute([$job]);
        } finally {
            Database::releaseApiLock($pdo, 'queue:' . $job);
        }
    }
}
