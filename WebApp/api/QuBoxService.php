<?php
declare(strict_types=1);
require_once __DIR__ . '/DeviceHealthService.php';

final class QuBoxService
{
    public const LIVE_HOURS = 48;
    public const BRANDS = ["Auntie Anne's", 'Cinnabon', 'Carvel', 'Jamba', "McAlister's Deli", "Moe's", "Schlotzsky's"];

    public static function dashboard(PDO $pdo): array
    {
        $model = DeviceHealthService::snapshotModel($pdo);
        $storeImport = $pdo->query('SELECT id, uploaded_at FROM store_imports ORDER BY uploaded_at DESC, id DESC LIMIT 1')->fetch();
        $storeRows = [];
        if ($storeImport) {
            $q = $pdo->prepare('SELECT raw_json FROM store_rows WHERE import_id = ?');
            $q->execute([$storeImport['id']]);
            foreach ($q->fetchAll() as $row) {
                $raw = json_decode((string)$row['raw_json'], true);
                if (is_array($raw)) $storeRows[] = $raw;
            }
        }
        $result = self::fromModel($model, $storeRows);
        $result['storeImportedAt'] = $storeImport ? (new DateTimeImmutable($storeImport['uploaded_at'], new DateTimeZone('America/New_York')))->format(DATE_ATOM) : null;
        return $result;
    }

    public static function fromModel(array $model, array $storeRows = [], ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $metadata = [];
        foreach ($storeRows as $raw) {
            // QU's exported Id is the internal link target. Store Number is a separate identifier.
            $id = self::field($raw, ['Id']);
            if (preg_match('/^[1-9][0-9]*$/', $id)) $metadata[$id] = $raw;
        }
        $rows = [];
        foreach ($model['stores'] ?? [] as $store) {
            $id = (string)$store['storeId'];
            $raw = $metadata[$id] ?? [];
            $verifiedId = $raw ? self::field($raw, ['Id']) : '';
            $name = self::field($raw, ['Reporting Name', 'Marketing Name']) ?: (string)$store['storeName'];
            $brands = self::brands(self::field($raw, ['Brands', 'Brand']), $store['brands'] ?? []);
            foreach ($store['devices'] as $deviceKey => $device) {
                if ($device['product'] !== 'qubox') continue;
                $seen = $device['lastSeenTimestamp'] ?? null;
                $missing = substr((string)$device['statuses'], -1) === 'O';
                $age = $seen === null ? null : ($now->getTimestamp() - (int)$seen) / 3600;
                $live = !$missing && $age !== null && $age >= -0.0834 && $age <= self::LIVE_HOURS;
                $rows[] = [
                    'key' => $id . '|' . $deviceKey,
                    'brands' => $brands,
                    'storeNumber' => self::field($raw, ['Store Number']),
                    'storeName' => $name,
                    'quStoreId' => $verifiedId,
                    'deviceName' => (string)$device['label'],
                    'version' => (string)($device['currentVersion'] ?: 'Unknown'),
                    'status' => $live ? 'Live' : 'Not Operational',
                    'storeStatus' => self::field($raw, ['Status']) ?: ($store['operationalStatus'] ?: 'Unknown'),
                    'lastCommunicationAt' => $seen === null ? null : (new DateTimeImmutable('@' . (int)$seen))->format(DATE_ATOM),
                    'inferred' => (bool)$device['isInferred'],
                    'reason' => $missing ? 'Expected QuBox is absent from the latest snapshot.' : ($age === null ? 'Last communication is unavailable.' : ($live ? 'Last communication is within 48 hours.' : 'Last communication is older than 48 hours or invalid.')),
                    'terminalsUrl' => $verifiedId === '' ? null : 'https://admin.qubeyond.com/configuration/stores/' . rawurlencode($verifiedId) . '/terminals',
                ];
            }
        }
        $summary = self::counts($rows);
        $brandNames = self::BRANDS;
        foreach ($rows as $row) foreach ($row['brands'] as $brand) if (!in_array($brand, $brandNames, true)) $brandNames[] = $brand;
        $brands = [];
        foreach ($brandNames as $brand) $brands[] = ['brand' => $brand] + self::counts(array_values(array_filter($rows, static fn(array $r): bool => in_array($brand, $r['brands'], true))));
        $snapshots = $model['snapshots'] ?? [];
        $latest = $snapshots ? $snapshots[count($snapshots) - 1] : null;
        $importedAt = $latest['uploadedAt'] ?? null;
        $age = $importedAt ? max(0, ($now->getTimestamp() - (new DateTimeImmutable($importedAt))->getTimestamp()) / 3600) : null;
        return [
            'rows' => $rows, 'summary' => $summary, 'brands' => $brands,
            'importedAt' => $importedAt, 'generatedAt' => $now->format(DATE_ATOM),
            'dataAgeHours' => $age, 'stale' => $age === null || $age > self::LIVE_HOURS,
            'inferredCount' => count(array_filter($rows, static fn(array $r): bool => $r['inferred'])),
            'unmappedCount' => count(array_filter($rows, static fn(array $r): bool => $r['quStoreId'] === '')),
            'liveHours' => self::LIVE_HOURS,
        ];
    }

    private static function field(array $row, array $names): string
    {
        foreach ($names as $name) foreach ($row as $key => $value) if (strcasecmp(trim((string)$key), $name) === 0 && trim((string)$value) !== '') return trim((string)$value);
        return '';
    }

    private static function brands(string $text, array $fallback): array
    {
        $values = $text !== '' ? (preg_split('/\s*(?:\+|,|;|\/|\||&|\band\b)\s*/i', $text) ?: []) : $fallback;
        $result = [];
        foreach ($values as $value) {
            $clean = strtolower(str_replace(["’", "'"], '', trim($value)));
            $matched = match (true) {
                str_contains($clean, 'auntie') => "Auntie Anne's",
                str_contains($clean, 'cinnabon') => 'Cinnabon',
                str_contains($clean, 'carvel') => 'Carvel',
                str_contains($clean, 'jamba') => 'Jamba',
                str_contains($clean, 'mcalister') => "McAlister's Deli",
                str_contains($clean, 'moe') => "Moe's",
                str_contains($clean, 'schlotzsky') => "Schlotzsky's",
                default => trim($value),
            };
            if ($matched !== '' && !in_array($matched, $result, true)) $result[] = $matched;
        }
        return $result ?: ['Unassigned'];
    }

    private static function counts(array $rows): array
    {
        $total = count($rows);
        $live = count(array_filter($rows, static fn(array $r): bool => $r['status'] === 'Live'));
        return ['total' => $total, 'live' => $live, 'notOperational' => $total - $live, 'uptimePercent' => $total ? round($live * 100 / $total, 2) : null];
    }
}
