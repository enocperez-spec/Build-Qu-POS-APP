<?php
declare(strict_types=1);
require_once __DIR__ . '/../WebApp/api/AutomationService.php';
function expectAutomation(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }
$s = ['is_active' => 1, 'scheduled_time' => '08:00', 'timezone' => 'America/New_York', 'last_run_at' => null, 'created_at' => '2026-01-01 00:00:00'];
expectAutomation(!AutomationService::due($s, new DateTimeImmutable('2026-12-14T12:59:00Z')), 'Winter schedule must wait until 8 AM EST.');
expectAutomation(AutomationService::due($s, new DateTimeImmutable('2026-12-14T13:00:00Z')), 'Winter schedule must run at 8 AM EST.');
expectAutomation(AutomationService::due($s, new DateTimeImmutable('2026-07-14T12:00:00Z')), 'Summer schedule must run at 8 AM EDT.');
$s['last_run_at'] = '2026-12-14 13:00:00';
expectAutomation(!AutomationService::due($s, new DateTimeImmutable('2026-12-14T17:00:00Z')), 'A completed slot must not run twice.');
$s['is_active'] = 0;
expectAutomation(!AutomationService::due($s, new DateTimeImmutable('2026-12-15T17:00:00Z')), 'Inactive schedules must not run.');
try { AutomationService::job('unexpected'); throw new LogicException('Invalid job accepted.'); } catch (RuntimeException $e) {}
echo "Eastern schedule and job validation tests passed.\n";

if (!getenv('QU_TEST_DB_HOST')) { echo "Database integration skipped (no test connection).\n"; exit; }
$pdo = new PDO('mysql:host=' . getenv('QU_TEST_DB_HOST') . ';port=' . (getenv('QU_TEST_DB_PORT') ?: '3306') . ';dbname=' . getenv('QU_TEST_DB_NAME') . ';charset=utf8mb4', getenv('QU_TEST_DB_USER'), getenv('QU_TEST_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
Database::initialize($pdo);
AutomationService::initialize($pdo);
// Temporary tables shadow the live tables for this connection; no customer rows are modified.
foreach (['api_logs', 'api_schedules', 'api_locks', 'automation_requests'] as $table) {
    $definition = $pdo->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];
    $pdo->exec(str_replace("CREATE TABLE", "CREATE TEMPORARY TABLE", $definition));
}
$pdo->exec("INSERT INTO api_schedules (job_key,job_name,scheduled_time,timezone,is_active,created_at,updated_at) VALUES ('qu_ei_terminals_csv','Terminals','00:01','America/New_York',1,'2026-01-01','2026-01-01'),('qu_ei_stores_csv','Stores','23:59','America/New_York',1,'2026-01-01','2026-01-01')");
$user = ['id' => null, 'displayName' => 'Automation test'];
$r = AutomationService::request($pdo, Database::JOB_TERMINALS, $user);
$repeat = AutomationService::request($pdo, Database::JOB_TERMINALS, $user);
expectAutomation($r['log_id'] === $repeat['log_id'], 'Repeated clicks must share one queued request.');
$c = AutomationService::claim($pdo, Database::JOB_TERMINALS);
expectAutomation($c && $c['triggerType'] === 'Manual', 'A queued manual request must be claimed.');
expectAutomation(AutomationService::claim($pdo, Database::JOB_TERMINALS) === null, 'An active claim must not be issued twice.');
AutomationService::finish($pdo, $c + ['success' => true]);
expectAutomation($pdo->query("SELECT status FROM api_logs WHERE id = " . $c['logId'])->fetchColumn() === 'Failed', 'A success callback without an imported CSV must fail.');
expectAutomation((int)$pdo->query("SELECT COUNT(*) FROM api_schedules WHERE last_run_at IS NOT NULL")->fetchColumn() === 0, 'Manual requests must not mark schedule slots complete.');
$r = AutomationService::request($pdo, Database::JOB_TERMINALS, $user);
$c = AutomationService::claim($pdo, Database::JOB_TERMINALS);
$import = Database::startApiLog($pdo, 'Manual', null, 1, Database::JOB_TERMINALS);
Database::finishApiLog($pdo, $import, 'Successful', ['recordsReceived' => 123, 'recordsAdded' => 123], Database::JOB_TERMINALS);
AutomationService::finish($pdo, $c + ['success' => true]);
expectAutomation((int)$pdo->query("SELECT records_received FROM api_logs WHERE id = " . $c['logId'])->fetchColumn() === 123, 'Successful completion must use verified import counts.');
$c = AutomationService::claim($pdo, Database::JOB_TERMINALS);
expectAutomation($c && $c['triggerType'] === 'Scheduled', 'A due saved schedule must be claimed.');
$bad = $c; $bad['claimToken'] = 'wrong';
try { AutomationService::finish($pdo, $bad + ['success' => false]); throw new LogicException('Bad claim accepted.'); } catch (RuntimeException $e) {}
AutomationService::finish($pdo, $c + ['success' => false, 'error' => 'Expected test failure']);
expectAutomation(AutomationService::claim($pdo, Database::JOB_TERMINALS) === null, 'A failed scheduled attempt must not be retried on every poll.');
expectAutomation((int)$pdo->query("SELECT COUNT(*) FROM api_schedules WHERE job_key = 'qu_ei_stores_csv' AND last_run_at IS NOT NULL")->fetchColumn() === 0, 'Finishing terminals must not update store schedules.');
echo "Isolated database queue, duplicate claim, import confirmation, and schedule tests passed.\n";
