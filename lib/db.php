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

            CREATE TABLE IF NOT EXISTS debts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                direction TEXT NOT NULL CHECK (direction IN ('receivable', 'payable')),
                person_name TEXT NOT NULL,
                amount INTEGER NOT NULL CHECK (amount > 0),
                reason TEXT NOT NULL DEFAULT '',
                note TEXT NOT NULL DEFAULT '',
                debt_date TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'settled')),
                settled_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            );

            CREATE INDEX IF NOT EXISTS idx_debts_status ON debts (status);
            CREATE INDEX IF NOT EXISTS idx_debts_direction ON debts (direction);
            CREATE INDEX IF NOT EXISTS idx_debts_date ON debts (debt_date DESC);

            CREATE TABLE IF NOT EXISTS debt_payments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                debt_id INTEGER NOT NULL,
                amount INTEGER NOT NULL CHECK (amount > 0),
                paid_at TEXT NOT NULL,
                note TEXT NOT NULL DEFAULT '',
                transaction_id INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (debt_id) REFERENCES debts(id) ON DELETE CASCADE
            );

            CREATE INDEX IF NOT EXISTS idx_debt_payments_debt_id ON debt_payments (debt_id, paid_at DESC);

            CREATE TABLE IF NOT EXISTS category_rules (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                keyword TEXT NOT NULL,
                transfer_type TEXT NOT NULL DEFAULT 'all' CHECK (transfer_type IN ('all', 'in', 'out')),
                category TEXT NOT NULL DEFAULT 'Khác',
                default_reason TEXT NOT NULL DEFAULT '',
                exclude_from_stats INTEGER NOT NULL DEFAULT 0,
                priority INTEGER NOT NULL DEFAULT 100,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            );

            CREATE INDEX IF NOT EXISTS idx_rules_active_prio ON category_rules (active, priority ASC, id ASC);
        ");

        // Backward-compatible additive migrations for existing production SQLite databases
        $this->ensureColumn('transactions', 'exclude_from_stats', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('debts', 'due_date', 'TEXT');
        $this->ensureColumn('debt_payments', 'transaction_id', 'INTEGER');

        $this->pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_debts_due_date ON debts (due_date);
            CREATE INDEX IF NOT EXISTS idx_debt_payments_tx_id ON debt_payments (transaction_id);
        ");
    }

    private function ensureColumn(string $table, string $column, string $definition): void
    {
        $stmt = $this->pdo->query("PRAGMA table_info({$table})");
        $cols = $stmt ? $stmt->fetchAll() : [];
        foreach ($cols as $col) {
            if (($col['name'] ?? '') === $column) {
                return;
            }
        }
        $this->pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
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
     * Automatically applies active category_rules to newly inserted rows when reason is empty.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array{inserted: int, skipped: int, auto_categorized: int, inserted_rows: array<int, array<string, mixed>>}
     */
    public function insertSepayTransactions(array $rows): array
    {
        $activeRules = $this->listCategoryRules(true);

        $stmt = $this->pdo->prepare('
            INSERT OR IGNORE INTO transactions (
                source, sepay_id, bank_account_id, bank_brand_name, account_last4,
                transfer_type, amount, accumulated, transaction_date, tx_day,
                transaction_content, reference_number, payment_code, reason, category, note,
                exclude_from_stats
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');

        $inserted = 0;
        $skipped = 0;
        $autoCategorized = 0;
        $insertedRows = [];

        $this->pdo->beginTransaction();
        try {
            foreach ($rows as $row) {
                $transferType = (string) ($row['transfer_type'] ?? 'out');
                $defaultCategory = $transferType === 'in' ? 'Thu nhập' : 'Chưa phân loại';
                $content = (string) ($row['transaction_content'] ?? '');
                $reason = (string) ($row['reason'] ?? '');
                $category = (string) ($row['category'] ?? $defaultCategory);
                $excludeFromStats = !empty($row['exclude_from_stats']) ? 1 : 0;
                $ruleMatched = false;

                if (trim($reason) === '' && count($activeRules) > 0) {
                    $matched = self::matchCategoryRule($activeRules, $content, $transferType);
                    if ($matched !== null) {
                        $ruleMatched = true;
                        $category = (string) $matched['category'];
                        if (trim((string) $matched['default_reason']) !== '') {
                            $reason = (string) $matched['default_reason'];
                        }
                        if (!empty($matched['exclude_from_stats'])) {
                            $excludeFromStats = 1;
                        }
                    }
                }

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
                    $content,
                    (string) ($row['reference_number'] ?? ''),
                    (string) ($row['payment_code'] ?? ''),
                    $reason,
                    $category,
                    (string) ($row['note'] ?? ''),
                    $excludeFromStats,
                ]);
                if ($stmt->rowCount() > 0) {
                    $inserted += 1;
                    if ($ruleMatched) {
                        $autoCategorized += 1;
                    }
                    $row['reason'] = $reason;
                    $row['category'] = $category;
                    $row['exclude_from_stats'] = $excludeFromStats;
                    $insertedRows[] = $row;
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

        return [
            'inserted' => $inserted,
            'skipped' => $skipped,
            'auto_categorized' => $autoCategorized,
            'inserted_rows' => $insertedRows,
        ];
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
                transaction_content, reference_number, payment_code, reason, category, note,
                exclude_from_stats
            ) VALUES ('manual', NULL, ?, ?, ?, ?, ?, NULL, ?, ?, ?, '', '', ?, ?, ?, ?)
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
            !empty($data['exclude_from_stats']) ? 1 : 0,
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
                   exclude_from_stats, created_at, updated_at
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

        $nextExclude = array_key_exists('exclude_from_stats', $updates)
            ? (!empty($updates['exclude_from_stats']) ? 1 : 0)
            : (int) ($existing['exclude_from_stats'] ?? 0);

        if ($existing['source'] === 'sepay') {
            $stmt = $this->pdo->prepare("
                UPDATE transactions
                SET reason = ?, category = ?, note = ?, exclude_from_stats = ?, updated_at = datetime('now')
                WHERE id = ?
            ");
            $stmt->execute([
                array_key_exists('reason', $updates) ? (string) $updates['reason'] : (string) $existing['reason'],
                array_key_exists('category', $updates) ? (string) $updates['category'] : (string) $existing['category'],
                array_key_exists('note', $updates) ? (string) $updates['note'] : (string) $existing['note'],
                $nextExclude,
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
                    category = ?, note = ?, exclude_from_stats = ?, updated_at = datetime('now')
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
                $nextExclude,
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
                COALESCE(SUM(CASE WHEN transfer_type = 'in' AND exclude_from_stats = 0 THEN amount ELSE 0 END), 0) AS total_in,
                COALESCE(SUM(CASE WHEN transfer_type = 'out' AND exclude_from_stats = 0 THEN amount ELSE 0 END), 0) AS total_out,
                SUM(CASE WHEN transfer_type = 'in' AND exclude_from_stats = 0 THEN 1 ELSE 0 END) AS count_in,
                SUM(CASE WHEN transfer_type = 'out' AND exclude_from_stats = 0 THEN 1 ELSE 0 END) AS count_out,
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
                COALESCE(SUM(CASE WHEN transfer_type = 'in' AND exclude_from_stats = 0 THEN amount ELSE 0 END), 0) AS total_in,
                COALESCE(SUM(CASE WHEN transfer_type = 'out' AND exclude_from_stats = 0 THEN amount ELSE 0 END), 0) AS total_out,
                SUM(CASE WHEN transfer_type = 'in' AND exclude_from_stats = 0 THEN 1 ELSE 0 END) AS count_in,
                SUM(CASE WHEN transfer_type = 'out' AND exclude_from_stats = 0 THEN 1 ELSE 0 END) AS count_out,
                SUM(CASE WHEN TRIM(reason) = '' THEN 1 ELSE 0 END) AS unannotated_count,
                SUM(CASE WHEN exclude_from_stats = 1 THEN 1 ELSE 0 END) AS excluded_count,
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
            WHERE tx_day LIKE ? AND transfer_type = 'out' AND exclude_from_stats = 0{$bankClause}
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
                'excluded_count' => (int) ($tot['excluded_count'] ?? 0),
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
                   exclude_from_stats, created_at, updated_at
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
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function createDebt(array $data): ?array
    {
        $dueDate = isset($data['due_date']) && trim((string) $data['due_date']) !== ''
            ? trim((string) $data['due_date'])
            : null;

        $stmt = $this->pdo->prepare("
            INSERT INTO debts (direction, person_name, amount, reason, note, debt_date, due_date, status, settled_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'open', NULL)
        ");
        $stmt->execute([
            (string) $data['direction'],
            (string) $data['person_name'],
            (int) $data['amount'],
            (string) ($data['reason'] ?? ''),
            (string) ($data['note'] ?? ''),
            (string) $data['debt_date'],
            $dueDate,
        ]);

        return $this->getDebtById((int) $this->pdo->lastInsertId(), true);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getDebtById(int $id, bool $withPayments = true): ?array
    {
        $stmt = $this->pdo->prepare('
            SELECT d.id, d.direction, d.person_name, d.amount, d.reason, d.note,
                   d.debt_date, d.due_date, d.status, d.settled_at, d.created_at, d.updated_at,
                   COALESCE(SUM(p.amount), 0) AS paid_amount,
                   COUNT(p.id) AS payments_count
            FROM debts d
            LEFT JOIN debt_payments p ON p.debt_id = d.id
            WHERE d.id = ?
            GROUP BY d.id
        ');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        $debt = $this->castDebtRow($row);
        if ($withPayments) {
            $debt['payments'] = $this->listDebtPayments($id);
        }
        return $debt;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listDebtPayments(int $debtId): array
    {
        $stmt = $this->pdo->prepare('
            SELECT id, debt_id, amount, paid_at, note, transaction_id, created_at
            FROM debt_payments
            WHERE debt_id = ?
            ORDER BY paid_at DESC, id DESC
        ');
        $stmt->execute([$debtId]);
        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[] = $this->castDebtPaymentRow($row);
        }
        return $rows;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, int>}
     */
    public function listDebts(array $filters = []): array
    {
        $conditions = [];
        $params = [];

        $direction = trim((string) ($filters['direction'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $q = trim((string) ($filters['q'] ?? ''));
        $limit = min(max((int) ($filters['limit'] ?? 200), 1), 500);

        if ($direction === 'receivable' || $direction === 'payable') {
            $conditions[] = 'd.direction = ?';
            $params[] = $direction;
        }

        if ($status === 'open' || $status === 'settled') {
            $conditions[] = 'd.status = ?';
            $params[] = $status;
        }

        if ($q !== '') {
            $pattern = '%' . $q . '%';
            $conditions[] = '(d.person_name LIKE ? OR d.reason LIKE ? OR d.note LIKE ?)';
            array_push($params, $pattern, $pattern, $pattern);
        }

        $whereClause = count($conditions) > 0 ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $params[] = $limit;

        $stmt = $this->pdo->prepare("
            SELECT d.id, d.direction, d.person_name, d.amount, d.reason, d.note,
                   d.debt_date, d.due_date, d.status, d.settled_at, d.created_at, d.updated_at,
                   COALESCE(SUM(p.amount), 0) AS paid_amount,
                   COUNT(p.id) AS payments_count
            FROM debts d
            LEFT JOIN debt_payments p ON p.debt_id = d.id
            {$whereClause}
            GROUP BY d.id
            ORDER BY CASE WHEN d.status = 'open' THEN 0 ELSE 1 END ASC, d.debt_date DESC, d.id DESC
            LIMIT ?
        ");
        $stmt->execute($params);

        $items = [];
        $debtIds = [];
        foreach ($stmt->fetchAll() as $row) {
            $debt = $this->castDebtRow($row);
            $debt['payments'] = [];
            $items[] = $debt;
            $debtIds[] = $debt['id'];
        }

        if (count($debtIds) > 0) {
            $placeholders = implode(',', array_fill(0, count($debtIds), '?'));
            $payStmt = $this->pdo->prepare("
                SELECT id, debt_id, amount, paid_at, note, transaction_id, created_at
                FROM debt_payments
                WHERE debt_id IN ({$placeholders})
                ORDER BY paid_at DESC, id DESC
            ");
            $payStmt->execute($debtIds);

            $byDebt = [];
            foreach ($payStmt->fetchAll() as $pRow) {
                $casted = $this->castDebtPaymentRow($pRow);
                $byDebt[$casted['debt_id']][] = $casted;
            }

            foreach ($items as &$item) {
                $item['payments'] = $byDebt[$item['id']] ?? [];
            }
            unset($item);
        }

        return [
            'items' => $items,
            'summary' => $this->getDebtSummary(),
        ];
    }

    /**
     * @return array<string, int>
     */
    public function getDebtSummary(): array
    {
        $stmt = $this->pdo->query("
            SELECT
                COALESCE(SUM(CASE WHEN direction = 'receivable' AND status = 'open' THEN MAX(amount - paid_amount, 0) ELSE 0 END), 0) AS receivable_remaining,
                COALESCE(SUM(CASE WHEN direction = 'payable' AND status = 'open' THEN MAX(amount - paid_amount, 0) ELSE 0 END), 0) AS payable_remaining,
                SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) AS open_count,
                SUM(CASE WHEN status = 'settled' THEN 1 ELSE 0 END) AS settled_count,
                SUM(CASE WHEN direction = 'receivable' AND status = 'open' THEN 1 ELSE 0 END) AS receivable_open_count,
                SUM(CASE WHEN direction = 'payable' AND status = 'open' THEN 1 ELSE 0 END) AS payable_open_count,
                COUNT(*) AS total_count
            FROM (
                SELECT d.id, d.direction, d.amount, d.status, COALESCE(SUM(p.amount), 0) AS paid_amount
                FROM debts d
                LEFT JOIN debt_payments p ON p.debt_id = d.id
                GROUP BY d.id
            ) sub
        ");
        $row = $stmt->fetch() ?: [];

        $receivableRemaining = (int) ($row['receivable_remaining'] ?? 0);
        $payableRemaining = (int) ($row['payable_remaining'] ?? 0);

        return [
            'receivable_remaining' => $receivableRemaining,
            'payable_remaining' => $payableRemaining,
            'net_balance' => $receivableRemaining - $payableRemaining,
            'open_count' => (int) ($row['open_count'] ?? 0),
            'settled_count' => (int) ($row['settled_count'] ?? 0),
            'receivable_open_count' => (int) ($row['receivable_open_count'] ?? 0),
            'payable_open_count' => (int) ($row['payable_open_count'] ?? 0),
            'total_count' => (int) ($row['total_count'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $updates
     * @return array{item: array<string, mixed>|null, error: string|null, paid_amount?: int}
     */
    public function updateDebt(int $id, array $updates, ?string $nowStr = null): array
    {
        $existing = $this->getDebtById($id, false);
        if ($existing === null) {
            return ['item' => null, 'error' => 'not_found'];
        }

        $nextDirection = array_key_exists('direction', $updates)
            ? (string) $updates['direction']
            : (string) $existing['direction'];
        $nextPerson = array_key_exists('person_name', $updates)
            ? (string) $updates['person_name']
            : (string) $existing['person_name'];
        $nextAmount = array_key_exists('amount', $updates)
            ? (int) $updates['amount']
            : (int) $existing['amount'];
        $nextReason = array_key_exists('reason', $updates)
            ? (string) $updates['reason']
            : (string) $existing['reason'];
        $nextNote = array_key_exists('note', $updates)
            ? (string) $updates['note']
            : (string) $existing['note'];
        $nextDate = array_key_exists('debt_date', $updates)
            ? (string) $updates['debt_date']
            : (string) $existing['debt_date'];
        $nextDueDate = array_key_exists('due_date', $updates)
            ? (trim((string) ($updates['due_date'] ?? '')) !== '' ? trim((string) $updates['due_date']) : null)
            : $existing['due_date'];

        $paidAmount = (int) $existing['paid_amount'];
        if ($nextAmount < $paidAmount) {
            return ['item' => null, 'error' => 'amount_below_paid', 'paid_amount' => $paidAmount];
        }

        $nextStatus = $nextAmount === $paidAmount ? 'settled' : 'open';
        $nextSettledAt = $nextStatus === 'settled'
            ? ($existing['settled_at'] ?: ($nowStr ?? date('Y-m-d H:i:s')))
            : null;

        $stmt = $this->pdo->prepare("
            UPDATE debts
            SET direction = ?, person_name = ?, amount = ?, reason = ?, note = ?,
                debt_date = ?, due_date = ?, status = ?, settled_at = ?, updated_at = datetime('now')
            WHERE id = ?
        ");
        $stmt->execute([
            $nextDirection,
            $nextPerson,
            $nextAmount,
            $nextReason,
            $nextNote,
            $nextDate,
            $nextDueDate,
            $nextStatus,
            $nextSettledAt,
            $id,
        ]);

        return ['item' => $this->getDebtById($id, true), 'error' => null];
    }

    public function deleteDebt(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM debts WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{item: array<string, mixed>|null, payment: array<string, mixed>|null, error: string|null, remaining?: int}
     */
    public function addDebtPayment(int $debtId, array $data): array
    {
        $this->pdo->beginTransaction();
        try {
            $existing = $this->getDebtById($debtId, false);
            if ($existing === null) {
                $this->pdo->rollBack();
                return ['item' => null, 'payment' => null, 'error' => 'not_found'];
            }

            $remaining = (int) $existing['remaining_amount'];
            if ($remaining <= 0) {
                $this->pdo->rollBack();
                return ['item' => null, 'payment' => null, 'error' => 'already_settled', 'remaining' => 0];
            }

            $payAmount = (int) $data['amount'];
            if ($payAmount > $remaining) {
                $this->pdo->rollBack();
                return ['item' => null, 'payment' => null, 'error' => 'exceeds_remaining', 'remaining' => $remaining];
            }

            $paidAt = (string) $data['paid_at'];
            $note = (string) ($data['note'] ?? '');
            $txId = isset($data['transaction_id']) && (int) $data['transaction_id'] > 0
                ? (int) $data['transaction_id']
                : null;

            if ($txId !== null) {
                $txCheck = $this->pdo->prepare('SELECT id FROM transactions WHERE id = ?');
                $txCheck->execute([$txId]);
                if ($txCheck->fetch() === false) {
                    $this->pdo->rollBack();
                    return ['item' => null, 'payment' => null, 'error' => 'tx_not_found'];
                }

                $dupCheck = $this->pdo->prepare('SELECT id FROM debt_payments WHERE debt_id = ? AND transaction_id = ?');
                $dupCheck->execute([$debtId, $txId]);
                if ($dupCheck->fetch() !== false) {
                    $this->pdo->rollBack();
                    return ['item' => null, 'payment' => null, 'error' => 'tx_already_linked'];
                }
            }

            $insertStmt = $this->pdo->prepare('
                INSERT INTO debt_payments (debt_id, amount, paid_at, note, transaction_id)
                VALUES (?, ?, ?, ?, ?)
            ');
            $insertStmt->execute([$debtId, $payAmount, $paidAt, $note, $txId]);
            $paymentId = (int) $this->pdo->lastInsertId();

            $newPaid = (int) $existing['paid_amount'] + $payAmount;
            if ($newPaid >= (int) $existing['amount']) {
                $upd = $this->pdo->prepare("
                    UPDATE debts
                    SET status = 'settled', settled_at = ?, updated_at = datetime('now')
                    WHERE id = ?
                ");
                $upd->execute([$paidAt, $debtId]);
            } else {
                $upd = $this->pdo->prepare("
                    UPDATE debts
                    SET status = 'open', settled_at = NULL, updated_at = datetime('now')
                    WHERE id = ?
                ");
                $upd->execute([$debtId]);
            }

            $pStmt = $this->pdo->prepare('SELECT id, debt_id, amount, paid_at, note, transaction_id, created_at FROM debt_payments WHERE id = ?');
            $pStmt->execute([$paymentId]);
            $paymentRow = $pStmt->fetch();

            $this->pdo->commit();

            return [
                'item' => $this->getDebtById($debtId, true),
                'payment' => $paymentRow === false ? null : $this->castDebtPaymentRow($paymentRow),
                'error' => null,
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array{item: array<string, mixed>|null, deleted: bool}
     */
    public function deleteDebtPayment(int $debtId, int $paymentId): array
    {
        $this->pdo->beginTransaction();
        try {
            $delStmt = $this->pdo->prepare('DELETE FROM debt_payments WHERE id = ? AND debt_id = ?');
            $delStmt->execute([$paymentId, $debtId]);
            if ($delStmt->rowCount() === 0) {
                $this->pdo->rollBack();
                return ['item' => null, 'deleted' => false];
            }

            $debt = $this->getDebtById($debtId, false);
            if ($debt !== null) {
                if ((int) $debt['paid_amount'] < (int) $debt['amount']) {
                    $upd = $this->pdo->prepare("
                        UPDATE debts
                        SET status = 'open', settled_at = NULL, updated_at = datetime('now')
                        WHERE id = ?
                    ");
                    $upd->execute([$debtId]);
                } else {
                    $upd = $this->pdo->prepare("UPDATE debts SET updated_at = datetime('now') WHERE id = ?");
                    $upd->execute([$debtId]);
                }
            }

            $this->pdo->commit();
            return ['item' => $this->getDebtById($debtId, true), 'deleted' => true];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * List open debts with a due_date on or before ($todayYmd + $daysAhead).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listDueDebtsForReminder(string $todayYmd, int $daysAhead = 3): array
    {
        $ts = strtotime($todayYmd . ' 00:00:00');
        if ($ts === false) {
            return [];
        }
        $cutoffYmd = date('Y-m-d', $ts + max(0, $daysAhead) * 86400);

        $stmt = $this->pdo->prepare("
            SELECT d.id, d.direction, d.person_name, d.amount, d.reason, d.note,
                   d.debt_date, d.due_date, d.status, d.settled_at, d.created_at, d.updated_at,
                   COALESCE(SUM(p.amount), 0) AS paid_amount,
                   COUNT(p.id) AS payments_count
            FROM debts d
            LEFT JOIN debt_payments p ON p.debt_id = d.id
            WHERE d.status = 'open'
              AND d.due_date IS NOT NULL
              AND TRIM(d.due_date) != ''
              AND d.due_date <= ?
            GROUP BY d.id
            ORDER BY d.due_date ASC, d.id ASC
        ");
        $stmt->execute([$cutoffYmd]);

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = $this->castDebtRow($row, $todayYmd);
        }
        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listCategoryRules(bool $onlyActive = false): array
    {
        $where = $onlyActive ? 'WHERE active = 1' : '';
        $stmt = $this->pdo->query("
            SELECT id, keyword, transfer_type, category, default_reason, exclude_from_stats,
                   priority, active, created_at, updated_at
            FROM category_rules
            {$where}
            ORDER BY priority ASC, id ASC
        ");
        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[] = $this->castCategoryRuleRow($row);
        }
        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCategoryRuleById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('
            SELECT id, keyword, transfer_type, category, default_reason, exclude_from_stats,
                   priority, active, created_at, updated_at
            FROM category_rules
            WHERE id = ?
        ');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->castCategoryRuleRow($row);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function createCategoryRule(array $data): ?array
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO category_rules (
                keyword, transfer_type, category, default_reason, exclude_from_stats, priority, active
            ) VALUES (?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            trim((string) $data['keyword']),
            (string) ($data['transfer_type'] ?? 'all'),
            (string) ($data['category'] ?? 'Khác'),
            trim((string) ($data['default_reason'] ?? '')),
            !empty($data['exclude_from_stats']) ? 1 : 0,
            (int) ($data['priority'] ?? 100),
            array_key_exists('active', $data) ? (!empty($data['active']) ? 1 : 0) : 1,
        ]);
        return $this->getCategoryRuleById((int) $this->pdo->lastInsertId());
    }

    /**
     * @param array<string, mixed> $updates
     * @return array<string, mixed>|null
     */
    public function updateCategoryRule(int $id, array $updates): ?array
    {
        $existing = $this->getCategoryRuleById($id);
        if ($existing === null) {
            return null;
        }

        $stmt = $this->pdo->prepare("
            UPDATE category_rules
            SET keyword = ?, transfer_type = ?, category = ?, default_reason = ?,
                exclude_from_stats = ?, priority = ?, active = ?, updated_at = datetime('now')
            WHERE id = ?
        ");
        $stmt->execute([
            array_key_exists('keyword', $updates) ? trim((string) $updates['keyword']) : (string) $existing['keyword'],
            array_key_exists('transfer_type', $updates) ? (string) $updates['transfer_type'] : (string) $existing['transfer_type'],
            array_key_exists('category', $updates) ? (string) $updates['category'] : (string) $existing['category'],
            array_key_exists('default_reason', $updates) ? trim((string) $updates['default_reason']) : (string) $existing['default_reason'],
            array_key_exists('exclude_from_stats', $updates) ? (!empty($updates['exclude_from_stats']) ? 1 : 0) : (int) $existing['exclude_from_stats'],
            array_key_exists('priority', $updates) ? (int) $updates['priority'] : (int) $existing['priority'],
            array_key_exists('active', $updates) ? (!empty($updates['active']) ? 1 : 0) : (int) $existing['active'],
            $id,
        ]);
        return $this->getCategoryRuleById($id);
    }

    public function deleteCategoryRule(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM category_rules WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Match a transaction content against active rules (supports '|' separated keyword variants).
     *
     * @param array<int, array<string, mixed>> $rules
     * @return array<string, mixed>|null
     */
    public static function matchCategoryRule(array $rules, string $content, string $transferType): ?array
    {
        $haystack = trim($content);
        if ($haystack === '') {
            return null;
        }

        foreach ($rules as $rule) {
            if (empty($rule['active'])) {
                continue;
            }
            $ruleType = (string) ($rule['transfer_type'] ?? 'all');
            if ($ruleType !== 'all' && $ruleType !== $transferType) {
                continue;
            }
            $rawKeyword = trim((string) ($rule['keyword'] ?? ''));
            if ($rawKeyword === '') {
                continue;
            }
            $variants = array_filter(array_map('trim', explode('|', $rawKeyword)), static fn (string $v): bool => $v !== '');
            foreach ($variants as $variant) {
                if (mb_stripos($haystack, $variant, 0, 'UTF-8') !== false) {
                    return $rule;
                }
            }
        }

        return null;
    }

    /**
     * Retroactively apply active category_rules to existing unannotated transactions.
     *
     * @return array{matched: int, updated: int, dry_run: bool}
     */
    public function applyCategoryRulesToExisting(bool $dryRun = false, string $bankAccountId = '', bool $includeManual = false): array
    {
        $rules = $this->listCategoryRules(true);
        if (count($rules) === 0) {
            return ['matched' => 0, 'updated' => 0, 'dry_run' => $dryRun];
        }

        $sql = "SELECT id, transfer_type, transaction_content, reason, category, exclude_from_stats
                FROM transactions
                WHERE TRIM(reason) = ''";
        $params = [];
        if ($bankAccountId !== '') {
            $sql .= $includeManual
                ? " AND (bank_account_id = ? OR source = 'manual')"
                : ' AND bank_account_id = ?';
            $params[] = $bankAccountId;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $candidates = $stmt->fetchAll();

        $matched = 0;
        $updated = 0;

        if (!$dryRun) {
            $updStmt = $this->pdo->prepare("
                UPDATE transactions
                SET category = ?, reason = ?, exclude_from_stats = ?, updated_at = datetime('now')
                WHERE id = ?
            ");
            $this->pdo->beginTransaction();
            try {
                foreach ($candidates as $tx) {
                    $rule = self::matchCategoryRule(
                        $rules,
                        (string) ($tx['transaction_content'] ?? ''),
                        (string) ($tx['transfer_type'] ?? 'out')
                    );
                    if ($rule === null) {
                        continue;
                    }
                    $matched += 1;
                    $nextCat = (string) $rule['category'];
                    $nextReason = trim((string) $rule['default_reason']) !== ''
                        ? (string) $rule['default_reason']
                        : (string) ($tx['reason'] ?? '');
                    $nextExclude = !empty($rule['exclude_from_stats'])
                        ? 1
                        : (int) ($tx['exclude_from_stats'] ?? 0);

                    $updStmt->execute([$nextCat, $nextReason, $nextExclude, (int) $tx['id']]);
                    if ($updStmt->rowCount() > 0) {
                        $updated += 1;
                    }
                }
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        } else {
            foreach ($candidates as $tx) {
                $rule = self::matchCategoryRule(
                    $rules,
                    (string) ($tx['transaction_content'] ?? ''),
                    (string) ($tx['transfer_type'] ?? 'out')
                );
                if ($rule !== null) {
                    $matched += 1;
                }
            }
        }

        return ['matched' => $matched, 'updated' => $updated, 'dry_run' => $dryRun];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function castCategoryRuleRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'keyword' => (string) $row['keyword'],
            'transfer_type' => (string) $row['transfer_type'],
            'category' => (string) $row['category'],
            'default_reason' => (string) $row['default_reason'],
            'exclude_from_stats' => (int) $row['exclude_from_stats'],
            'priority' => (int) $row['priority'],
            'active' => (int) $row['active'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function castDebtRow(array $row, ?string $referenceDay = null): array
    {
        $amount = (int) $row['amount'];
        $paidAmount = (int) ($row['paid_amount'] ?? 0);
        $status = (string) $row['status'];
        $dueDateRaw = isset($row['due_date']) && trim((string) $row['due_date']) !== ''
            ? trim((string) $row['due_date'])
            : null;

        $dueStatus = 'none';
        $daysUntilDue = null;
        if ($dueDateRaw !== null && $status === 'open') {
            $todayStr = $referenceDay ?? date('Y-m-d');
            $todayTs = strtotime($todayStr . ' 00:00:00');
            $dueTs = strtotime($dueDateRaw . ' 00:00:00');
            if ($todayTs !== false && $dueTs !== false) {
                $daysUntilDue = (int) round(($dueTs - $todayTs) / 86400);
                if ($daysUntilDue < 0) {
                    $dueStatus = 'overdue';
                } elseif ($daysUntilDue <= 3) {
                    $dueStatus = 'due_soon';
                } else {
                    $dueStatus = 'ok';
                }
            }
        }

        return [
            'id' => (int) $row['id'],
            'direction' => (string) $row['direction'],
            'person_name' => (string) $row['person_name'],
            'amount' => $amount,
            'paid_amount' => $paidAmount,
            'remaining_amount' => max($amount - $paidAmount, 0),
            'payments_count' => (int) ($row['payments_count'] ?? 0),
            'reason' => (string) $row['reason'],
            'note' => (string) $row['note'],
            'debt_date' => (string) $row['debt_date'],
            'due_date' => $dueDateRaw,
            'due_status' => $dueStatus,
            'days_until_due' => $daysUntilDue,
            'status' => $status,
            'settled_at' => $row['settled_at'] !== null ? (string) $row['settled_at'] : null,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function castDebtPaymentRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'debt_id' => (int) $row['debt_id'],
            'amount' => (int) $row['amount'],
            'paid_at' => (string) $row['paid_at'],
            'note' => (string) $row['note'],
            'transaction_id' => isset($row['transaction_id']) && $row['transaction_id'] !== null
                ? (int) $row['transaction_id']
                : null,
            'created_at' => (string) $row['created_at'],
        ];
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
        $row['exclude_from_stats'] = isset($row['exclude_from_stats']) ? (int) $row['exclude_from_stats'] : 0;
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
