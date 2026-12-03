<?php
declare(strict_types=1);

final class FinanceDb
{
    public const ALLOWED_CATEGORIES = [
        'Ăn uống',
        'Di chuyển',
        'Hóa đơn',
        'Mua sắm',
        'Nhà cửa',
        'Giải trí',
        'Sức khỏe',
        'Giáo dục',
        'Đầu tư',
        'Thu nhập',
        'Chuyển khoản',
        'Chưa phân loại',
        'Khác',
    ];

    private PDO $pdo;

    public function __construct(string $dbPath)
    {
        if ($dbPath !== ':memory:') {
            $dir = dirname($dbPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
        }

        $dsn = $dbPath === ':memory:' ? 'sqlite::memory:' : 'sqlite:' . $dbPath;
        $this->pdo = new PDO($dsn, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        if ($dbPath !== ':memory:') {
            $this->pdo->exec('PRAGMA journal_mode = WAL;');
            $this->pdo->exec('PRAGMA busy_timeout = 5000;');
        }
        $this->pdo->exec('PRAGMA foreign_keys = ON;');

        $this->migrate();
    }

    public static function maskAccountLast4(?string $accountNumber): string
    {
        $cleaned = preg_replace('/\s+/', '', (string) $accountNumber);
        if ($cleaned === null || $cleaned === '') {
            return '';
        }
        return strlen($cleaned) <= 4 ? $cleaned : substr($cleaned, -4);
    }

    public static function extractTxDay(?string $transactionDate): string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', (string) $transactionDate, $m) === 1) {
            return $m[1];
        }
        return '';
    }

    private function migrate(): void
    {
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS transactions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                source TEXT NOT NULL CHECK (source IN ('sepay', 'manual')),
                sepay_id TEXT UNIQUE,
                bank_account_id TEXT NOT NULL DEFAULT '',
                bank_brand_name TEXT NOT NULL DEFAULT '',
                account_last4 TEXT NOT NULL DEFAULT '',
                transfer_type TEXT NOT NULL CHECK (transfer_type IN ('in', 'out')),
                amount INTEGER NOT NULL CHECK (amount > 0),
                accumulated INTEGER,
                transaction_date TEXT NOT NULL,
                tx_day TEXT NOT NULL,
                transaction_content TEXT NOT NULL DEFAULT '',
                reference_number TEXT NOT NULL DEFAULT '',
                payment_code TEXT NOT NULL DEFAULT '',
                reason TEXT NOT NULL DEFAULT '',
                category TEXT NOT NULL DEFAULT 'Chưa phân loại',
                note TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            );

            CREATE INDEX IF NOT EXISTS idx_tx_day ON transactions (tx_day);
            CREATE INDEX IF NOT EXISTS idx_tx_date ON transactions (transaction_date DESC);
            CREATE INDEX IF NOT EXISTS idx_tx_bank ON transactions (bank_account_id);
            CREATE INDEX IF NOT EXISTS idx_tx_type ON transactions (transfer_type);

            CREATE TABLE IF NOT EXISTS bank_accounts (
                id TEXT PRIMARY KEY,
                bank_short_name TEXT NOT NULL DEFAULT '',
                bank_full_name TEXT NOT NULL DEFAULT '',
                account_last4 TEXT NOT NULL DEFAULT '',
                label TEXT NOT NULL DEFAULT '',
                account_type TEXT NOT NULL DEFAULT '',
                accumulated INTEGER NOT NULL DEFAULT 0,
                last_transaction TEXT NOT NULL DEFAULT '',
                active INTEGER NOT NULL DEFAULT 1,
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            );

            CREATE TABLE IF NOT EXISTS sync_state (
                key TEXT PRIMARY KEY,
                value TEXT NOT NULL,
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            );

