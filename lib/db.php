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

            CREATE TABLE IF NOT EXISTS budgets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                year_month TEXT NOT NULL,
                category TEXT NOT NULL,
                limit_amount INTEGER NOT NULL CHECK (limit_amount > 0),
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(year_month, category)
            );

            CREATE INDEX IF NOT EXISTS idx_budgets_ym ON budgets (year_month);

            CREATE TABLE IF NOT EXISTS recurring_bills (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL,
                amount INTEGER NOT NULL CHECK (amount > 0),
                category TEXT NOT NULL DEFAULT 'Hóa đơn',
                due_day INTEGER NOT NULL CHECK (due_day >= 1 AND due_day <= 31),
                note TEXT NOT NULL DEFAULT '',
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            );

            CREATE TABLE IF NOT EXISTS recurring_bill_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bill_id INTEGER NOT NULL,
                year_month TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'paid' CHECK (status IN ('paid', 'skipped')),
                paid_amount INTEGER NOT NULL DEFAULT 0,
                paid_at TEXT NOT NULL,
                transaction_id INTEGER,
                note TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(bill_id, year_month),
                FOREIGN KEY (bill_id) REFERENCES recurring_bills(id) ON DELETE CASCADE
            );

            CREATE INDEX IF NOT EXISTS idx_bill_logs_ym ON recurring_bill_logs (year_month);

            CREATE TABLE IF NOT EXISTS saving_goals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                target_amount INTEGER NOT NULL CHECK (target_amount > 0),
                target_date TEXT,
                note TEXT NOT NULL DEFAULT '',
                status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'completed')),
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            );

            CREATE TABLE IF NOT EXISTS saving_allocations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                goal_id INTEGER NOT NULL,
                entry_type TEXT NOT NULL CHECK (entry_type IN ('deposit', 'withdraw')),
                amount INTEGER NOT NULL CHECK (amount > 0),
                entry_date TEXT NOT NULL,
                transaction_id INTEGER,
                note TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (goal_id) REFERENCES saving_goals(id) ON DELETE CASCADE
            );

            CREATE INDEX IF NOT EXISTS idx_saving_alloc_goal ON saving_allocations (goal_id, entry_date DESC);

            CREATE TABLE IF NOT EXISTS paylater_plans (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                provider TEXT NOT NULL DEFAULT 'Khác',
                title TEXT NOT NULL,
                total_amount INTEGER NOT NULL CHECK (total_amount > 0),
                fee_amount INTEGER NOT NULL DEFAULT 0,
                installments_count INTEGER NOT NULL DEFAULT 1,
                purchase_date TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'settled')),
                raw_ai_json TEXT NOT NULL DEFAULT '',
                note TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            );

            CREATE TABLE IF NOT EXISTS paylater_installments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                plan_id INTEGER NOT NULL,
                period_no INTEGER NOT NULL DEFAULT 1,
                due_date TEXT NOT NULL,
                amount INTEGER NOT NULL CHECK (amount > 0),
                status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'paid')),
                paid_at TEXT,
                transaction_id INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (plan_id) REFERENCES paylater_plans(id) ON DELETE CASCADE
            );

            CREATE INDEX IF NOT EXISTS idx_paylater_inst_plan ON paylater_installments (plan_id, period_no ASC);
            CREATE INDEX IF NOT EXISTS idx_paylater_inst_due ON paylater_installments (status, due_date ASC);

            CREATE TABLE IF NOT EXISTS custom_categories (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            );

            CREATE TABLE IF NOT EXISTS networth_snapshots (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                snapshot_month TEXT NOT NULL UNIQUE,
                mb_balance INTEGER NOT NULL DEFAULT 0,
                cash_balance INTEGER NOT NULL DEFAULT 0,
                tpbank_balance INTEGER NOT NULL DEFAULT 0,
                receivable_total INTEGER NOT NULL DEFAULT 0,
                payable_total INTEGER NOT NULL DEFAULT 0,
                paylater_total INTEGER NOT NULL DEFAULT 0,
                net_worth INTEGER NOT NULL DEFAULT 0,
                note TEXT NOT NULL DEFAULT '',
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            );
        ");

        // Backward-compatible additive migrations for existing production SQLite databases
        $this->ensureColumn('transactions', 'exclude_from_stats', 'INTEGER NOT NULL DEFAULT 0');
        $this->ensureColumn('transactions', 'tags', "TEXT NOT NULL DEFAULT ''");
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

        $findBySepayIdStmt = $this->pdo->prepare('SELECT id, sepay_id FROM transactions WHERE sepay_id = ? LIMIT 1');
        $findByRefStmt = $this->pdo->prepare("
            SELECT id, sepay_id FROM transactions
            WHERE source = 'sepay'
              AND bank_account_id = ?
              AND transfer_type = ?
              AND amount = ?
              AND tx_day = ?
              AND reference_number = ?
            LIMIT 1
        ");
        $findByExactStmt = $this->pdo->prepare("
            SELECT id, sepay_id FROM transactions
            WHERE source = 'sepay'
              AND bank_account_id = ?
              AND transfer_type = ?
              AND amount = ?
              AND transaction_date = ?
              AND transaction_content = ?
            LIMIT 1
        ");
        $upgradeSepayIdStmt = $this->pdo->prepare("UPDATE transactions SET sepay_id = ?, updated_at = datetime('now') WHERE id = ?");

        $inserted = 0;
        $skipped = 0;
        $autoCategorized = 0;
        $insertedRows = [];

        $this->pdo->beginTransaction();
        try {
            foreach ($rows as $row) {
                $sepayId = trim((string) ($row['sepay_id'] ?? ''));
                $bankAccId = (string) ($row['bank_account_id'] ?? '');
                $transferType = (string) ($row['transfer_type'] ?? 'out');
                $amount = (int) ($row['amount'] ?? 0);
                $txDate = (string) ($row['transaction_date'] ?? '');
                $txDay = (string) ($row['tx_day'] ?? '');
                $content = (string) ($row['transaction_content'] ?? '');
                $refNumber = trim((string) ($row['reference_number'] ?? ''));

                // Cross-source dedupe: SePay Webhook sends numeric id while SePay API v2 sends UUID id.
                // Check by sepay_id first, then by (bank_account_id, transfer_type, amount, tx_day, reference_number)
                // or exact (bank_account_id, transfer_type, amount, transaction_date, transaction_content).
                $existingDup = null;
                if ($sepayId !== '') {
                    $findBySepayIdStmt->execute([$sepayId]);
                    $found = $findBySepayIdStmt->fetch();
                    if ($found !== false) {
                        $existingDup = $found;
                    }
                }
                if ($existingDup === null && $refNumber !== '') {
                    $findByRefStmt->execute([$bankAccId, $transferType, $amount, $txDay, $refNumber]);
                    $found = $findByRefStmt->fetch();
                    if ($found !== false) {
                        $existingDup = $found;
                    }
                }
                if ($existingDup === null && $txDate !== '') {
                    $findByExactStmt->execute([$bankAccId, $transferType, $amount, $txDate, $content]);
                    $found = $findByExactStmt->fetch();
                    if ($found !== false) {
                        $existingDup = $found;
                    }
                }

                if ($existingDup !== null) {
                    // If existing row came from Webhook (numeric sepay_id) and incoming row has canonical UUID from API v2,
                    // upgrade sepay_id in-place so future syncs hit the UNIQUE index directly while keeping user annotations.
                    $oldSepayId = (string) ($existingDup['sepay_id'] ?? '');
                    if ($sepayId !== '' && $sepayId !== $oldSepayId && preg_match('/^\d+$/', $oldSepayId) === 1 && preg_match('/^\d+$/', $sepayId) !== 1) {
                        $upgradeSepayIdStmt->execute([$sepayId, (int) $existingDup['id']]);
                    }
                    $skipped += 1;
                    continue;
                }

                $defaultCategory = $transferType === 'in' ? 'Thu nhập' : 'Chưa phân loại';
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
                    $sepayId,
                    $bankAccId,
                    (string) ($row['bank_brand_name'] ?? ''),
                    (string) ($row['account_last4'] ?? ''),
                    $transferType,
                    $amount,
                    isset($row['accumulated']) ? (int) $row['accumulated'] : null,
                    $txDate,
                    $txDay,
                    $content,
                    $refNumber,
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
                exclude_from_stats, tags
            ) VALUES ('manual', NULL, ?, ?, ?, ?, ?, NULL, ?, ?, ?, '', '', ?, ?, ?, ?, ?)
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
            trim((string) ($data['tags'] ?? '')),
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
                   exclude_from_stats, tags, created_at, updated_at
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
        $nextTags = array_key_exists('tags', $updates)
            ? trim((string) $updates['tags'])
            : (string) ($existing['tags'] ?? '');

        if ($existing['source'] === 'sepay') {
            $stmt = $this->pdo->prepare("
                UPDATE transactions
                SET reason = ?, category = ?, note = ?, exclude_from_stats = ?, tags = ?, updated_at = datetime('now')
                WHERE id = ?
            ");
            $stmt->execute([
                array_key_exists('reason', $updates) ? (string) $updates['reason'] : (string) $existing['reason'],
                array_key_exists('category', $updates) ? (string) $updates['category'] : (string) $existing['category'],
                array_key_exists('note', $updates) ? (string) $updates['note'] : (string) $existing['note'],
                $nextExclude,
                $nextTags,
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
                    category = ?, note = ?, exclude_from_stats = ?, tags = ?, updated_at = datetime('now')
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
                $nextTags,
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
            $conditions[] = '(reason LIKE ? OR transaction_content LIKE ? OR category LIKE ? OR note LIKE ? OR reference_number LIKE ? OR tags LIKE ?)';
            array_push($params, $pattern, $pattern, $pattern, $pattern, $pattern, $pattern);
        }

        $whereClause = count($conditions) > 0 ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $params[] = $limit;

        $stmt = $this->pdo->prepare("
            SELECT id, source, sepay_id, bank_account_id, bank_brand_name, account_last4,
                   transfer_type, amount, accumulated, transaction_date, tx_day,
                   transaction_content, reference_number, payment_code, reason, category, note,
                   exclude_from_stats, tags, created_at, updated_at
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

    // =========================================================================
    // PHASE 2: BUDGETS, RECURRING BILLS & MULTI-MONTH ANALYTICS
    // =========================================================================

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listBudgetsWithProgress(string $yearMonth, string $bankAccountId = '', bool $includeManual = false): array
    {
        $stmt = $this->pdo->prepare('
            SELECT id, year_month, category, limit_amount, created_at, updated_at
            FROM budgets
            WHERE year_month = ?
            ORDER BY category ASC
        ');
        $stmt->execute([$yearMonth]);
        $rows = $stmt->fetchAll();

        $summary = $this->getMonthSummary($yearMonth, $bankAccountId, $includeManual);
        $spentByCat = [];
        foreach ($summary['categories'] as $c) {
            $spentByCat[(string) $c['category']] = (int) $c['total_out'];
        }

        $items = [];
        foreach ($rows as $row) {
            $cat = (string) $row['category'];
            $limit = (int) $row['limit_amount'];
            $spent = $spentByCat[$cat] ?? 0;
            $pct = $limit > 0 ? round(($spent / $limit) * 100, 1) : 0.0;
            $status = $pct >= 100.0 ? 'exceeded' : ($pct >= 80.0 ? 'warning' : 'ok');

            $items[] = [
                'id' => (int) $row['id'],
                'year_month' => (string) $row['year_month'],
                'category' => $cat,
                'limit_amount' => $limit,
                'spent_amount' => $spent,
                'remaining_amount' => $limit - $spent,
                'percent' => $pct,
                'status' => $status,
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
            ];
        }
        return $items;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function upsertBudget(string $yearMonth, string $category, int $limitAmount): ?array
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO budgets (year_month, category, limit_amount, updated_at)
            VALUES (?, ?, ?, datetime('now'))
            ON CONFLICT(year_month, category) DO UPDATE SET
                limit_amount = excluded.limit_amount,
                updated_at = datetime('now')
        ");
        $stmt->execute([$yearMonth, $category, $limitAmount]);

        $sel = $this->pdo->prepare('SELECT id, year_month, category, limit_amount, created_at, updated_at FROM budgets WHERE year_month = ? AND category = ?');
        $sel->execute([$yearMonth, $category]);
        $row = $sel->fetch();
        if ($row === false) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'year_month' => (string) $row['year_month'],
            'category' => (string) $row['category'],
            'limit_amount' => (int) $row['limit_amount'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    public function deleteBudget(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM budgets WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    public function copyBudgetsFromPreviousMonth(string $targetYearMonth): int
    {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $targetYearMonth . '-01');
        if ($dt === false) {
            return 0;
        }
        $prevYm = $dt->modify('-1 month')->format('Y-m');
        $stmt = $this->pdo->prepare('
            INSERT OR IGNORE INTO budgets (year_month, category, limit_amount)
            SELECT ?, category, limit_amount
            FROM budgets
            WHERE year_month = ?
        ');
        $stmt->execute([$targetYearMonth, $prevYm]);
        return $stmt->rowCount();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRecurringBillsForMonth(string $yearMonth, ?string $todayYmd = null): array
    {
        $stmt = $this->pdo->prepare('
            SELECT b.id, b.title, b.amount, b.category, b.due_day, b.note, b.active,
                   b.created_at, b.updated_at,
                   l.id AS log_id, l.status AS log_status, l.paid_amount, l.paid_at,
                   l.transaction_id AS log_transaction_id, l.note AS log_note
            FROM recurring_bills b
            LEFT JOIN recurring_bill_logs l ON l.bill_id = b.id AND l.year_month = ?
            ORDER BY b.active DESC, b.due_day ASC, b.id ASC
        ');
        $stmt->execute([$yearMonth]);

        $todayStr = $todayYmd ?? date('Y-m-d');
        $todayTs = strtotime($todayStr . ' 00:00:00');
        $ymDt = DateTimeImmutable::createFromFormat('Y-m-d', $yearMonth . '-01');
        $lastDayOfMonth = $ymDt !== false ? (int) $ymDt->format('t') : 28;

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $dueDay = (int) $row['due_day'];
            $clampedDay = min($dueDay, $lastDayOfMonth);
            $dueDate = sprintf('%s-%02d', $yearMonth, $clampedDay);
            $paidStatus = $row['log_status'] !== null ? (string) $row['log_status'] : 'pending';
            $dueState = 'ok';
            $daysUntil = null;

            if ($paidStatus === 'pending' && !empty($row['active']) && $todayTs !== false) {
                $dueTs = strtotime($dueDate . ' 00:00:00');
                if ($dueTs !== false) {
                    $daysUntil = (int) round(($dueTs - $todayTs) / 86400);
                    if ($daysUntil < 0) {
                        $dueState = 'overdue';
                    } elseif ($daysUntil <= 3) {
                        $dueState = 'due_soon';
                    }
                }
            }

            $items[] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'amount' => (int) $row['amount'],
                'category' => (string) $row['category'],
                'due_day' => $dueDay,
                'due_date' => $dueDate,
                'note' => (string) $row['note'],
                'active' => (int) $row['active'],
                'month_status' => $paidStatus,
                'due_state' => $dueState,
                'days_until_due' => $daysUntil,
                'paid_amount' => $row['paid_amount'] !== null ? (int) $row['paid_amount'] : 0,
                'paid_at' => $row['paid_at'] !== null ? (string) $row['paid_at'] : null,
                'transaction_id' => $row['log_transaction_id'] !== null ? (int) $row['log_transaction_id'] : null,
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
            ];
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function createRecurringBill(array $data): ?array
    {
        $stmt = $this->pdo->prepare('
            INSERT INTO recurring_bills (title, amount, category, due_day, note, active)
            VALUES (?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            trim((string) $data['title']),
            (int) $data['amount'],
            (string) ($data['category'] ?? 'Hóa đơn'),
            max(1, min(31, (int) $data['due_day'])),
            trim((string) ($data['note'] ?? '')),
            array_key_exists('active', $data) ? (!empty($data['active']) ? 1 : 0) : 1,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $sel = $this->pdo->prepare('SELECT * FROM recurring_bills WHERE id = ?');
        $sel->execute([$id]);
        $row = $sel->fetch();
        return $row === false ? null : [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'amount' => (int) $row['amount'],
            'category' => (string) $row['category'],
            'due_day' => (int) $row['due_day'],
            'note' => (string) $row['note'],
            'active' => (int) $row['active'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $updates
     * @return array<string, mixed>|null
     */
    public function updateRecurringBill(int $id, array $updates): ?array
    {
        $sel = $this->pdo->prepare('SELECT * FROM recurring_bills WHERE id = ?');
        $sel->execute([$id]);
        $existing = $sel->fetch();
        if ($existing === false) {
            return null;
        }

        $stmt = $this->pdo->prepare("
            UPDATE recurring_bills
            SET title = ?, amount = ?, category = ?, due_day = ?, note = ?, active = ?, updated_at = datetime('now')
            WHERE id = ?
        ");
        $stmt->execute([
            array_key_exists('title', $updates) ? trim((string) $updates['title']) : (string) $existing['title'],
            array_key_exists('amount', $updates) ? (int) $updates['amount'] : (int) $existing['amount'],
            array_key_exists('category', $updates) ? (string) $updates['category'] : (string) $existing['category'],
            array_key_exists('due_day', $updates) ? max(1, min(31, (int) $updates['due_day'])) : (int) $existing['due_day'],
            array_key_exists('note', $updates) ? trim((string) $updates['note']) : (string) $existing['note'],
            array_key_exists('active', $updates) ? (!empty($updates['active']) ? 1 : 0) : (int) $existing['active'],
            $id,
        ]);

        $sel->execute([$id]);
        $row = $sel->fetch();
        return $row === false ? null : [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'amount' => (int) $row['amount'],
            'category' => (string) $row['category'],
            'due_day' => (int) $row['due_day'],
            'note' => (string) $row['note'],
            'active' => (int) $row['active'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    public function deleteRecurringBill(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM recurring_bills WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    public function markRecurringBillStatus(int $billId, string $yearMonth, string $status, int $paidAmount, string $paidAt, ?int $txId = null, string $note = ''): bool
    {
        $chk = $this->pdo->prepare('SELECT id FROM recurring_bills WHERE id = ?');
        $chk->execute([$billId]);
        if ($chk->fetch() === false) {
            return false;
        }

        if ($status === 'pending') {
            $del = $this->pdo->prepare('DELETE FROM recurring_bill_logs WHERE bill_id = ? AND year_month = ?');
            $del->execute([$billId, $yearMonth]);
            return true;
        }

        $stmt = $this->pdo->prepare('
            INSERT INTO recurring_bill_logs (bill_id, year_month, status, paid_amount, paid_at, transaction_id, note)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(bill_id, year_month) DO UPDATE SET
                status = excluded.status,
                paid_amount = excluded.paid_amount,
                paid_at = excluded.paid_at,
                transaction_id = excluded.transaction_id,
                note = excluded.note
        ');
        $stmt->execute([$billId, $yearMonth, $status, $paidAmount, $paidAt, $txId, $note]);
        return true;
    }

    /**
     * Multi-month trend & month-over-month category comparison.
     *
     * @return array<string, mixed>
     */
    public function getMultiMonthAnalytics(string $endYearMonth, int $monthsCount = 6, string $bankAccountId = '', bool $includeManual = false): array
    {
        $safeMonths = min(max($monthsCount, 2), 12);
        $endDt = DateTimeImmutable::createFromFormat('Y-m-d', $endYearMonth . '-01');
        if ($endDt === false) {
            $endDt = new DateTimeImmutable(date('Y-m-01'));
        }

        $series = [];
        for ($i = $safeMonths - 1; $i >= 0; $i--) {
            $ym = $endDt->modify("-{$i} months")->format('Y-m');
            $sum = $this->getMonthSummary($ym, $bankAccountId, $includeManual);
            $series[] = [
                'month' => $ym,
                'total_in' => (int) $sum['totals']['total_in'],
                'total_out' => (int) $sum['totals']['total_out'],
                'net' => (int) $sum['totals']['net'],
                'count_out' => (int) $sum['totals']['count_out'],
            ];
        }

        $currYm = $endDt->format('Y-m');
        $prevYm = $endDt->modify('-1 month')->format('Y-m');
        $currSum = $this->getMonthSummary($currYm, $bankAccountId, $includeManual);
        $prevSum = $this->getMonthSummary($prevYm, $bankAccountId, $includeManual);

        $prevCatMap = [];
        foreach ($prevSum['categories'] as $c) {
            $prevCatMap[(string) $c['category']] = (int) $c['total_out'];
        }
        $currCatMap = [];
        foreach ($currSum['categories'] as $c) {
            $currCatMap[(string) $c['category']] = (int) $c['total_out'];
        }

        $allCats = array_unique(array_merge(array_keys($currCatMap), array_keys($prevCatMap)));
        $comparison = [];
        foreach ($allCats as $cat) {
            $cur = $currCatMap[$cat] ?? 0;
            $prv = $prevCatMap[$cat] ?? 0;
            $diff = $cur - $prv;
            $diffPct = $prv > 0 ? round(($diff / $prv) * 100, 1) : ($cur > 0 ? 100.0 : 0.0);
            $comparison[] = [
                'category' => $cat,
                'current_out' => $cur,
                'prev_out' => $prv,
                'diff' => $diff,
                'diff_pct' => $diffPct,
            ];
        }
        usort($comparison, static fn (array $a, array $b): int => $b['current_out'] <=> $a['current_out']);

        return [
            'end_month' => $currYm,
            'prev_month' => $prevYm,
            'months' => $series,
            'category_comparison' => $comparison,
        ];
    }

    // =========================================================================
    // PHASE 3A: TPBANK SAVINGS FUND & SAVING GOALS
    // =========================================================================

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listSavingGoals(bool $withAllocations = true): array
    {
        $stmt = $this->pdo->query("
            SELECT g.id, g.name, g.target_amount, g.target_date, g.note, g.status,
                   g.created_at, g.updated_at,
                   COALESCE(SUM(CASE WHEN a.entry_type = 'deposit' THEN a.amount WHEN a.entry_type = 'withdraw' THEN -a.amount ELSE 0 END), 0) AS current_amount,
                   COUNT(a.id) AS entries_count
            FROM saving_goals g
            LEFT JOIN saving_allocations a ON a.goal_id = g.id
            GROUP BY g.id
            ORDER BY CASE WHEN g.status = 'active' THEN 0 ELSE 1 END ASC, g.id DESC
        ");

        $goals = [];
        $goalIds = [];
        foreach ($stmt->fetchAll() as $row) {
            $target = (int) $row['target_amount'];
            $current = max(0, (int) ($row['current_amount'] ?? 0));
            $pct = $target > 0 ? round(($current / $target) * 100, 1) : 0.0;
            $goal = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'target_amount' => $target,
                'current_amount' => $current,
                'remaining_amount' => max($target - $current, 0),
                'percent' => min(100.0, $pct),
                'target_date' => $row['target_date'] !== null && trim((string) $row['target_date']) !== '' ? (string) $row['target_date'] : null,
                'note' => (string) $row['note'],
                'status' => (string) $row['status'],
                'entries_count' => (int) ($row['entries_count'] ?? 0),
                'allocations' => [],
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
            ];
            $goals[] = $goal;
            $goalIds[] = $goal['id'];
        }

        if ($withAllocations && count($goalIds) > 0) {
            $ph = implode(',', array_fill(0, count($goalIds), '?'));
            $aStmt = $this->pdo->prepare("
                SELECT id, goal_id, entry_type, amount, entry_date, transaction_id, note, created_at
                FROM saving_allocations
                WHERE goal_id IN ({$ph})
                ORDER BY entry_date DESC, id DESC
            ");
            $aStmt->execute($goalIds);
            $byGoal = [];
            foreach ($aStmt->fetchAll() as $aRow) {
                $gid = (int) $aRow['goal_id'];
                $byGoal[$gid][] = [
                    'id' => (int) $aRow['id'],
                    'goal_id' => $gid,
                    'entry_type' => (string) $aRow['entry_type'],
                    'amount' => (int) $aRow['amount'],
                    'entry_date' => (string) $aRow['entry_date'],
                    'transaction_id' => $aRow['transaction_id'] !== null ? (int) $aRow['transaction_id'] : null,
                    'note' => (string) $aRow['note'],
                    'created_at' => (string) $aRow['created_at'],
                ];
            }
            foreach ($goals as &$g) {
                $g['allocations'] = $byGoal[$g['id']] ?? [];
            }
            unset($g);
        }

        return $goals;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getSavingGoalById(int $id): ?array
    {
        foreach ($this->listSavingGoals(true) as $g) {
            if ($g['id'] === $id) {
                return $g;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function createSavingGoal(array $data): ?array
    {
        $targetDate = isset($data['target_date']) && trim((string) $data['target_date']) !== ''
            ? trim((string) $data['target_date'])
            : null;
        $stmt = $this->pdo->prepare("
            INSERT INTO saving_goals (name, target_amount, target_date, note, status)
            VALUES (?, ?, ?, ?, 'active')
        ");
        $stmt->execute([
            trim((string) $data['name']),
            (int) $data['target_amount'],
            $targetDate,
            trim((string) ($data['note'] ?? '')),
        ]);
        return $this->getSavingGoalById((int) $this->pdo->lastInsertId());
    }

    /**
     * @param array<string, mixed> $updates
     * @return array<string, mixed>|null
     */
    public function updateSavingGoal(int $id, array $updates): ?array
    {
        $existing = $this->getSavingGoalById($id);
        if ($existing === null) {
            return null;
        }
        $nextName = array_key_exists('name', $updates) ? trim((string) $updates['name']) : (string) $existing['name'];
        $nextTarget = array_key_exists('target_amount', $updates) ? (int) $updates['target_amount'] : (int) $existing['target_amount'];
        $nextDate = array_key_exists('target_date', $updates)
            ? (trim((string) ($updates['target_date'] ?? '')) !== '' ? trim((string) $updates['target_date']) : null)
            : $existing['target_date'];
        $nextNote = array_key_exists('note', $updates) ? trim((string) $updates['note']) : (string) $existing['note'];
        $nextStatus = array_key_exists('status', $updates) ? (string) $updates['status'] : (string) $existing['status'];

        $stmt = $this->pdo->prepare("
            UPDATE saving_goals
            SET name = ?, target_amount = ?, target_date = ?, note = ?, status = ?, updated_at = datetime('now')
            WHERE id = ?
        ");
        $stmt->execute([$nextName, $nextTarget, $nextDate, $nextNote, $nextStatus, $id]);
        return $this->getSavingGoalById($id);
    }

    public function deleteSavingGoal(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM saving_goals WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{goal: array<string, mixed>|null, error: string|null}
     */
    public function addSavingAllocation(int $goalId, array $data): array
    {
        $goal = $this->getSavingGoalById($goalId);
        if ($goal === null) {
            return ['goal' => null, 'error' => 'not_found'];
        }
        $type = (string) ($data['entry_type'] ?? 'deposit');
        $amount = (int) ($data['amount'] ?? 0);
        if ($type === 'withdraw' && $amount > (int) $goal['current_amount']) {
            return ['goal' => null, 'error' => 'exceeds_balance'];
        }

        $txId = isset($data['transaction_id']) && (int) $data['transaction_id'] > 0 ? (int) $data['transaction_id'] : null;
        $stmt = $this->pdo->prepare('
            INSERT INTO saving_allocations (goal_id, entry_type, amount, entry_date, transaction_id, note)
            VALUES (?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            $goalId,
            $type,
            $amount,
            (string) ($data['entry_date'] ?? date('Y-m-d H:i:s')),
            $txId,
            trim((string) ($data['note'] ?? '')),
        ]);

        $updated = $this->getSavingGoalById($goalId);
        if ($updated !== null) {
            $nextStatus = $updated['current_amount'] >= $updated['target_amount'] ? 'completed' : 'active';
            if ($nextStatus !== $updated['status']) {
                $this->pdo->prepare("UPDATE saving_goals SET status = ?, updated_at = datetime('now') WHERE id = ?")
                    ->execute([$nextStatus, $goalId]);
                $updated = $this->getSavingGoalById($goalId);
            }
        }

        return ['goal' => $updated, 'error' => null];
    }

    public function deleteSavingAllocation(int $allocId): bool
    {
        $sel = $this->pdo->prepare('SELECT goal_id FROM saving_allocations WHERE id = ?');
        $sel->execute([$allocId]);
        $row = $sel->fetch();
        if ($row === false) {
            return false;
        }
        $goalId = (int) $row['goal_id'];

        $del = $this->pdo->prepare('DELETE FROM saving_allocations WHERE id = ?');
        $del->execute([$allocId]);
        if ($del->rowCount() === 0) {
            return false;
        }

        $goal = $this->getSavingGoalById($goalId);
        if ($goal !== null) {
            $nextStatus = $goal['current_amount'] >= $goal['target_amount'] ? 'completed' : 'active';
            $this->pdo->prepare("UPDATE saving_goals SET status = ?, updated_at = datetime('now') WHERE id = ?")
                ->execute([$nextStatus, $goalId]);
        }
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSavingsOverview(string $savingsBankAccountId = ''): array
    {
        $goals = $this->listSavingGoals(true);
        $allocatedTotal = 0;
        $targetTotal = 0;
        foreach ($goals as $g) {
            $allocatedTotal += (int) $g['current_amount'];
            $targetTotal += (int) $g['target_amount'];
        }

        $bankAccount = null;
        $bankTxs = [];
        $bankBalance = 0;
        if ($savingsBankAccountId !== '') {
            $accs = $this->listBankAccounts($savingsBankAccountId);
            if (count($accs) > 0) {
                $bankAccount = $accs[0];
                $bankBalance = (int) ($bankAccount['accumulated'] ?? 0);
            }
            $bankTxs = $this->listTransactions([
                'bankAccountId' => $savingsBankAccountId,
                'includeManual' => false,
                'limit' => 30,
            ]);
            if ($bankBalance === 0 && count($bankTxs) > 0 && $bankTxs[0]['accumulated'] !== null) {
                $bankBalance = (int) $bankTxs[0]['accumulated'];
            }
        }

        $lastSync = $this->getSyncState('last_savings_sync_at');

        return [
            'savings_bank_account_id' => $savingsBankAccountId,
            'savings_bank_configured' => $savingsBankAccountId !== '',
            'bank_account' => $bankAccount,
            'bank_balance' => $bankBalance,
            'allocated_total' => $allocatedTotal,
            'unallocated_balance' => $savingsBankAccountId !== '' ? ($bankBalance - $allocatedTotal) : 0,
            'target_total' => $targetTotal,
            'overall_percent' => $targetTotal > 0 ? min(100.0, round(($allocatedTotal / $targetTotal) * 100, 1)) : 0.0,
            'last_sync_at' => $lastSync['value'] ?? null,
            'goals' => $goals,
            'transactions' => $bankTxs,
        ];
    }

    // =========================================================================
    // PHASE 3B: PAYLATER / BNPL PLANS & INSTALLMENTS
    // =========================================================================

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function createPaylaterPlan(array $data): ?array
    {
        $installments = is_array($data['installments'] ?? null) ? $data['installments'] : [];
        if (count($installments) === 0) {
            return null;
        }

        $allPaid = true;
        foreach ($installments as $inst) {
            if (($inst['status'] ?? 'pending') !== 'paid') {
                $allPaid = false;
                break;
            }
        }

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('
                INSERT INTO paylater_plans (
                    provider, title, total_amount, fee_amount, installments_count,
                    purchase_date, status, raw_ai_json, note
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $stmt->execute([
                trim((string) ($data['provider'] ?? 'Khác')) ?: 'Khác',
                trim((string) $data['title']),
                (int) $data['total_amount'],
                max(0, (int) ($data['fee_amount'] ?? 0)),
                count($installments),
                (string) $data['purchase_date'],
                $allPaid ? 'settled' : 'open',
                (string) ($data['raw_ai_json'] ?? ''),
                trim((string) ($data['note'] ?? '')),
            ]);
            $planId = (int) $this->pdo->lastInsertId();

            $iStmt = $this->pdo->prepare('
                INSERT INTO paylater_installments (plan_id, period_no, due_date, amount, status, paid_at)
                VALUES (?, ?, ?, ?, ?, ?)
            ');
            $period = 1;
            foreach ($installments as $inst) {
                $st = ($inst['status'] ?? 'pending') === 'paid' ? 'paid' : 'pending';
                $iStmt->execute([
                    $planId,
                    isset($inst['period_no']) && (int) $inst['period_no'] > 0 ? (int) $inst['period_no'] : $period,
                    (string) $inst['due_date'],
                    (int) $inst['amount'],
                    $st,
                    $st === 'paid' ? date('Y-m-d H:i:s') : null,
                ]);
                $period++;
            }

            $this->pdo->commit();
            return $this->getPaylaterPlanById($planId);
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, int>}
     */
    public function listPaylaterPlans(string $statusFilter = '', ?string $todayYmd = null): array
    {
        $today = $todayYmd ?? date('Y-m-d');
        $currentYm = substr($today, 0, 7);
        $todayTs = strtotime($today . ' 00:00:00') ?: time();

        $where = ($statusFilter === 'open' || $statusFilter === 'settled') ? 'WHERE status = ?' : '';
        $stmt = $this->pdo->prepare("
            SELECT id, provider, title, total_amount, fee_amount, installments_count,
                   purchase_date, status, note, created_at, updated_at
            FROM paylater_plans
            {$where}
            ORDER BY CASE WHEN status = 'open' THEN 0 ELSE 1 END ASC, id DESC
        ");
        $stmt->execute($where !== '' ? [$statusFilter] : []);
        $plans = $stmt->fetchAll();

        $allInstStmt = $this->pdo->query('
            SELECT id, plan_id, period_no, due_date, amount, status, paid_at, transaction_id
            FROM paylater_installments
            ORDER BY period_no ASC, due_date ASC
        ');
        $instByPlan = [];
        $totalRemaining = 0;
        $dueThisMonth = 0;
        $overdueCount = 0;
        $dueSoonCount = 0;

        foreach ($allInstStmt->fetchAll() as $ir) {
            $pid = (int) $ir['plan_id'];
            $amt = (int) $ir['amount'];
            $st = (string) $ir['status'];
            $due = (string) $ir['due_date'];
            $dueState = 'ok';
            $daysUntil = null;

            if ($st === 'pending') {
                $totalRemaining += $amt;
                if (str_starts_with($due, $currentYm)) {
                    $dueThisMonth += $amt;
                }
                $dueTs = strtotime($due . ' 00:00:00');
                if ($dueTs !== false) {
                    $daysUntil = (int) round(($dueTs - $todayTs) / 86400);
                    if ($daysUntil < 0) {
                        $dueState = 'overdue';
                        $overdueCount++;
                    } elseif ($daysUntil <= 3) {
                        $dueState = 'due_soon';
                        $dueSoonCount++;
                    }
                }
            }

            $instByPlan[$pid][] = [
                'id' => (int) $ir['id'],
                'plan_id' => $pid,
                'period_no' => (int) $ir['period_no'],
                'due_date' => $due,
                'amount' => $amt,
                'status' => $st,
                'due_state' => $dueState,
                'days_until_due' => $daysUntil,
                'paid_at' => $ir['paid_at'] !== null ? (string) $ir['paid_at'] : null,
                'transaction_id' => $ir['transaction_id'] !== null ? (int) $ir['transaction_id'] : null,
            ];
        }

        $items = [];
        $openPlans = 0;
        foreach ($plans as $p) {
            $pid = (int) $p['id'];
            $insts = $instByPlan[$pid] ?? [];
            $paidAmt = 0;
            $remAmt = 0;
            $paidCount = 0;
            foreach ($insts as $in) {
                if ($in['status'] === 'paid') {
                    $paidAmt += $in['amount'];
                    $paidCount++;
                } else {
                    $remAmt += $in['amount'];
                }
            }
            if ((string) $p['status'] === 'open') {
                $openPlans++;
            }
            $items[] = [
                'id' => $pid,
                'provider' => (string) $p['provider'],
                'title' => (string) $p['title'],
                'total_amount' => (int) $p['total_amount'],
                'fee_amount' => (int) $p['fee_amount'],
                'installments_count' => (int) $p['installments_count'],
                'paid_count' => $paidCount,
                'paid_amount' => $paidAmt,
                'remaining_amount' => $remAmt,
                'purchase_date' => (string) $p['purchase_date'],
                'status' => (string) $p['status'],
                'note' => (string) $p['note'],
                'installments' => $insts,
                'created_at' => (string) $p['created_at'],
                'updated_at' => (string) $p['updated_at'],
            ];
        }

        return [
            'items' => $items,
            'summary' => [
                'open_plans' => $openPlans,
                'total_remaining' => $totalRemaining,
                'due_this_month' => $dueThisMonth,
                'overdue_count' => $overdueCount,
                'due_soon_count' => $dueSoonCount,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPaylaterPlanById(int $id): ?array
    {
        $all = $this->listPaylaterPlans('');
        foreach ($all['items'] as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function markPaylaterInstallmentStatus(int $installmentId, string $status, ?string $paidAt = null, ?int $txId = null): ?array
    {
        $sel = $this->pdo->prepare('SELECT plan_id FROM paylater_installments WHERE id = ?');
        $sel->execute([$installmentId]);
        $row = $sel->fetch();
        if ($row === false) {
            return null;
        }
        $planId = (int) $row['plan_id'];
        $nextStatus = $status === 'paid' ? 'paid' : 'pending';
        $nextPaidAt = $nextStatus === 'paid' ? ($paidAt ?? date('Y-m-d H:i:s')) : null;

        $upd = $this->pdo->prepare('UPDATE paylater_installments SET status = ?, paid_at = ?, transaction_id = ? WHERE id = ?');
        $upd->execute([$nextStatus, $nextPaidAt, $nextStatus === 'paid' ? $txId : null, $installmentId]);

        $cntStmt = $this->pdo->prepare("SELECT COUNT(*) AS pending_cnt FROM paylater_installments WHERE plan_id = ? AND status = 'pending'");
        $cntStmt->execute([$planId]);
        $pendingCnt = (int) (($cntStmt->fetch()['pending_cnt'] ?? 0));
        $planStatus = $pendingCnt === 0 ? 'settled' : 'open';
        $this->pdo->prepare("UPDATE paylater_plans SET status = ?, updated_at = datetime('now') WHERE id = ?")
            ->execute([$planStatus, $planId]);

        return $this->getPaylaterPlanById($planId);
    }

    public function deletePaylaterPlan(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM paylater_plans WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listDuePaylaterInstallmentsForReminder(string $todayYmd, int $daysAhead = 3): array
    {
        $ts = strtotime($todayYmd . ' 00:00:00');
        if ($ts === false) {
            return [];
        }
        $cutoff = date('Y-m-d', $ts + max(0, $daysAhead) * 86400);
        $stmt = $this->pdo->prepare("
            SELECT i.id, i.plan_id, i.period_no, i.due_date, i.amount, p.provider, p.title
            FROM paylater_installments i
            INNER JOIN paylater_plans p ON p.id = i.plan_id
            WHERE i.status = 'pending' AND i.due_date <= ?
            ORDER BY i.due_date ASC, i.id ASC
        ");
        $stmt->execute([$cutoff]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $dueTs = strtotime((string) $r['due_date'] . ' 00:00:00') ?: $ts;
            $out[] = [
                'id' => (int) $r['id'],
                'plan_id' => (int) $r['plan_id'],
                'provider' => (string) $r['provider'],
                'title' => (string) $r['title'],
                'period_no' => (int) $r['period_no'],
                'due_date' => (string) $r['due_date'],
                'amount' => (int) $r['amount'],
                'days_until_due' => (int) round(($dueTs - $ts) / 86400),
            ];
        }
        return $out;
    }

    // =========================================================================
    // PHASE 3C: CUSTOM CATEGORIES
    // =========================================================================

    /**
     * @return array<int, string>
     */
    public function listAllCategories(): array
    {
        $cats = self::ALLOWED_CATEGORIES;
        $stmt = $this->pdo->query('SELECT name FROM custom_categories WHERE active = 1 ORDER BY name ASC');
        foreach ($stmt->fetchAll() as $r) {
            $name = trim((string) ($r['name'] ?? ''));
            if ($name !== '' && !in_array($name, $cats, true)) {
                $cats[] = $name;
            }
        }
        return $cats;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listCustomCategories(): array
    {
        $stmt = $this->pdo->query('SELECT id, name, active, created_at FROM custom_categories ORDER BY name ASC');
        $rows = [];
        foreach ($stmt->fetchAll() as $r) {
            $rows[] = [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'active' => (int) $r['active'],
                'created_at' => (string) $r['created_at'],
            ];
        }
        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function addCustomCategory(string $name): ?array
    {
        $clean = trim($name);
        if ($clean === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('INSERT OR IGNORE INTO custom_categories (name, active) VALUES (?, 1)');
        $stmt->execute([$clean]);
        $sel = $this->pdo->prepare('SELECT id, name, active, created_at FROM custom_categories WHERE name = ?');
        $sel->execute([$clean]);
        $row = $sel->fetch();
        return $row === false ? null : [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'active' => (int) $row['active'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    public function deleteCustomCategory(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM custom_categories WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    // =========================================================================
    // PHASE 4: NET WORTH, WEEKLY SUMMARY & CSV EXPORT HELPERS
    // =========================================================================

    public function saveManualBalances(int $mbBalance, int $cashBalance, ?string $anchorAt = null): void
    {
        $ts = ($anchorAt !== null && trim($anchorAt) !== '') ? trim($anchorAt) : date('Y-m-d H:i:s');
        $this->setSyncState('manual_mb_balance', (string) max(0, $mbBalance));
        $this->setSyncState('manual_mb_anchor_at', $ts);
        $this->setSyncState('manual_cash_balance', (string) max(0, $cashBalance));
        $this->setSyncState('manual_balances_updated_at', date('Y-m-d H:i:s'));
    }

    /**
     * Compute real-time MBBank balance from user's manual anchor balance + SePay transactions after anchor timestamp.
     *
     * @return array{anchor_balance: int, anchor_at: string|null, delta: int, tx_count: int, live_balance: int}
     */
    public function computeLiveMbBalance(string $mbBankAccountId = ''): array
    {
        $mbRow = $this->getSyncState('manual_mb_balance');
        $anchorRow = $this->getSyncState('manual_mb_anchor_at');
        $anchorBalance = $mbRow !== null ? max(0, (int) $mbRow['value']) : 0;
        $anchorAt = $anchorRow !== null && trim($anchorRow['value']) !== '' ? trim($anchorRow['value']) : null;

        if ($anchorAt === null) {
            return [
                'anchor_balance' => $anchorBalance,
                'anchor_at' => null,
                'delta' => 0,
                'tx_count' => 0,
                'live_balance' => $anchorBalance,
            ];
        }

        $sql = "
            SELECT
                COALESCE(SUM(CASE WHEN transfer_type = 'in' THEN amount ELSE -amount END), 0) AS delta,
                COUNT(*) AS cnt
            FROM transactions
            WHERE source = 'sepay' AND transaction_date > ?
        ";
        $params = [$anchorAt];
        if ($mbBankAccountId !== '') {
            $sql .= ' AND bank_account_id = ?';
            $params[] = $mbBankAccountId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch() ?: [];
        $delta = (int) ($row['delta'] ?? 0);
        $cnt = (int) ($row['cnt'] ?? 0);

        return [
            'anchor_balance' => $anchorBalance,
            'anchor_at' => $anchorAt,
            'delta' => $delta,
            'tx_count' => $cnt,
            'live_balance' => max(0, $anchorBalance + $delta),
        ];
    }

    /**
     * Backfill and recalculate ending balance (`accumulated`) for all MBBank SePay transactions
     * from the earliest past transaction up to the latest current transaction using the saved
     * manual anchor (`manual_mb_balance` at `manual_mb_anchor_at`).
     *
     * Transactions with `transaction_date <= anchor_at` are walked backward from `anchor_balance`;
     * transactions with `transaction_date > anchor_at` are walked forward from `anchor_balance`.
     * Never touches manual (cash) transactions or excluded bank accounts (e.g. TPBank savings).
     *
     * @return array{updated: int, total_txs: int, anchor_balance: int, anchor_at: string|null, live_balance: int}
     */
    public function recalculateMbRunningBalances(string $mbBankAccountId = '', string $excludeBankAccountId = ''): array
    {
        $mbRow = $this->getSyncState('manual_mb_balance');
        $anchorRow = $this->getSyncState('manual_mb_anchor_at');
        $anchorBalance = $mbRow !== null ? max(0, (int) $mbRow['value']) : 0;
        $anchorAt = $anchorRow !== null && trim($anchorRow['value']) !== '' ? trim($anchorRow['value']) : null;

        if ($anchorAt === null) {
            return [
                'updated' => 0,
                'total_txs' => 0,
                'anchor_balance' => $anchorBalance,
                'anchor_at' => null,
                'live_balance' => $anchorBalance,
            ];
        }

        $sql = "
            SELECT id, transfer_type, amount, transaction_date, accumulated
            FROM transactions
            WHERE source = 'sepay'
        ";
        $params = [];
        if ($mbBankAccountId !== '') {
            $sql .= ' AND bank_account_id = ?';
            $params[] = $mbBankAccountId;
        } elseif ($excludeBankAccountId !== '') {
            $sql .= ' AND bank_account_id != ?';
            $params[] = $excludeBankAccountId;
        }
        $sql .= ' ORDER BY transaction_date ASC, id ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $beforeOrAt = [];
        $after = [];
        foreach ($rows as $row) {
            if ((string) $row['transaction_date'] <= $anchorAt) {
                $beforeOrAt[] = $row;
            } else {
                $after[] = $row;
            }
        }

        /** @var array<int, int> $computed */
        $computed = [];

        // Walk backward from anchor_balance for transactions at or before anchor_at
        $runningBack = $anchorBalance;
        for ($i = count($beforeOrAt) - 1; $i >= 0; $i--) {
            $tx = $beforeOrAt[$i];
            $txId = (int) $tx['id'];
            $computed[$txId] = $runningBack;
            $amt = (int) $tx['amount'];
            if ((string) $tx['transfer_type'] === 'in') {
                $runningBack -= $amt;
            } else {
                $runningBack += $amt;
            }
        }

        // Walk forward from anchor_balance for transactions after anchor_at
        $runningFwd = $anchorBalance;
        foreach ($after as $tx) {
            $amt = (int) $tx['amount'];
            if ((string) $tx['transfer_type'] === 'in') {
                $runningFwd += $amt;
            } else {
                $runningFwd -= $amt;
            }
            $computed[(int) $tx['id']] = $runningFwd;
        }

        $liveBalance = max(0, $runningFwd);
        $updated = 0;

        $this->pdo->beginTransaction();
        try {
            $updStmt = $this->pdo->prepare('UPDATE transactions SET accumulated = ? WHERE id = ?');
            foreach ($rows as $row) {
                $txId = (int) $row['id'];
                if (!array_key_exists($txId, $computed)) {
                    continue;
                }
                $newVal = $computed[$txId];
                $oldVal = $row['accumulated'] === null ? null : (int) $row['accumulated'];
                if ($oldVal !== $newVal) {
                    $updStmt->execute([$newVal, $txId]);
                    $updated += 1;
                }
            }

            if ($mbBankAccountId !== '') {
                $accStmt = $this->pdo->prepare("
                    UPDATE bank_accounts
                    SET accumulated = ?, updated_at = datetime('now')
                    WHERE id = ?
                ");
                $accStmt->execute([$liveBalance, $mbBankAccountId]);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'updated' => $updated,
            'total_txs' => count($rows),
            'anchor_balance' => $anchorBalance,
            'anchor_at' => $anchorAt,
            'live_balance' => $liveBalance,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getNetWorthOverview(string $savingsBankAccountId = '', string $mbBankAccountId = ''): array
    {
        $mbLive = $this->computeLiveMbBalance($mbBankAccountId);
        $cashRow = $this->getSyncState('manual_cash_balance');
        $updRow = $this->getSyncState('manual_balances_updated_at');

        $mbBalance = $mbLive['live_balance'];
        $cashBalance = $cashRow !== null ? max(0, (int) $cashRow['value']) : 0;

        $savings = $this->getSavingsOverview($savingsBankAccountId);
        $tpbankBalance = (int) ($savings['bank_balance'] ?? 0);

        $debts = $this->getDebtSummary();
        $receivable = (int) ($debts['receivable_remaining'] ?? 0);
        $payable = (int) ($debts['payable_remaining'] ?? 0);

        $paylater = $this->listPaylaterPlans('open');
        $paylaterRemaining = (int) ($paylater['summary']['total_remaining'] ?? 0);

        $totalAssets = $mbBalance + $cashBalance + $tpbankBalance + $receivable;
        $totalLiabilities = $payable + $paylaterRemaining;
        $netWorth = $totalAssets - $totalLiabilities;

        $snapStmt = $this->pdo->query('
            SELECT id, snapshot_month, mb_balance, cash_balance, tpbank_balance,
                   receivable_total, payable_total, paylater_total, net_worth, note, updated_at
            FROM networth_snapshots
            ORDER BY snapshot_month ASC
            LIMIT 24
        ');
        $snapshots = [];
        foreach ($snapStmt->fetchAll() as $r) {
            $snapshots[] = [
                'id' => (int) $r['id'],
                'snapshot_month' => (string) $r['snapshot_month'],
                'mb_balance' => (int) $r['mb_balance'],
                'cash_balance' => (int) $r['cash_balance'],
                'tpbank_balance' => (int) $r['tpbank_balance'],
                'receivable_total' => (int) $r['receivable_total'],
                'payable_total' => (int) $r['payable_total'],
                'paylater_total' => (int) $r['paylater_total'],
                'net_worth' => (int) $r['net_worth'],
                'note' => (string) $r['note'],
                'updated_at' => (string) $r['updated_at'],
            ];
        }

        return [
            'mb_balance' => $mbBalance,
            'mb_anchor_balance' => $mbLive['anchor_balance'],
            'mb_anchor_at' => $mbLive['anchor_at'],
            'mb_delta_since_anchor' => $mbLive['delta'],
            'mb_tx_count_since_anchor' => $mbLive['tx_count'],
            'cash_balance' => $cashBalance,
            'manual_updated_at' => $updRow['value'] ?? null,
            'tpbank_balance' => $tpbankBalance,
            'receivable_total' => $receivable,
            'payable_total' => $payable,
            'paylater_total' => $paylaterRemaining,
            'total_assets' => $totalAssets,
            'total_liabilities' => $totalLiabilities,
            'net_worth' => $netWorth,
            'snapshots' => $snapshots,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function saveNetWorthSnapshot(string $yearMonth, string $savingsBankAccountId = '', string $note = '', string $mbBankAccountId = ''): array
    {
        $ov = $this->getNetWorthOverview($savingsBankAccountId, $mbBankAccountId);
        $stmt = $this->pdo->prepare("
            INSERT INTO networth_snapshots (
                snapshot_month, mb_balance, cash_balance, tpbank_balance,
                receivable_total, payable_total, paylater_total, net_worth, note, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, datetime('now'))
            ON CONFLICT(snapshot_month) DO UPDATE SET
                mb_balance = excluded.mb_balance,
                cash_balance = excluded.cash_balance,
                tpbank_balance = excluded.tpbank_balance,
                receivable_total = excluded.receivable_total,
                payable_total = excluded.payable_total,
                paylater_total = excluded.paylater_total,
                net_worth = excluded.net_worth,
                note = excluded.note,
                updated_at = datetime('now')
        ");
        $stmt->execute([
            $yearMonth,
            $ov['mb_balance'],
            $ov['cash_balance'],
            $ov['tpbank_balance'],
            $ov['receivable_total'],
            $ov['payable_total'],
            $ov['paylater_total'],
            $ov['net_worth'],
            trim($note),
        ]);
        return $this->getNetWorthOverview($savingsBankAccountId);
    }

    /**
     * Weekly cashflow summary (last 7 days ending on $todayYmd) for scheduled digest notifications.
     *
     * @return array{from_day: string, to_day: string, total_in: int, total_out: int, net: int, count_out: int}
     */
    public function getWeeklySummary(string $todayYmd, string $bankAccountId = '', bool $includeManual = false): array
    {
        $endTs = strtotime($todayYmd . ' 00:00:00') ?: time();
        $fromDay = date('Y-m-d', $endTs - 6 * 86400);
        $toDay = date('Y-m-d', $endTs);

        $params = [$fromDay, $toDay];
        $bankClause = '';
        if ($bankAccountId !== '') {
            $bankClause = $includeManual
                ? " AND (bank_account_id = ? OR source = 'manual')"
                : ' AND bank_account_id = ?';
            $params[] = $bankAccountId;
        }

        $stmt = $this->pdo->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN transfer_type = 'in' AND exclude_from_stats = 0 THEN amount ELSE 0 END), 0) AS total_in,
                COALESCE(SUM(CASE WHEN transfer_type = 'out' AND exclude_from_stats = 0 THEN amount ELSE 0 END), 0) AS total_out,
                SUM(CASE WHEN transfer_type = 'out' AND exclude_from_stats = 0 THEN 1 ELSE 0 END) AS count_out
            FROM transactions
            WHERE tx_day >= ? AND tx_day <= ?{$bankClause}
        ");
        $stmt->execute($params);
        $row = $stmt->fetch() ?: [];
        $in = (int) ($row['total_in'] ?? 0);
        $out = (int) ($row['total_out'] ?? 0);
        return [
            'from_day' => $fromDay,
            'to_day' => $toDay,
            'total_in' => $in,
            'total_out' => $out,
            'net' => $in - $out,
            'count_out' => (int) ($row['count_out'] ?? 0),
        ];
    }

    /**
     * Find and optionally remove duplicate SePay transactions created before cross-source dedupe
     * (e.g. Webhook numeric ID vs API v2 UUID for the exact same bank transfer).
     * Always keeps the best row (prefers annotated reason/note/tags, then canonical UUID sepay_id).
     *
     * @return array{duplicate_groups: int, duplicates_found: int, deleted: int, dry_run: bool}
     */
    public function deduplicateSepayTransactions(bool $dryRun = true): array
    {
        $rows = $this->pdo->query("
            SELECT id, sepay_id, bank_account_id, transfer_type, amount, transaction_date, tx_day,
                   reference_number, transaction_content, reason, note, tags
            FROM transactions
            WHERE source = 'sepay'
            ORDER BY id ASC
        ")->fetchAll();

        $groups = [];
        foreach ($rows as $r) {
            $ref = trim((string) ($r['reference_number'] ?? ''));
            if ($ref !== '') {
                $key = 'ref|' . $r['bank_account_id'] . '|' . $r['transfer_type'] . '|' . $r['amount'] . '|' . $r['tx_day'] . '|' . $ref;
            } else {
                $key = 'exact|' . $r['bank_account_id'] . '|' . $r['transfer_type'] . '|' . $r['amount'] . '|' . $r['transaction_date'] . '|' . $r['transaction_content'];
            }
            $groups[$key][] = $r;
        }

        $dupGroups = 0;
        $dupFound = 0;
        $deleted = 0;

        $toDeleteIds = [];
        $upgrades = []; // [keepId => uuidSepayId]

        foreach ($groups as $items) {
            if (count($items) <= 1) {
                continue;
            }
            $dupGroups++;
            $dupFound += (count($items) - 1);

            // Pick best row to keep: 1) has non-empty reason, 2) has note/tags, 3) UUID sepay_id, 4) smallest id
            usort($items, static function (array $a, array $b): int {
                $aHasReason = trim((string) ($a['reason'] ?? '')) !== '' ? 1 : 0;
                $bHasReason = trim((string) ($b['reason'] ?? '')) !== '' ? 1 : 0;
                if ($aHasReason !== $bHasReason) {
                    return $bHasReason <=> $aHasReason;
                }
                $aHasMeta = (trim((string) ($a['note'] ?? '')) !== '' || trim((string) ($a['tags'] ?? '')) !== '') ? 1 : 0;
                $bHasMeta = (trim((string) ($b['note'] ?? '')) !== '' || trim((string) ($b['tags'] ?? '')) !== '') ? 1 : 0;
                if ($aHasMeta !== $bHasMeta) {
                    return $bHasMeta <=> $aHasMeta;
                }
                $aIsUuid = preg_match('/^\d+$/', (string) ($a['sepay_id'] ?? '')) !== 1 ? 1 : 0;
                $bIsUuid = preg_match('/^\d+$/', (string) ($b['sepay_id'] ?? '')) !== 1 ? 1 : 0;
                if ($aIsUuid !== $bIsUuid) {
                    return $bIsUuid <=> $aIsUuid;
                }
                return ((int) $a['id']) <=> ((int) $b['id']);
            });

            $keep = $items[0];
            $keepId = (int) $keep['id'];
            $keepSepayId = (string) ($keep['sepay_id'] ?? '');
            $canonicalUuid = preg_match('/^\d+$/', $keepSepayId) !== 1 ? $keepSepayId : '';

            for ($i = 1; $i < count($items); $i++) {
                $dup = $items[$i];
                $dupSepayId = (string) ($dup['sepay_id'] ?? '');
                if ($canonicalUuid === '' && $dupSepayId !== '' && preg_match('/^\d+$/', $dupSepayId) !== 1) {
                    $canonicalUuid = $dupSepayId;
                }
                $toDeleteIds[] = (int) $dup['id'];
            }

            if ($canonicalUuid !== '' && $canonicalUuid !== $keepSepayId) {
                $upgrades[$keepId] = $canonicalUuid;
            }
        }

        if (!$dryRun && count($toDeleteIds) > 0) {
            $this->pdo->beginTransaction();
            try {
                $delStmt = $this->pdo->prepare("DELETE FROM transactions WHERE id = ? AND source = 'sepay'");
                foreach ($toDeleteIds as $did) {
                    $delStmt->execute([$did]);
                    $deleted += $delStmt->rowCount();
                }
                $updStmt = $this->pdo->prepare("UPDATE transactions SET sepay_id = ?, updated_at = datetime('now') WHERE id = ?");
                foreach ($upgrades as $keepId => $uuid) {
                    $updStmt->execute([$uuid, $keepId]);
                }
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }

        return [
            'duplicate_groups' => $dupGroups,
            'duplicates_found' => $dupFound,
            'deleted' => $deleted,
            'dry_run' => $dryRun,
        ];
    }

    /**
     * Update cached balance for a bank account when a SePay webhook arrives with accumulated > 0.
     */
    public function updateBankAccountAccumulated(string $accountId, int $accumulated, string $txDate): void
    {
        if ($accountId === '' || $accumulated <= 0) {
            return;
        }
        $stmt = $this->pdo->prepare("
            UPDATE bank_accounts
            SET accumulated = ?, last_transaction = ?, updated_at = datetime('now')
            WHERE id = ?
        ");
        $stmt->execute([$accumulated, $txDate, $accountId]);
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
        $row['tags'] = isset($row['tags']) ? (string) $row['tags'] : '';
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