            CREATE TABLE IF NOT EXISTS notification_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                kind TEXT NOT NULL DEFAULT 'custom',
                title TEXT NOT NULL DEFAULT '',
                message TEXT NOT NULL DEFAULT '',
                target_url TEXT NOT NULL DEFAULT '',
                status TEXT NOT NULL DEFAULT 'sent',
                provider_id TEXT NOT NULL DEFAULT '',
                error_text TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            );

            CREATE INDEX IF NOT EXISTS idx_notif_created ON notification_logs (id DESC);
        ");
    }

    /**
     * @return array{value: string, updated_at: string}|null
     */
    public function getSyncState(string $key): ?array
    {
        $stmt = $this->pdo->prepare('SELECT value, updated_at FROM sync_state WHERE key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function setSyncState(string $key, string $value): void
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO sync_state (key, value, updated_at)
            VALUES (?, ?, datetime('now'))
            ON CONFLICT(key) DO UPDATE SET
                value = excluded.value,
                updated_at = datetime('now')
        ");
        $stmt->execute([$key, $value]);
    }

    /**
     * @param array<int, array<string, mixed>> $accounts
     */
    public function upsertBankAccounts(array $accounts): void
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO bank_accounts (
                id, bank_short_name, bank_full_name, account_last4,
                label, account_type, accumulated, last_transaction, active, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, datetime('now'))
            ON CONFLICT(id) DO UPDATE SET
                bank_short_name = excluded.bank_short_name,
                bank_full_name = excluded.bank_full_name,
                account_last4 = excluded.account_last4,
                label = excluded.label,
                account_type = excluded.account_type,
                accumulated = excluded.accumulated,
                last_transaction = excluded.last_transaction,
                active = excluded.active,
                updated_at = datetime('now')
        ");

        $this->pdo->beginTransaction();
        try {
            foreach ($accounts as $acc) {
                $stmt->execute([
                    (string) ($acc['id'] ?? ''),
                    (string) ($acc['bank_short_name'] ?? ''),
                    (string) ($acc['bank_full_name'] ?? ''),
                    (string) ($acc['account_last4'] ?? ''),
                    (string) ($acc['label'] ?? ''),
                    (string) ($acc['account_type'] ?? ''),
                    (int) ($acc['accumulated'] ?? 0),
                    (string) ($acc['last_transaction'] ?? ''),
                    !empty($acc['active']) ? 1 : 0,
                ]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listBankAccounts(string $onlyAccountId = ''): array
    {
        if ($onlyAccountId !== '') {
            $stmt = $this->pdo->prepare('
                SELECT id, bank_short_name, bank_full_name, account_last4, label,
                       account_type, accumulated, last_transaction, active, updated_at
                FROM bank_accounts
                WHERE id = ?
                ORDER BY active DESC, bank_short_name ASC
            ');
            $stmt->execute([$onlyAccountId]);
            return $this->castAccountRows($stmt->fetchAll());
        }

        $stmt = $this->pdo->query('
            SELECT id, bank_short_name, bank_full_name, account_last4, label,
                   account_type, accumulated, last_transaction, active, updated_at
            FROM bank_accounts
            ORDER BY active DESC, bank_short_name ASC
        ');
        return $this->castAccountRows($stmt->fetchAll());
    }

    /**
     * Atomic deduplicated insert via UNIQUE(sepay_id) + INSERT OR IGNORE.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{inserted: int, skipped: int}
     */
    public function insertSepayTransactions(array $rows): array
    {
        $stmt = $this->pdo->prepare('
            INSERT OR IGNORE INTO transactions (
                source, sepay_id, bank_account_id, bank_brand_name, account_last4,
                transfer_type, amount, accumulated, transaction_date, tx_day,
                transaction_content, reference_number, payment_code, reason, category, note
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');

        $inserted = 0;
        $skipped = 0;

        $this->pdo->beginTransaction();
        try {
            foreach ($rows as $row) {
                $transferType = (string) ($row['transfer_type'] ?? 'out');
                $defaultCategory = $transferType === 'in' ? 'Thu nhập' : 'Chưa phân loại';
                $stmt->execute([
                    'sepay',
                    (string) ($row['sepay_id'] ?? ''),
                    (string) ($row['bank_account_id'] ?? ''),
                    (string) ($row['bank_brand_name'] ?? ''),
                    (string) ($row['account_last4'] ?? ''),
                    $transferType,
                    (int) ($row['amount'] ?? 0),
                    isset($row['accumulated']) ? (int) $row['accumulated'] : null,
                    (string) ($row['transaction_date'] ?? ''),
                    (string) ($row['tx_day'] ?? ''),
                    (string) ($row['transaction_content'] ?? ''),
                    (string) ($row['reference_number'] ?? ''),
                    (string) ($row['payment_code'] ?? ''),
                    (string) ($row['reason'] ?? ''),
                    (string) ($row['category'] ?? $defaultCategory),
                    (string) ($row['note'] ?? ''),
                ]);
                if ($stmt->rowCount() > 0) {
                    $inserted += 1;
                } else {
                    $skipped += 1;
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return ['inserted' => $inserted, 'skipped' => $skipped];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function createManualTransaction(array $data): ?array
    {
        $txDay = self::extractTxDay((string) ($data['transaction_date'] ?? ''));
        $stmt = $this->pdo->prepare("
            INSERT INTO transactions (
                source, sepay_id, bank_account_id, bank_brand_name, account_last4,
                transfer_type, amount, accumulated, transaction_date, tx_day,
                transaction_content, reference_number, payment_code, reason, category, note
            ) VALUES ('manual', NULL, ?, ?, ?, ?, ?, NULL, ?, ?, ?, '', '', ?, ?, ?)
        ");

        $transferType = (string) $data['transfer_type'];
        $stmt->execute([
            (string) ($data['bank_account_id'] ?? ''),
            (string) ($data['bank_brand_name'] ?? 'Tiền mặt'),
            (string) ($data['account_last4'] ?? ''),
            $transferType,
            (int) $data['amount'],
            (string) $data['transaction_date'],
            $txDay,
            (string) ($data['transaction_content'] ?? ''),
            (string) $data['reason'],
            (string) ($data['category'] ?? ($transferType === 'in' ? 'Thu nhập' : 'Khác')),
            (string) ($data['note'] ?? ''),
        ]);

        return $this->getTransactionById((int) $this->pdo->lastInsertId());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getTransactionById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('
            SELECT id, source, sepay_id, bank_account_id, bank_brand_name, account_last4,
                   transfer_type, amount, accumulated, transaction_date, tx_day,
                   transaction_content, reference_number, payment_code, reason, category, note,
                   created_at, updated_at
            FROM transactions
            WHERE id = ?
        ');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->castTxRow($row);
    }

    /**
     * @param array<string, mixed> $updates
     * @return array<string, mixed>|null
     */
    public function updateTransaction(int $id, array $updates): ?array
    {
        $existing = $this->getTransactionById($id);
        if ($existing === null) {
            return null;
        }

        if ($existing['source'] === 'sepay') {
            $stmt = $this->pdo->prepare("
                UPDATE transactions
                SET reason = ?, category = ?, note = ?, updated_at = datetime('now')
                WHERE id = ?
            ");
            $stmt->execute([
                array_key_exists('reason', $updates) ? (string) $updates['reason'] : (string) $existing['reason'],
                array_key_exists('category', $updates) ? (string) $updates['category'] : (string) $existing['category'],
                array_key_exists('note', $updates) ? (string) $updates['note'] : (string) $existing['note'],
                $id,
            ]);
        } else {
            $nextDate = isset($updates['transaction_date'])
                ? (string) $updates['transaction_date']
                : (string) $existing['transaction_date'];
            $nextDay = self::extractTxDay($nextDate) ?: (string) $existing['tx_day'];

            $stmt = $this->pdo->prepare("
                UPDATE transactions
                SET transfer_type = ?, amount = ?, transaction_date = ?, tx_day = ?,
                    transaction_content = ?, bank_brand_name = ?, reason = ?,
                    category = ?, note = ?, updated_at = datetime('now')
                WHERE id = ?
            ");
            $stmt->execute([
                isset($updates['transfer_type']) ? (string) $updates['transfer_type'] : (string) $existing['transfer_type'],
                isset($updates['amount']) ? (int) $updates['amount'] : (int) $existing['amount'],
                $nextDate,
                $nextDay,
                array_key_exists('transaction_content', $updates) ? (string) $updates['transaction_content'] : (string) $existing['transaction_content'],
                array_key_exists('bank_brand_name', $updates) ? (string) $updates['bank_brand_name'] : (string) $existing['bank_brand_name'],
                array_key_exists('reason', $updates) ? (string) $updates['reason'] : (string) $existing['reason'],
                array_key_exists('category', $updates) ? (string) $updates['category'] : (string) $existing['category'],
                array_key_exists('note', $updates) ? (string) $updates['note'] : (string) $existing['note'],
                $id,
            ]);
        }

        return $this->getTransactionById($id);
    }

    /**
     * @return array{deleted: bool, reason: string}
     */
    public function deleteTransaction(int $id): array
    {
        $existing = $this->getTransactionById($id);
        if ($existing === null) {
            return ['deleted' => false, 'reason' => 'not_found'];
        }
        if ($existing['source'] === 'sepay') {
            return ['deleted' => false, 'reason' => 'sepay_protected'];
        }
        $stmt = $this->pdo->prepare("DELETE FROM transactions WHERE id = ? AND source = 'manual'");
        $stmt->execute([$id]);
        $ok = $stmt->rowCount() > 0;
        return ['deleted' => $ok, 'reason' => $ok ? 'ok' : 'not_found'];
    }

    /**
     * @return array<string, mixed>
     */
    public function getMonthSummary(string $yearMonth, string $bankAccountId = '', bool $includeManual = false): array
    {
        $monthLike = $yearMonth . '-%';
        $params = [$monthLike];
        $bankClause = '';
        if ($bankAccountId !== '') {
            $bankClause = $includeManual
                ? " AND (bank_account_id = ? OR source = 'manual')"
                : ' AND bank_account_id = ?';
            $params[] = $bankAccountId;
        }

        $daysStmt = $this->pdo->prepare("
            SELECT
                tx_day AS day,
                COALESCE(SUM(CASE WHEN transfer_type = 'in' THEN amount ELSE 0 END), 0) AS total_in,
                COALESCE(SUM(CASE WHEN transfer_type = 'out' THEN amount ELSE 0 END), 0) AS total_out,
                SUM(CASE WHEN transfer_type = 'in' THEN 1 ELSE 0 END) AS count_in,
                SUM(CASE WHEN transfer_type = 'out' THEN 1 ELSE 0 END) AS count_out,
                SUM(CASE WHEN TRIM(reason) = '' THEN 1 ELSE 0 END) AS unannotated_count
            FROM transactions
            WHERE tx_day LIKE ?{$bankClause}
            GROUP BY tx_day
            ORDER BY tx_day ASC
        ");
        $daysStmt->execute($params);
        $days = [];
        foreach ($daysStmt->fetchAll() as $d) {
            $in = (int) $d['total_in'];
            $out = (int) $d['total_out'];
            $days[] = [
                'day' => (string) $d['day'],
                'total_in' => $in,
                'total_out' => $out,
                'net' => $in - $out,
                'count_in' => (int) $d['count_in'],
                'count_out' => (int) $d['count_out'],
                'unannotated_count' => (int) $d['unannotated_count'],
            ];
        }

        $totalsStmt = $this->pdo->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN transfer_type = 'in' THEN amount ELSE 0 END), 0) AS total_in,
                COALESCE(SUM(CASE WHEN transfer_type = 'out' THEN amount ELSE 0 END), 0) AS total_out,
                SUM(CASE WHEN transfer_type = 'in' THEN 1 ELSE 0 END) AS count_in,
                SUM(CASE WHEN transfer_type = 'out' THEN 1 ELSE 0 END) AS count_out,
                SUM(CASE WHEN TRIM(reason) = '' THEN 1 ELSE 0 END) AS unannotated_count,
                COUNT(*) AS total_count
            FROM transactions
            WHERE tx_day LIKE ?{$bankClause}
        ");
        $totalsStmt->execute($params);
        $tot = $totalsStmt->fetch() ?: [];

        $totalIn = (int) ($tot['total_in'] ?? 0);
        $totalOut = (int) ($tot['total_out'] ?? 0);

        $catStmt = $this->pdo->prepare("
            SELECT
                category,
                COALESCE(SUM(amount), 0) AS total_out,
                COUNT(*) AS count
            FROM transactions
            WHERE tx_day LIKE ? AND transfer_type = 'out'{$bankClause}
            GROUP BY category
            ORDER BY total_out DESC
        ");
        $catStmt->execute($params);
        $categories = [];
        foreach ($catStmt->fetchAll() as $c) {
            $categories[] = [
                'category' => (string) $c['category'],
                'total_out' => (int) $c['total_out'],
                'count' => (int) $c['count'],
            ];
        }

        return [
            'month' => $yearMonth,
            'totals' => [
                'total_in' => $totalIn,
                'total_out' => $totalOut,
                'net' => $totalIn - $totalOut,
                'count_in' => (int) ($tot['count_in'] ?? 0),
                'count_out' => (int) ($tot['count_out'] ?? 0),
                'unannotated_count' => (int) ($tot['unannotated_count'] ?? 0),
                'total_count' => (int) ($tot['total_count'] ?? 0),
            ],
            'days' => $days,
            'categories' => $categories,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function listTransactions(array $filters = []): array
    {
        $conditions = [];
        $params = [];

        $day = trim((string) ($filters['day'] ?? ''));
        $month = trim((string) ($filters['month'] ?? ''));
        $bankAccountId = trim((string) ($filters['bankAccountId'] ?? ''));
        $includeManual = !empty($filters['includeManual']);
        $transferType = trim((string) ($filters['transferType'] ?? ''));
        $onlyUnannotated = !empty($filters['onlyUnannotated']);
        $q = trim((string) ($filters['q'] ?? ''));
        $limit = min(max((int) ($filters['limit'] ?? 200), 1), 500);

        if ($day !== '') {
            $conditions[] = 'tx_day = ?';
            $params[] = $day;
        } elseif ($month !== '') {
            $conditions[] = 'tx_day LIKE ?';
            $params[] = $month . '-%';
        }

        if ($bankAccountId !== '') {
            $conditions[] = $includeManual
                ? "(bank_account_id = ? OR source = 'manual')"
                : 'bank_account_id = ?';
            $params[] = $bankAccountId;
        }

        if ($transferType === 'in' || $transferType === 'out') {
            $conditions[] = 'transfer_type = ?';
            $params[] = $transferType;
        }

        if ($onlyUnannotated) {
            $conditions[] = "TRIM(reason) = ''";
        }

        if ($q !== '') {
            $pattern = '%' . $q . '%';
            $conditions[] = '(reason LIKE ? OR transaction_content LIKE ? OR category LIKE ? OR note LIKE ? OR reference_number LIKE ?)';
            array_push($params, $pattern, $pattern, $pattern, $pattern, $pattern);
        }

        $whereClause = count($conditions) > 0 ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $params[] = $limit;

        $stmt = $this->pdo->prepare("
            SELECT id, source, sepay_id, bank_account_id, bank_brand_name, account_last4,
                   transfer_type, amount, accumulated, transaction_date, tx_day,
                   transaction_content, reference_number, payment_code, reason, category, note,
                   created_at, updated_at
            FROM transactions
            {$whereClause}
            ORDER BY transaction_date DESC, id DESC
            LIMIT ?
        ");
        $stmt->execute($params);

        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[] = $this->castTxRow($row);
        }
        return $rows;
    }

    public function countUnannotatedTransactions(string $bankAccountId = '', bool $includeManual = false): int
    {
        $sql = "SELECT COUNT(*) AS cnt FROM transactions WHERE TRIM(reason) = ''";
        $params = [];
        if ($bankAccountId !== '') {
            $sql .= $includeManual
                ? " AND (bank_account_id = ? OR source = 'manual')"
                : ' AND bank_account_id = ?';
            $params[] = $bankAccountId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return (int) ($row['cnt'] ?? 0);
    }

    /**
     * @param array<string, mixed> $entry
     */
    public function logNotification(array $entry): int
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO notification_logs (kind, title, message, target_url, status, provider_id, error_text, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            (string) ($entry['kind'] ?? 'custom'),
            (string) ($entry['title'] ?? ''),
            (string) ($entry['message'] ?? ''),
            (string) ($entry['target_url'] ?? ''),
            (string) ($entry['status'] ?? 'sent'),
            (string) ($entry['provider_id'] ?? ''),
            (string) ($entry['error_text'] ?? ''),
            (string) ($entry['created_at'] ?? date('Y-m-d H:i:s')),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listNotificationLogs(int $limit = 30): array
    {
        $safeLimit = min(max($limit, 1), 100);
        $stmt = $this->pdo->prepare('
            SELECT id, kind, title, message, target_url, status, provider_id, error_text, created_at
            FROM notification_logs
            ORDER BY id DESC
            LIMIT ?
        ');
        $stmt->execute([$safeLimit]);
        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $row['id'] = (int) $row['id'];
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function castTxRow(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['amount'] = (int) $row['amount'];
        $row['accumulated'] = $row['accumulated'] === null ? null : (int) $row['accumulated'];
        return $row;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function castAccountRows(array $rows): array
    {
        foreach ($rows as &$row) {
            $row['accumulated'] = (int) $row['accumulated'];
            $row['active'] = (int) $row['active'];
        }
        unset($row);
        return $rows;
    }
}
