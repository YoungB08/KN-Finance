<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/config.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/sepay_client.php';
require_once __DIR__ . '/lib/onesignal_client.php';
require_once __DIR__ . '/lib/ai_client.php';

/**
 * Build an Excel-friendly UTF-8 BOM CSV string from transaction rows.
 *
 * @param array<int, array<string, mixed>> $items
 */
function buildTransactionsCsv(array $items): string
{
    $fp = fopen('php://temp', 'r+');
    if ($fp === false) {
        return '';
    }
    // UTF-8 BOM so Microsoft Excel renders Vietnamese diacritics cleanly
    fwrite($fp, "\xEF\xBB\xBF");
    fputcsv($fp, [
        'ID',
        'Ngày giờ',
        'Loại',
        'Số tiền (VNĐ)',
        'Danh mục',
        'Lý do',
        'Thẻ #tag',
        'Ghi chú',
        'Nguồn',
        'Ngân hàng',
        'Nội dung CK',
        'Không tính thu/chi',
    ]);
    foreach ($items as $tx) {
        fputcsv($fp, [
            $tx['id'] ?? '',
            $tx['transaction_date'] ?? '',
            ($tx['transfer_type'] ?? 'out') === 'in' ? 'Tiền vào' : 'Tiền ra',
            $tx['amount'] ?? 0,
            $tx['category'] ?? '',
            $tx['reason'] ?? '',
            $tx['tags'] ?? '',
            $tx['note'] ?? '',
            ($tx['source'] ?? '') === 'sepay' ? 'SePay' : 'Thủ công',
            trim(($tx['bank_brand_name'] ?? '') . (!empty($tx['account_last4']) ? ' ••••' . $tx['account_last4'] : '')),
            $tx['transaction_content'] ?? '',
            !empty($tx['exclude_from_stats']) ? 'Có' : 'Không',
        ]);
    }
    rewind($fp);
    $csv = stream_get_contents($fp);
    fclose($fp);
    return is_string($csv) ? $csv : '';
}

/**
 * Core API dispatcher — separated from SAPI output so automated CLI tests can call it directly.
 *
 * @param array<string, mixed> $config
 * @param array<string, mixed> $query
 * @param array<string, mixed> $body
 * @param array<string, string> $requestHeaders
 * @return array{status: int, data: array<string, mixed>}
 */
function handleApiRequest(
    string $method,
    string $route,
    array $query,
    array $body,
    array $config,
    FinanceDb $db,
    SepayClient $sepayClient,
    ?int $nowTimestamp = null,
    ?OneSignalClient $oneSignalClient = null,
    ?AiClient $aiClient = null,
    array $requestHeaders = [],
    string $rawBody = ''
): array {
    $method = strtoupper($method);
    $route = '/' . ltrim(trim($route), '/');
    $route = rtrim($route, '/') ?: '/';
    $nowTs = $nowTimestamp ?? time();
    $lockedBankId = trim((string) ($config['default_bank_account_id'] ?? ''));

    $monthRe = '/^\d{4}-(0[1-9]|1[0-2])$/';
    $dayRe = '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/';
    $datetimeRe = '/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/';

    $formatNow = static function () use ($nowTs): string {
        return date('Y-m-d H:i:s', $nowTs);
    };

    $normalizeDateTime = static function ($input) use ($datetimeRe, $formatNow): ?string {
        $raw = str_replace('T', ' ', trim((string) ($input ?? '')));
        if ($raw === '') {
            return $formatNow();
        }
        if (preg_match($datetimeRe, $raw) !== 1) {
            return null;
        }
        if (strlen($raw) === 10) {
            return $raw . ' 12:00:00';
        }
        if (strlen($raw) === 16) {
            return $raw . ':00';
        }
        return $raw;
    };

    $normalizeSyncBound = static function ($input, string $bound) use ($datetimeRe): ?string {
        $raw = str_replace('T', ' ', trim((string) ($input ?? '')));
        if ($raw === '') {
            return '';
        }
        if (preg_match($datetimeRe, $raw) !== 1) {
            return null;
        }
        if (strlen($raw) === 10) {
            return $bound === 'end' ? $raw . ' 23:59:59' : $raw . ' 00:00:00';
        }
        if (strlen($raw) === 16) {
            return $raw . ':00';
        }
        return $raw;
    };

    $parsePositiveIntVnd = static function ($value): ?int {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_float($value)) {
            return null; // Reject floats explicitly
        }
        if (is_string($value)) {
            $cleaned = preg_replace('/[.,\s₫đ]/u', '', $value);
            if ($cleaned === null || preg_match('/^\d+$/', $cleaned) !== 1) {
                return null;
            }
            $intVal = (int) $cleaned;
            return $intVal > 0 ? $intVal : null;
        }
        return null;
    };

    $sanitizeCategory = static function ($value, string $transferType) use ($db): string {
        $clean = trim((string) ($value ?? ''));
        $allowed = $db->listAllCategories();
        if (in_array($clean, $allowed, true)) {
            return $clean;
        }
        return $transferType === 'in' ? 'Thu nhập' : 'Khác';
    };

    try {
        // GET /health
        if ($method === 'GET' && $route === '/health') {
            $lastSync = $db->getSyncState('last_sync_at');
            return [
                'status' => 200,
                'data' => [
                    'status' => 'ok',
                    'sepay_env' => $config['sepay_env'],
                    'sepay_configured' => $config['has_sepay_api_key'],
                    'default_bank_account_id' => $lockedBankId,
                    'savings_bank_account_id' => trim((string) ($config['savings_bank_account_id'] ?? '')),
                    'savings_bank_configured' => trim((string) ($config['savings_bank_account_id'] ?? '')) !== '',
                    'single_account_mode' => $lockedBankId !== '',
                    'auto_sync_on_reload' => (bool) ($config['auto_sync_on_reload'] ?? true),
                    'auto_sync_cooldown_seconds' => (int) ($config['auto_sync_cooldown_seconds'] ?? 3),
                    'auto_sync_days' => (int) ($config['auto_sync_days'] ?? 30),
                    'onesignal_app_id' => (string) ($config['onesignal_app_id'] ?? ''),
                    'onesignal_configured' => !empty($config['has_onesignal_config']),
                    'remind_interval_minutes' => (int) ($config['remind_interval_minutes'] ?? 60),
                    'last_sync_at' => $lastSync['value'] ?? null,
                    'categories' => $db->listAllCategories(),
                ],
            ];
        }

        // GET /calendar
        if ($method === 'GET' && $route === '/calendar') {
            $month = trim((string) ($query['month'] ?? date('Y-m', $nowTs)));
            if (preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tham số month phải có định dạng YYYY-MM.']];
            }
            $bankAccountId = $lockedBankId !== '' ? $lockedBankId : trim((string) ($query['bank_account_id'] ?? ''));
            $summary = $db->getMonthSummary($month, $bankAccountId, $lockedBankId !== '');
            return ['status' => 200, 'data' => $summary];
        }

        // GET /transactions
        if ($method === 'GET' && $route === '/transactions') {
            $month = trim((string) ($query['month'] ?? ''));
            $day = trim((string) ($query['day'] ?? ''));
            $bankAccountId = $lockedBankId !== '' ? $lockedBankId : trim((string) ($query['bank_account_id'] ?? ''));
            $transferType = trim((string) ($query['transfer_type'] ?? ''));
            $unannotatedRaw = (string) ($query['unannotated'] ?? '');
            $onlyUnannotated = $unannotatedRaw === '1' || strtolower($unannotatedRaw) === 'true';
            $q = trim((string) ($query['q'] ?? ''));

            if ($month !== '' && preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tham số month phải có định dạng YYYY-MM.']];
            }
            if ($day !== '' && preg_match($dayRe, $day) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tham số day phải có định dạng YYYY-MM-DD.']];
            }
            if ($transferType !== '' && $transferType !== 'in' && $transferType !== 'out') {
                return ['status' => 400, 'data' => ['error' => 'Tham số transfer_type chỉ nhận "in" hoặc "out".']];
            }

            $items = $db->listTransactions([
                'month' => $month,
                'day' => $day,
                'bankAccountId' => $bankAccountId,
                'includeManual' => $lockedBankId !== '',
                'transferType' => $transferType,
                'onlyUnannotated' => $onlyUnannotated,
                'q' => $q,
            ]);

            return ['status' => 200, 'data' => ['items' => $items, 'total' => count($items)]];
        }

        // POST /transactions
        if ($method === 'POST' && $route === '/transactions') {
            $transferType = strtolower(trim((string) ($body['transfer_type'] ?? '')));
            if ($transferType !== 'in' && $transferType !== 'out') {
                return ['status' => 400, 'data' => ['error' => 'Loại giao dịch phải là "in" (tiền vào) hoặc "out" (tiền ra).']];
            }

            $amount = $parsePositiveIntVnd($body['amount'] ?? null);
            if ($amount === null) {
                return ['status' => 400, 'data' => ['error' => 'Số tiền phải là số nguyên dương (VNĐ).']];
            }

            $reason = trim((string) ($body['reason'] ?? ''));
            if ($reason === '' || mb_strlen($reason, 'UTF-8') > 240) {
                return ['status' => 400, 'data' => ['error' => 'Vui lòng nhập lý do chi tiêu / nguồn thu (tối đa 240 ký tự).']];
            }

            $transactionDate = $normalizeDateTime($body['transaction_date'] ?? '');
            if ($transactionDate === null) {
                return ['status' => 400, 'data' => ['error' => 'Thời gian giao dịch không hợp lệ (YYYY-MM-DD HH:mm:ss).']];
            }

            $created = $db->createManualTransaction([
                'transfer_type' => $transferType,
                'amount' => $amount,
                'transaction_date' => $transactionDate,
                'reason' => $reason,
                'category' => $sanitizeCategory($body['category'] ?? '', $transferType),
                'note' => mb_substr(trim((string) ($body['note'] ?? '')), 0, 500, 'UTF-8'),
                'transaction_content' => mb_substr(trim((string) ($body['transaction_content'] ?? '')), 0, 500, 'UTF-8'),
                'bank_brand_name' => mb_substr(trim((string) ($body['bank_brand_name'] ?? 'Tiền mặt')) ?: 'Tiền mặt', 0, 40, 'UTF-8'),
                'exclude_from_stats' => !empty($body['exclude_from_stats']) ? 1 : 0,
                'tags' => mb_substr(trim((string) ($body['tags'] ?? '')), 0, 160, 'UTF-8'),
            ]);

            return ['status' => 201, 'data' => ['item' => $created]];
        }

        // PATCH/PUT or DELETE /transactions/{id}
        if (preg_match('#^/transactions/(\d+)$#', $route, $m) === 1) {
            $id = (int) $m[1];
            if ($id <= 0) {
                return ['status' => 400, 'data' => ['error' => 'Mã giao dịch không hợp lệ.']];
            }

            if ($method === 'PATCH' || $method === 'PUT') {
                $existing = $db->getTransactionById($id);
                if ($existing === null) {
                    return ['status' => 404, 'data' => ['error' => 'Không tìm thấy giao dịch.']];
                }

                $updates = [];
                if (array_key_exists('reason', $body)) {
                    $reason = trim((string) $body['reason']);
                    if (mb_strlen($reason, 'UTF-8') > 240) {
                        return ['status' => 400, 'data' => ['error' => 'Lý do chi tiêu tối đa 240 ký tự.']];
                    }
                    $updates['reason'] = $reason;
                }

                if (array_key_exists('category', $body)) {
                    $updates['category'] = $sanitizeCategory($body['category'], (string) $existing['transfer_type']);
                }

                if (array_key_exists('note', $body)) {
                    $updates['note'] = mb_substr(trim((string) $body['note']), 0, 500, 'UTF-8');
                }

                if (array_key_exists('exclude_from_stats', $body)) {
                    $updates['exclude_from_stats'] = !empty($body['exclude_from_stats']) ? 1 : 0;
                }
                if (array_key_exists('tags', $body)) {
                    $updates['tags'] = mb_substr(trim((string) $body['tags']), 0, 160, 'UTF-8');
                }

                if ($existing['source'] === 'manual') {
                    if (array_key_exists('transfer_type', $body)) {
                        $nextType = strtolower(trim((string) $body['transfer_type']));
                        if ($nextType !== 'in' && $nextType !== 'out') {
                            return ['status' => 400, 'data' => ['error' => 'Loại giao dịch không hợp lệ.']];
                        }
                        $updates['transfer_type'] = $nextType;
                    }
                    if (array_key_exists('amount', $body)) {
                        $amount = $parsePositiveIntVnd($body['amount']);
                        if ($amount === null) {
                            return ['status' => 400, 'data' => ['error' => 'Số tiền phải là số nguyên dương (VNĐ).']];
                        }
                        $updates['amount'] = $amount;
                    }
                    if (array_key_exists('transaction_date', $body)) {
                        $dt = $normalizeDateTime($body['transaction_date']);
                        if ($dt === null) {
                            return ['status' => 400, 'data' => ['error' => 'Thời gian giao dịch không hợp lệ.']];
                        }
                        $updates['transaction_date'] = $dt;
                    }
                    if (array_key_exists('transaction_content', $body)) {
                        $updates['transaction_content'] = mb_substr(trim((string) $body['transaction_content']), 0, 500, 'UTF-8');
                    }
                    if (array_key_exists('bank_brand_name', $body)) {
                        $updates['bank_brand_name'] = mb_substr(trim((string) $body['bank_brand_name']) ?: 'Tiền mặt', 0, 40, 'UTF-8');
                    }
                }

                $updated = $db->updateTransaction($id, $updates);
                return ['status' => 200, 'data' => ['item' => $updated]];
            }

            if ($method === 'DELETE') {
                $res = $db->deleteTransaction($id);
                if ($res['reason'] === 'not_found') {
                    return ['status' => 404, 'data' => ['error' => 'Không tìm thấy giao dịch.']];
                }
                if ($res['reason'] === 'sepay_protected') {
                    return [
                        'status' => 409,
                        'data' => [
                            'error' => 'Giao dịch đồng bộ từ ngân hàng (SePay) không thể xóa để giữ đối soát chính xác. Bạn chỉ có thể sửa lý do/danh mục.',
                        ],
                    ];
                }
                return ['status' => 200, 'data' => ['deleted' => true]];
            }
        }

        // GET /sepay/accounts
        if ($method === 'GET' && $route === '/sepay/accounts') {
            $refreshRaw = (string) ($query['refresh'] ?? '');
            $shouldRefresh = $refreshRaw === '1' || strtolower($refreshRaw) === 'true';
            if ($shouldRefresh) {
                $freshAccounts = $sepayClient->fetchBankAccounts();
                $filtered = $lockedBankId !== ''
                    ? array_values(array_filter($freshAccounts, static fn (array $a): bool => ($a['id'] ?? '') === $lockedBankId))
                    : $freshAccounts;
                $db->upsertBankAccounts($filtered);
            }
            $accounts = $db->listBankAccounts($lockedBankId);
            return ['status' => 200, 'data' => ['accounts' => $accounts]];
        }

        // POST /sepay/sync
        if ($method === 'POST' && $route === '/sepay/sync') {
            $isAuto = !empty($body['auto']);
            $cooldown = (int) ($config['auto_sync_cooldown_seconds'] ?? 3);

            // Protect SePay 3 req/s rate limit when user reloads rapidly
            if ($isAuto && $cooldown > 0) {
                $lastAutoRow = $db->getSyncState('last_auto_sync_ts');
                $lastAutoTs = $lastAutoRow !== null ? (int) $lastAutoRow['value'] : 0;
                $elapsed = $nowTs - $lastAutoTs;
                if ($lastAutoTs > 0 && $elapsed >= 0 && $elapsed < $cooldown) {
                    $lastSyncAt = $db->getSyncState('last_sync_at');
                    return [
                        'status' => 200,
                        'data' => [
                            'skipped_cooldown' => true,
                            'retry_in_seconds' => $cooldown - $elapsed,
                            'synced_at' => $lastSyncAt['value'] ?? null,
                            'fetched' => 0,
                            'inserted' => 0,
                            'skipped' => 0,
                            'pages_fetched' => 0,
                            'truncated' => false,
                            'latest_tx_day' => null,
                        ],
                    ];
                }
            }

            $dateFrom = $normalizeSyncBound($body['date_from'] ?? '', 'start');
            $dateTo = $normalizeSyncBound($body['date_to'] ?? '', 'end');
            if ($dateFrom === null || $dateTo === null) {
                return ['status' => 400, 'data' => ['error' => 'Khoảng ngày đồng bộ không hợp lệ (YYYY-MM-DD).']];
            }

            $bankAccountId = $lockedBankId !== '' ? $lockedBankId : trim((string) ($body['bank_account_id'] ?? ''));
            $transferType = strtolower(trim((string) ($body['transfer_type'] ?? '')));
            if ($transferType !== '' && $transferType !== 'in' && $transferType !== 'out') {
                return ['status' => 400, 'data' => ['error' => 'transfer_type phải là "in", "out" hoặc để trống.']];
            }

            $accountsCount = 0;
            // On fast auto-sync, only fetch bank accounts if not yet cached in DB (saves an extra round-trip)
            $shouldRefreshAccounts = !$isAuto || count($db->listBankAccounts($lockedBankId)) === 0;
            if ($shouldRefreshAccounts) {
                try {
                    $accounts = $sepayClient->fetchBankAccounts();
                    $filtered = $lockedBankId !== ''
                        ? array_values(array_filter($accounts, static fn (array $a): bool => ($a['id'] ?? '') === $lockedBankId))
                        : $accounts;
                    $db->upsertBankAccounts($filtered);
                    $accountsCount = count($filtered);
                } catch (SepayClientException $accErr) {
                    if (in_array($accErr->getErrorCode(), ['MISSING_API_KEY', 'SEPAY_UNAUTHORIZED'], true)) {
                        throw $accErr;
                    }
                }
            }

            // On auto-sync without explicit dates, pull page 1 (newest 50 txs) in 1 single fast request
            $result = $sepayClient->fetchTransactions([
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'bank_account_id' => $bankAccountId,
                'transfer_type' => $transferType,
                'per_page' => $isAuto ? 50 : 100,
                'max_pages' => $isAuto ? 1 : 15,
            ]);

            $insertRes = $db->insertSepayTransactions($result['transactions']);
            $savingsBankId = trim((string) ($config['savings_bank_account_id'] ?? ''));
            $db->recalculateMbRunningBalances($lockedBankId, $savingsBankId);
            $latestTxDay = null;
            foreach ($result['transactions'] as $txRow) {
                $dayVal = (string) ($txRow['tx_day'] ?? '');
                if ($dayVal !== '' && ($latestTxDay === null || $dayVal > $latestTxDay)) {
                    $latestTxDay = $dayVal;
                }
            }

            $syncedAt = $formatNow();
            $db->setSyncState('last_sync_at', $syncedAt);
            if ($isAuto) {
                $db->setSyncState('last_auto_sync_ts', (string) $nowTs);
            }

            $notified = false;
            if ($insertRes['inserted'] > 0) {
                $osClient = $oneSignalClient ?? new OneSignalClient(
                    (string) ($config['onesignal_app_id'] ?? ''),
                    (string) ($config['onesignal_rest_api_key'] ?? '')
                );
                if ($osClient->isConfigured()) {
                    $unannotated = $db->countUnannotatedTransactions($lockedBankId, $lockedBankId !== '');
                    $appPublicUrl = trim((string) ($config['app_public_url'] ?? ''));
                    $targetUrl = $appPublicUrl !== '' ? $appPublicUrl . '/?filter=unannotated' : '';
                    $payload = OneSignalClient::buildNewTxNotification($insertRes['inserted_rows'], $unannotated);
                    try {
                        $pushRes = $osClient->sendPush($payload['title'], $payload['message'], $targetUrl);
                        $notified = true;
                        $db->setSyncState('last_remind_ts', (string) $nowTs);
                        $db->logNotification([
                            'kind' => 'sync_new_tx',
                            'title' => $payload['title'],
                            'message' => $payload['message'],
                            'target_url' => $targetUrl,
                            'status' => 'sent',
                            'provider_id' => (string) ($pushRes['id'] ?? ''),
                            'created_at' => $syncedAt,
                        ]);
                    } catch (OneSignalException $pushErr) {
                        $db->logNotification([
                            'kind' => 'sync_new_tx',
                            'title' => $payload['title'],
                            'message' => $payload['message'],
                            'target_url' => $targetUrl,
                            'status' => 'failed',
                            'error_text' => $pushErr->getMessage(),
                            'created_at' => $syncedAt,
                        ]);
                    }
                }
            }

            return [
                'status' => 200,
                'data' => [
                    'skipped_cooldown' => false,
                    'auto' => $isAuto,
                    'synced_at' => $syncedAt,
                    'sepay_env' => $config['sepay_env'],
                    'accounts_refreshed' => $accountsCount,
                    'fetched' => count($result['transactions']),
                    'inserted' => $insertRes['inserted'],
                    'skipped' => $insertRes['skipped'],
                    'pages_fetched' => $result['pages_fetched'],
                    'truncated' => $result['truncated'],
                    'latest_tx_day' => $latestTxDay,
                    'notified' => $notified,
                ],
            ];
        }

        // GET /notifications/logs — status summary + recent sent notifications for notify-test.php
        if ($method === 'GET' && $route === '/notifications/logs') {
            $unannotated = $db->countUnannotatedTransactions($lockedBankId, $lockedBankId !== '');
            $lastRemindRow = $db->getSyncState('last_remind_ts');
            $lastRemindTs = $lastRemindRow !== null ? (int) $lastRemindRow['value'] : 0;
            $lastSync = $db->getSyncState('last_sync_at');

            return [
                'status' => 200,
                'data' => [
                    'onesignal_configured' => !empty($config['has_onesignal_config']),
                    'onesignal_app_id' => (string) ($config['onesignal_app_id'] ?? ''),
                    'sepay_configured' => !empty($config['has_sepay_api_key']),
                    'app_public_url' => (string) ($config['app_public_url'] ?? ''),
                    'remind_interval_minutes' => (int) ($config['remind_interval_minutes'] ?? 60),
                    'unannotated_count' => $unannotated,
                    'last_sync_at' => $lastSync['value'] ?? null,
                    'last_remind_at' => $lastRemindTs > 0 ? date('Y-m-d H:i:s', $lastRemindTs) : null,
                    'logs' => $db->listNotificationLogs(30),
                ],
            ];
        }

        // POST /notifications/send — send custom or preset push notification + record audit log
        if ($method === 'POST' && $route === '/notifications/send') {
            $osClient = $oneSignalClient ?? new OneSignalClient(
                (string) ($config['onesignal_app_id'] ?? ''),
                (string) ($config['onesignal_rest_api_key'] ?? '')
            );
            $unannotated = $db->countUnannotatedTransactions($lockedBankId, $lockedBankId !== '');
            $appPublicUrl = trim((string) ($config['app_public_url'] ?? ''));
            $defaultUnannotatedUrl = $appPublicUrl !== '' ? $appPublicUrl . '/?filter=unannotated' : '';

            $mode = strtolower(trim((string) ($body['mode'] ?? 'custom')));
            $kind = 'custom';
            $title = '';
            $message = '';
            $targetUrl = '';

            if ($mode === 'preset') {
                $preset = strtolower(trim((string) ($body['preset'] ?? '')));
                $displayCount = max($unannotated, 1);

                switch ($preset) {
                    case 'new_tx':
                        $kind = 'preset_new_tx';
                        $title = 'KN Finance';
                        $message = "Có {$displayCount} giao dịch chưa được phân loại (+1 giao dịch mới). Chạm để ghi lý do!";
                        $targetUrl = $defaultUnannotatedUrl;
                        break;

                    case 'hourly_reminder':
                        $kind = 'preset_hourly_reminder';
                        $title = 'KN Finance — Nhắc phân loại';
                        $message = "Có {$displayCount} giao dịch chưa được phân loại. Chạm để ghi lý do kẻo quên nhé!";
                        $targetUrl = $defaultUnannotatedUrl;
                        break;

                    case 'income':
                        $kind = 'preset_income';
                        $title = 'KN Finance · +500.000 ₫';
                        $message = 'Biến động tiền vào MBBank. Chạm để xem lịch dòng tiền và ghi chú nguồn thu!';
                        $targetUrl = $appPublicUrl !== '' ? $appPublicUrl . '/' : '';
                        break;

                    case 'expense':
                        $kind = 'preset_expense';
                        $title = 'KN Finance · -85.000 ₫';
                        $message = 'Bạn vừa chi 85.000 ₫ từ MBBank. Chạm để ghi lý do chi tiêu ngay!';
                        $targetUrl = $defaultUnannotatedUrl;
                        break;

                    case 'connection_test':
                        $kind = 'preset_connection_test';
                        $title = 'KN Finance — Test kết nối';
                        $message = 'Thông báo đẩy trên iPhone đã hoạt động ổn định!';
                        $targetUrl = $appPublicUrl !== '' ? $appPublicUrl . '/' : '';
                        break;

                    default:
                        return ['status' => 400, 'data' => ['error' => 'Mẫu thông báo (preset) không hợp lệ.']];
                }
            } else {
                $kind = 'custom';
                $title = trim((string) ($body['title'] ?? ''));
                $message = trim((string) ($body['message'] ?? ''));
                $targetUrl = trim((string) ($body['url'] ?? ''));

                if ($title === '' || mb_strlen($title, 'UTF-8') > 120) {
                    return ['status' => 400, 'data' => ['error' => 'Vui lòng nhập tiêu đề thông báo (1–120 ký tự).']];
                }
                if ($message === '' || mb_strlen($message, 'UTF-8') > 500) {
                    return ['status' => 400, 'data' => ['error' => 'Vui lòng nhập nội dung thông báo (1–500 ký tự).']];
                }
                if ($targetUrl !== '' && preg_match('#^https?://#i', $targetUrl) !== 1) {
                    return ['status' => 400, 'data' => ['error' => 'Đường dẫn mở khi bấm thông báo phải bắt đầu bằng http:// hoặc https:// (hoặc để trống).']];
                }
            }

            try {
                $res = $osClient->sendPush($title, $message, $targetUrl);
                $providerId = (string) ($res['id'] ?? '');
                $db->logNotification([
                    'kind' => $kind,
                    'title' => $title,
                    'message' => $message,
                    'target_url' => $targetUrl,
                    'status' => 'sent',
                    'provider_id' => $providerId,
                    'created_at' => $formatNow(),
                ]);

                return [
                    'status' => 200,
                    'data' => [
                        'sent' => true,
                        'kind' => $kind,
                        'title' => $title,
                        'message' => $message,
                        'target_url' => $targetUrl,
                        'provider_id' => $providerId,
                    ],
                ];
            } catch (OneSignalException $pushErr) {
                $db->logNotification([
                    'kind' => $kind,
                    'title' => $title,
                    'message' => $message,
                    'target_url' => $targetUrl,
                    'status' => 'failed',
                    'error_text' => $pushErr->getMessage(),
                    'created_at' => $formatNow(),
                ]);
                throw $pushErr;
            }
        }

        // POST /notifications/test — send a test push to verify iPhone PWA notification setup
        if ($method === 'POST' && $route === '/notifications/test') {
            $osClient = $oneSignalClient ?? new OneSignalClient(
                (string) ($config['onesignal_app_id'] ?? ''),
                (string) ($config['onesignal_rest_api_key'] ?? '')
            );
            $unannotated = $db->countUnannotatedTransactions($lockedBankId, $lockedBankId !== '');
            $appPublicUrl = trim((string) ($config['app_public_url'] ?? ''));
            $targetUrl = $appPublicUrl !== '' ? $appPublicUrl . '/?filter=unannotated' : '';
            $msg = $unannotated > 0
                ? "Có {$unannotated} giao dịch chưa được phân loại. Chạm để ghi lý do!"
                : 'Thông báo KN Finance đã kết nối thành công! Khi có giao dịch mới chưa phân loại, app sẽ nhắc bạn.';

            $res = $osClient->sendPush('KN Finance', $msg, $targetUrl);
            $db->logNotification([
                'kind' => 'quick_test',
                'title' => 'KN Finance',
                'message' => $msg,
                'target_url' => $targetUrl,
                'status' => 'sent',
                'provider_id' => (string) ($res['id'] ?? ''),
                'created_at' => $formatNow(),
            ]);

            return [
                'status' => 200,
                'data' => [
                    'sent' => true,
                    'unannotated' => $unannotated,
                    'message' => $msg,
                ],
            ];
        }

        // GET /rules — list auto-categorization rules
        if ($method === 'GET' && $route === '/rules') {
            $items = $db->listCategoryRules(false);
            return ['status' => 200, 'data' => ['items' => $items, 'total' => count($items)]];
        }

        // POST /rules — create auto-categorization rule
        if ($method === 'POST' && $route === '/rules') {
            $keyword = trim((string) ($body['keyword'] ?? ''));
            if ($keyword === '' || mb_strlen($keyword, 'UTF-8') > 160) {
                return ['status' => 400, 'data' => ['error' => 'Từ khóa quy tắc phải từ 1–160 ký tự (có thể ngăn nhiều từ khóa bằng dấu |).']];
            }

            $transferType = strtolower(trim((string) ($body['transfer_type'] ?? 'all')));
            if (!in_array($transferType, ['all', 'in', 'out'], true)) {
                return ['status' => 400, 'data' => ['error' => 'Chiều áp dụng chỉ nhận "all", "in" hoặc "out".']];
            }

            $category = $sanitizeCategory($body['category'] ?? '', $transferType === 'in' ? 'in' : 'out');
            $defaultReason = mb_substr(trim((string) ($body['default_reason'] ?? '')), 0, 240, 'UTF-8');
            $excludeFromStats = !empty($body['exclude_from_stats']) ? 1 : 0;
            $priority = isset($body['priority']) ? max(1, min(9999, (int) $body['priority'])) : 100;
            $active = array_key_exists('active', $body) ? (!empty($body['active']) ? 1 : 0) : 1;

            $created = $db->createCategoryRule([
                'keyword' => $keyword,
                'transfer_type' => $transferType,
                'category' => $category,
                'default_reason' => $defaultReason,
                'exclude_from_stats' => $excludeFromStats,
                'priority' => $priority,
                'active' => $active,
            ]);

            return ['status' => 201, 'data' => ['item' => $created]];
        }

        // POST /rules/apply — apply active rules to existing unannotated transactions
        if ($method === 'POST' && $route === '/rules/apply') {
            $dryRun = !empty($body['dry_run']);
            $bankAccountId = $lockedBankId !== '' ? $lockedBankId : trim((string) ($body['bank_account_id'] ?? ''));
            $res = $db->applyCategoryRulesToExisting($dryRun, $bankAccountId, $lockedBankId !== '');
            return ['status' => 200, 'data' => $res];
        }

        // PATCH/PUT/DELETE /rules/{id}
        if (preg_match('#^/rules/(\d+)$#', $route, $m) === 1) {
            $ruleId = (int) $m[1];
            if ($ruleId <= 0) {
                return ['status' => 400, 'data' => ['error' => 'Mã quy tắc không hợp lệ.']];
            }

            if ($method === 'PATCH' || $method === 'PUT') {
                $existing = $db->getCategoryRuleById($ruleId);
                if ($existing === null) {
                    return ['status' => 404, 'data' => ['error' => 'Không tìm thấy quy tắc.']];
                }

                $updates = [];
                if (array_key_exists('keyword', $body)) {
                    $kw = trim((string) $body['keyword']);
                    if ($kw === '' || mb_strlen($kw, 'UTF-8') > 160) {
                        return ['status' => 400, 'data' => ['error' => 'Từ khóa quy tắc phải từ 1–160 ký tự.']];
                    }
                    $updates['keyword'] = $kw;
                }
                if (array_key_exists('transfer_type', $body)) {
                    $tt = strtolower(trim((string) $body['transfer_type']));
                    if (!in_array($tt, ['all', 'in', 'out'], true)) {
                        return ['status' => 400, 'data' => ['error' => 'Chiều áp dụng chỉ nhận "all", "in" hoặc "out".']];
                    }
                    $updates['transfer_type'] = $tt;
                }
                if (array_key_exists('category', $body)) {
                    $targetType = (string) ($updates['transfer_type'] ?? $existing['transfer_type']);
                    $updates['category'] = $sanitizeCategory($body['category'], $targetType === 'in' ? 'in' : 'out');
                }
                if (array_key_exists('default_reason', $body)) {
                    $updates['default_reason'] = mb_substr(trim((string) $body['default_reason']), 0, 240, 'UTF-8');
                }
                if (array_key_exists('exclude_from_stats', $body)) {
                    $updates['exclude_from_stats'] = !empty($body['exclude_from_stats']) ? 1 : 0;
                }
                if (array_key_exists('tags', $body)) {
                    $updates['tags'] = mb_substr(trim((string) $body['tags']), 0, 160, 'UTF-8');
                }
                if (array_key_exists('priority', $body)) {
                    $updates['priority'] = max(1, min(9999, (int) $body['priority']));
                }
                if (array_key_exists('active', $body)) {
                    $updates['active'] = !empty($body['active']) ? 1 : 0;
                }

                $updated = $db->updateCategoryRule($ruleId, $updates);
                return ['status' => 200, 'data' => ['item' => $updated]];
            }

            if ($method === 'DELETE') {
                $deleted = $db->deleteCategoryRule($ruleId);
                if (!$deleted) {
                    return ['status' => 404, 'data' => ['error' => 'Không tìm thấy quy tắc.']];
                }
                return ['status' => 200, 'data' => ['deleted' => true]];
            }
        }

        // GET /budgets — monthly category budgets with live progress
        if ($method === 'GET' && $route === '/budgets') {
            $month = trim((string) ($query['month'] ?? date('Y-m', $nowTs)));
            if (preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tham số month phải có định dạng YYYY-MM.']];
            }
            $bankAccountId = $lockedBankId !== '' ? $lockedBankId : trim((string) ($query['bank_account_id'] ?? ''));
            $items = $db->listBudgetsWithProgress($month, $bankAccountId, $lockedBankId !== '');
            $totalLimit = 0;
            $totalSpent = 0;
            foreach ($items as $b) {
                $totalLimit += (int) $b['limit_amount'];
                $totalSpent += (int) $b['spent_amount'];
            }
            return [
                'status' => 200,
                'data' => [
                    'month' => $month,
                    'items' => $items,
                    'summary' => [
                        'total_limit' => $totalLimit,
                        'total_spent' => $totalSpent,
                        'remaining' => $totalLimit - $totalSpent,
                        'percent' => $totalLimit > 0 ? round(($totalSpent / $totalLimit) * 100, 1) : 0.0,
                    ],
                ],
            ];
        }

        // POST /budgets — create or update a monthly category budget
        if ($method === 'POST' && $route === '/budgets') {
            $month = trim((string) ($body['year_month'] ?? date('Y-m', $nowTs)));
            if (preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tháng phải có định dạng YYYY-MM.']];
            }
            $category = trim((string) ($body['category'] ?? ''));
            if ($category === '' || mb_strlen($category, 'UTF-8') > 80) {
                return ['status' => 400, 'data' => ['error' => 'Vui lòng chọn danh mục hợp lệ.']];
            }
            $limitAmount = $parsePositiveIntVnd($body['limit_amount'] ?? null);
            if ($limitAmount === null) {
                return ['status' => 400, 'data' => ['error' => 'Hạn mức ngân sách phải là số nguyên dương (VNĐ).']];
            }
            $saved = $db->upsertBudget($month, $category, $limitAmount);
            return ['status' => 201, 'data' => ['item' => $saved]];
        }

        // POST /budgets/copy-prev — copy previous month budgets into target month
        if ($method === 'POST' && $route === '/budgets/copy-prev') {
            $month = trim((string) ($body['year_month'] ?? date('Y-m', $nowTs)));
            if (preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tháng phải có định dạng YYYY-MM.']];
            }
            $copied = $db->copyBudgetsFromPreviousMonth($month);
            return ['status' => 200, 'data' => ['copied' => $copied, 'year_month' => $month]];
        }

        // DELETE /budgets/{id}
        if ($method === 'DELETE' && preg_match('#^/budgets/(\d+)$#', $route, $m) === 1) {
            $deleted = $db->deleteBudget((int) $m[1]);
            if (!$deleted) {
                return ['status' => 404, 'data' => ['error' => 'Không tìm thấy hạn mức ngân sách.']];
            }
            return ['status' => 200, 'data' => ['deleted' => true]];
        }

        // GET /bills — recurring bills status for selected month
        if ($method === 'GET' && $route === '/bills') {
            $month = trim((string) ($query['month'] ?? date('Y-m', $nowTs)));
            if (preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tham số month phải có định dạng YYYY-MM.']];
            }
            $items = $db->listRecurringBillsForMonth($month, date('Y-m-d', $nowTs));
            return ['status' => 200, 'data' => ['month' => $month, 'items' => $items, 'total' => count($items)]];
        }

        // POST /bills — create recurring bill
        if ($method === 'POST' && $route === '/bills') {
            $title = trim((string) ($body['title'] ?? ''));
            if ($title === '' || mb_strlen($title, 'UTF-8') > 160) {
                return ['status' => 400, 'data' => ['error' => 'Tên hóa đơn phải từ 1–160 ký tự.']];
            }
            $amount = $parsePositiveIntVnd($body['amount'] ?? null);
            if ($amount === null) {
                return ['status' => 400, 'data' => ['error' => 'Số tiền dự kiến phải là số nguyên dương (VNĐ).']];
            }
            $dueDay = (int) ($body['due_day'] ?? 1);
            if ($dueDay < 1 || $dueDay > 31) {
                return ['status' => 400, 'data' => ['error' => 'Ngày đóng hàng tháng phải từ 1 đến 31.']];
            }
            $category = trim((string) ($body['category'] ?? 'Hóa đơn')) ?: 'Hóa đơn';
            $created = $db->createRecurringBill([
                'title' => $title,
                'amount' => $amount,
                'category' => mb_substr($category, 0, 80, 'UTF-8'),
                'due_day' => $dueDay,
                'note' => mb_substr(trim((string) ($body['note'] ?? '')), 0, 300, 'UTF-8'),
                'active' => array_key_exists('active', $body) ? (!empty($body['active']) ? 1 : 0) : 1,
            ]);
            return ['status' => 201, 'data' => ['item' => $created]];
        }

        // POST /bills/{id}/status — mark recurring bill paid / skipped / pending for a month
        if ($method === 'POST' && preg_match('#^/bills/(\d+)/status$#', $route, $m) === 1) {
            $billId = (int) $m[1];
            $month = trim((string) ($body['year_month'] ?? date('Y-m', $nowTs)));
            if (preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tháng phải có định dạng YYYY-MM.']];
            }
            $status = strtolower(trim((string) ($body['status'] ?? 'paid')));
            if (!in_array($status, ['paid', 'skipped', 'pending'], true)) {
                return ['status' => 400, 'data' => ['error' => 'Trạng thái hóa đơn chỉ nhận paid, skipped hoặc pending.']];
            }
            $paidAmount = isset($body['paid_amount']) && $body['paid_amount'] !== ''
                ? ($parsePositiveIntVnd($body['paid_amount']) ?? 0)
                : 0;
            $paidAt = $normalizeDateTime($body['paid_at'] ?? '') ?? $formatNow();
            $txId = isset($body['transaction_id']) && (int) $body['transaction_id'] > 0 ? (int) $body['transaction_id'] : null;
            $note = mb_substr(trim((string) ($body['note'] ?? '')), 0, 300, 'UTF-8');

            $ok = $db->markRecurringBillStatus($billId, $month, $status, $paidAmount, $paidAt, $txId, $note);
            if (!$ok) {
                return ['status' => 404, 'data' => ['error' => 'Không tìm thấy hóa đơn định kỳ.']];
            }
            return ['status' => 200, 'data' => ['updated' => true, 'bill_id' => $billId, 'year_month' => $month, 'status' => $status]];
        }

        // PATCH/PUT/DELETE /bills/{id}
        if (preg_match('#^/bills/(\d+)$#', $route, $m) === 1) {
            $billId = (int) $m[1];
            if ($method === 'PATCH' || $method === 'PUT') {
                $updates = [];
                if (array_key_exists('title', $body)) {
                    $t = trim((string) $body['title']);
                    if ($t === '' || mb_strlen($t, 'UTF-8') > 160) {
                        return ['status' => 400, 'data' => ['error' => 'Tên hóa đơn phải từ 1–160 ký tự.']];
                    }
                    $updates['title'] = $t;
                }
                if (array_key_exists('amount', $body)) {
                    $amt = $parsePositiveIntVnd($body['amount']);
                    if ($amt === null) {
                        return ['status' => 400, 'data' => ['error' => 'Số tiền phải là số nguyên dương (VNĐ).']];
                    }
                    $updates['amount'] = $amt;
                }
                if (array_key_exists('due_day', $body)) {
                    $dd = (int) $body['due_day'];
                    if ($dd < 1 || $dd > 31) {
                        return ['status' => 400, 'data' => ['error' => 'Ngày đóng phải từ 1 đến 31.']];
                    }
                    $updates['due_day'] = $dd;
                }
                if (array_key_exists('category', $body)) {
                    $updates['category'] = mb_substr(trim((string) $body['category']) ?: 'Hóa đơn', 0, 80, 'UTF-8');
                }
                if (array_key_exists('note', $body)) {
                    $updates['note'] = mb_substr(trim((string) $body['note']), 0, 300, 'UTF-8');
                }
                if (array_key_exists('active', $body)) {
                    $updates['active'] = !empty($body['active']) ? 1 : 0;
                }
                $updated = $db->updateRecurringBill($billId, $updates);
                if ($updated === null) {
                    return ['status' => 404, 'data' => ['error' => 'Không tìm thấy hóa đơn định kỳ.']];
                }
                return ['status' => 200, 'data' => ['item' => $updated]];
            }
            if ($method === 'DELETE') {
                $deleted = $db->deleteRecurringBill($billId);
                if (!$deleted) {
                    return ['status' => 404, 'data' => ['error' => 'Không tìm thấy hóa đơn định kỳ.']];
                }
                return ['status' => 200, 'data' => ['deleted' => true]];
            }
        }

        // GET /analytics — multi-month cashflow trend & category comparison
        if ($method === 'GET' && $route === '/analytics') {
            $month = trim((string) ($query['month'] ?? date('Y-m', $nowTs)));
            if (preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tham số month phải có định dạng YYYY-MM.']];
            }
            $monthsCount = (int) ($query['months'] ?? 6);
            $bankAccountId = $lockedBankId !== '' ? $lockedBankId : trim((string) ($query['bank_account_id'] ?? ''));
            $data = $db->getMultiMonthAnalytics($month, $monthsCount, $bankAccountId, $lockedBankId !== '');
            return ['status' => 200, 'data' => $data];
        }

        // GET /savings/overview — TPBank savings fund overview + saving goals
        if ($method === 'GET' && $route === '/savings/overview') {
            $savingsBankId = trim((string) ($config['savings_bank_account_id'] ?? ''));
            return ['status' => 200, 'data' => $db->getSavingsOverview($savingsBankId)];
        }

        // POST /savings/sync — sync dedicated TPBank savings account from SePay API v2
        if ($method === 'POST' && $route === '/savings/sync') {
            $savingsBankId = trim((string) ($config['savings_bank_account_id'] ?? ''));
            if ($savingsBankId === '') {
                return [
                    'status' => 400,
                    'data' => [
                        'error' => 'Chưa cấu hình SEPAY_SAVINGS_BANK_ACCOUNT_ID (ID tài khoản TPBank) trong file .env.',
                    ],
                ];
            }

            $freshAccounts = $sepayClient->fetchBankAccounts();
            $matchedAccs = array_values(array_filter(
                $freshAccounts,
                static fn (array $a): bool => ($a['id'] ?? '') === $savingsBankId
            ));
            if (count($matchedAccs) > 0) {
                $db->upsertBankAccounts($matchedAccs);
            }

            $daysBack = max(7, min(365, (int) ($body['days'] ?? 90)));
            $dateFrom = date('Y-m-d 00:00:00', $nowTs - ($daysBack * 86400));
            $dateTo = date('Y-m-d 23:59:59', $nowTs);
            $txRes = $sepayClient->fetchTransactions([
                'bank_account_id' => $savingsBankId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'max_pages' => 5,
            ]);

            // Mark TPBank savings transactions excluded from main spending stats by default
            $savingsRows = [];
            foreach ($txRes['transactions'] as $r) {
                $r['exclude_from_stats'] = 1;
                if (trim((string) ($r['reason'] ?? '')) === '') {
                    $r['reason'] = ($r['transfer_type'] ?? 'in') === 'in'
                        ? 'Nạp quỹ tiết kiệm TPBank'
                        : 'Rút từ quỹ tiết kiệm TPBank';
                }
                $r['category'] = 'Đầu tư';
                $savingsRows[] = $r;
            }

            $insertRes = $db->insertSepayTransactions($savingsRows);
            $syncedAt = $formatNow();
            $db->setSyncState('last_savings_sync_at', $syncedAt);

            return [
                'status' => 200,
                'data' => [
                    'synced_at' => $syncedAt,
                    'inserted' => $insertRes['inserted'],
                    'skipped' => $insertRes['skipped'],
                    'overview' => $db->getSavingsOverview($savingsBankId),
                ],
            ];
        }

        // POST /savings/goals — create saving goal (jar)
        if ($method === 'POST' && $route === '/savings/goals') {
            $name = trim((string) ($body['name'] ?? ''));
            if ($name === '' || mb_strlen($name, 'UTF-8') > 120) {
                return ['status' => 400, 'data' => ['error' => 'Tên hũ tiết kiệm phải từ 1–120 ký tự.']];
            }
            $target = $parsePositiveIntVnd($body['target_amount'] ?? null);
            if ($target === null) {
                return ['status' => 400, 'data' => ['error' => 'Số tiền mục tiêu phải là số nguyên dương (VNĐ).']];
            }
            $targetDate = trim((string) ($body['target_date'] ?? ''));
            if ($targetDate !== '' && preg_match($dayRe, $targetDate) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Ngày đích không hợp lệ (YYYY-MM-DD).']];
            }
            $created = $db->createSavingGoal([
                'name' => $name,
                'target_amount' => $target,
                'target_date' => $targetDate !== '' ? $targetDate : null,
                'note' => mb_substr(trim((string) ($body['note'] ?? '')), 0, 400, 'UTF-8'),
            ]);
            return ['status' => 201, 'data' => ['item' => $created]];
        }

        // POST /savings/goals/{id}/allocations — deposit or withdraw from a saving goal
        if ($method === 'POST' && preg_match('#^/savings/goals/(\d+)/allocations$#', $route, $m) === 1) {
            $goalId = (int) $m[1];
            $entryType = strtolower(trim((string) ($body['entry_type'] ?? 'deposit')));
            if ($entryType !== 'deposit' && $entryType !== 'withdraw') {
                return ['status' => 400, 'data' => ['error' => 'Loại phân bổ chỉ nhận "deposit" hoặc "withdraw".']];
            }
            $amount = $parsePositiveIntVnd($body['amount'] ?? null);
            if ($amount === null) {
                return ['status' => 400, 'data' => ['error' => 'Số tiền phải là số nguyên dương (VNĐ).']];
            }
            $entryDate = $normalizeDateTime($body['entry_date'] ?? '') ?? $formatNow();
            $txId = isset($body['transaction_id']) && (int) $body['transaction_id'] > 0 ? (int) $body['transaction_id'] : null;

            $res = $db->addSavingAllocation($goalId, [
                'entry_type' => $entryType,
                'amount' => $amount,
                'entry_date' => $entryDate,
                'transaction_id' => $txId,
                'note' => mb_substr(trim((string) ($body['note'] ?? '')), 0, 300, 'UTF-8'),
            ]);
            if ($res['error'] === 'not_found') {
                return ['status' => 404, 'data' => ['error' => 'Không tìm thấy hũ tiết kiệm.']];
            }
            if ($res['error'] === 'exceeds_balance') {
                return ['status' => 400, 'data' => ['error' => 'Số tiền rút vượt quá số dư hiện có trong hũ.']];
            }
            return ['status' => 201, 'data' => ['item' => $res['goal']]];
        }

        // PATCH/DELETE /savings/goals/{id}
        if (preg_match('#^/savings/goals/(\d+)$#', $route, $m) === 1) {
            $goalId = (int) $m[1];
            if ($method === 'PATCH' || $method === 'PUT') {
                $updates = [];
                if (array_key_exists('name', $body)) {
                    $nm = trim((string) $body['name']);
                    if ($nm === '' || mb_strlen($nm, 'UTF-8') > 120) {
                        return ['status' => 400, 'data' => ['error' => 'Tên hũ tiết kiệm phải từ 1–120 ký tự.']];
                    }
                    $updates['name'] = $nm;
                }
                if (array_key_exists('target_amount', $body)) {
                    $t = $parsePositiveIntVnd($body['target_amount']);
                    if ($t === null) {
                        return ['status' => 400, 'data' => ['error' => 'Số tiền mục tiêu phải là số nguyên dương (VNĐ).']];
                    }
                    $updates['target_amount'] = $t;
                }
                if (array_key_exists('target_date', $body)) {
                    $td = trim((string) ($body['target_date'] ?? ''));
                    if ($td !== '' && preg_match($dayRe, $td) !== 1) {
                        return ['status' => 400, 'data' => ['error' => 'Ngày đích không hợp lệ (YYYY-MM-DD).']];
                    }
                    $updates['target_date'] = $td !== '' ? $td : null;
                }
                if (array_key_exists('note', $body)) {
                    $updates['note'] = mb_substr(trim((string) $body['note']), 0, 400, 'UTF-8');
                }
                $updated = $db->updateSavingGoal($goalId, $updates);
                if ($updated === null) {
                    return ['status' => 404, 'data' => ['error' => 'Không tìm thấy hũ tiết kiệm.']];
                }
                return ['status' => 200, 'data' => ['item' => $updated]];
            }
            if ($method === 'DELETE') {
                if (!$db->deleteSavingGoal($goalId)) {
                    return ['status' => 404, 'data' => ['error' => 'Không tìm thấy hũ tiết kiệm.']];
                }
                return ['status' => 200, 'data' => ['deleted' => true]];
            }
        }

        // DELETE /savings/allocations/{id}
        if ($method === 'DELETE' && preg_match('#^/savings/allocations/(\d+)$#', $route, $m) === 1) {
            if (!$db->deleteSavingAllocation((int) $m[1])) {
                return ['status' => 404, 'data' => ['error' => 'Không tìm thấy lịch sử nạp/rút hũ.']];
            }
            return ['status' => 200, 'data' => ['deleted' => true]];
        }

        // GET /paylater/plans — list BNPL / PayLater plans & summary
        if ($method === 'GET' && $route === '/paylater/plans') {
            $status = strtolower(trim((string) ($query['status'] ?? '')));
            if ($status !== '' && $status !== 'open' && $status !== 'settled') {
                return ['status' => 400, 'data' => ['error' => 'Tham số status chỉ nhận "open" hoặc "settled".']];
            }
            $res = $db->listPaylaterPlans($status, date('Y-m-d', $nowTs));
            return ['status' => 200, 'data' => $res];
        }

        // POST /paylater/parse-image — upload image, enforce AI strict JSON response for preview
        if ($method === 'POST' && $route === '/paylater/parse-image') {
            $dataUrl = trim((string) ($body['image_data_url'] ?? ''));
            if (preg_match('#^data:image/(jpeg|jpg|png|webp);base64,[A-Za-z0-9+/=\s]+$#i', $dataUrl) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Ảnh tải lên phải là định dạng JPEG, PNG hoặc WebP (base64 data URL).']];
            }
            if (strlen($dataUrl) > 5_600_000) {
                return ['status' => 413, 'data' => ['error' => 'Ảnh quá lớn (tối đa ~4MB sau khi nén). Vui lòng chọn ảnh nhỏ hơn.']];
            }
            $hint = trim((string) ($body['hint'] ?? ''));

            $ai = $aiClient ?? new AiClient(
                (string) ($config['ai_api_url'] ?? 'https://modelapi.vn/v1/chat/completions'),
                (string) ($config['ai_api_key'] ?? ''),
                (string) ($config['ai_model'] ?? 'claude-sonnet-5-5')
            );
            $extracted = $ai->extractPaylaterFromImage($dataUrl, $hint, date('Y-m-d', $nowTs));
            return [
                'status' => 200,
                'data' => [
                    'parsed' => $extracted['parsed'],
                    'raw_json' => $extracted['raw_json'],
                    'model' => $extracted['model'],
                ],
            ];
        }

        // POST /paylater/plans — save confirmed PayLater plan & installments to DB
        if ($method === 'POST' && $route === '/paylater/plans') {
            $title = trim((string) ($body['title'] ?? ''));
            if ($title === '' || mb_strlen($title, 'UTF-8') > 180) {
                return ['status' => 400, 'data' => ['error' => 'Tên khoản trả sau phải từ 1–180 ký tự.']];
            }
            $totalAmount = $parsePositiveIntVnd($body['total_amount'] ?? null);
            if ($totalAmount === null) {
                return ['status' => 400, 'data' => ['error' => 'Tổng số tiền phải là số nguyên dương (VNĐ).']];
            }
            $feeAmount = isset($body['fee_amount']) && $body['fee_amount'] !== '' && $body['fee_amount'] !== null
                ? ($parsePositiveIntVnd($body['fee_amount']) ?? 0)
                : 0;
            $purchaseDate = trim((string) ($body['purchase_date'] ?? date('Y-m-d', $nowTs)));
            if (preg_match($dayRe, $purchaseDate) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Ngày mua phải có định dạng YYYY-MM-DD.']];
            }

            $rawInst = is_array($body['installments'] ?? null) ? $body['installments'] : [];
            $cleanInst = [];
            $pNo = 1;
            foreach ($rawInst as $inst) {
                if (!is_array($inst)) {
                    continue;
                }
                $amt = $parsePositiveIntVnd($inst['amount'] ?? null);
                $due = trim((string) ($inst['due_date'] ?? ''));
                if ($amt === null || preg_match($dayRe, $due) !== 1) {
                    return ['status' => 400, 'data' => ['error' => "Kỳ trả #{$pNo} cần số tiền nguyên dương và ngày đến hạn YYYY-MM-DD."]];
                }
                $cleanInst[] = [
                    'period_no' => isset($inst['period_no']) && (int) $inst['period_no'] > 0 ? (int) $inst['period_no'] : $pNo,
                    'due_date' => $due,
                    'amount' => $amt,
                    'status' => strtolower(trim((string) ($inst['status'] ?? 'pending'))) === 'paid' ? 'paid' : 'pending',
                ];
                $pNo++;
            }
            if (count($cleanInst) === 0) {
                return ['status' => 400, 'data' => ['error' => 'Cần ít nhất 1 kỳ thanh toán cho khoản trả sau.']];
            }

            $created = $db->createPaylaterPlan([
                'provider' => mb_substr(trim((string) ($body['provider'] ?? 'Khác')) ?: 'Khác', 0, 80, 'UTF-8'),
                'title' => $title,
                'total_amount' => $totalAmount,
                'fee_amount' => $feeAmount,
                'purchase_date' => $purchaseDate,
                'installments' => $cleanInst,
                'raw_ai_json' => is_string($body['raw_ai_json'] ?? null) ? mb_substr($body['raw_ai_json'], 0, 8000, 'UTF-8') : '',
                'note' => mb_substr(trim((string) ($body['note'] ?? '')), 0, 400, 'UTF-8'),
            ]);
            return ['status' => 201, 'data' => ['item' => $created]];
        }

        // POST /paylater/installments/{id}/status — mark installment paid/pending
        if ($method === 'POST' && preg_match('#^/paylater/installments/(\d+)/status$#', $route, $m) === 1) {
            $instId = (int) $m[1];
            $status = strtolower(trim((string) ($body['status'] ?? 'paid')));
            if ($status !== 'paid' && $status !== 'pending') {
                return ['status' => 400, 'data' => ['error' => 'Trạng thái kỳ trả chỉ nhận "paid" hoặc "pending".']];
            }
            $txId = isset($body['transaction_id']) && (int) $body['transaction_id'] > 0 ? (int) $body['transaction_id'] : null;
            $updatedPlan = $db->markPaylaterInstallmentStatus($instId, $status, $formatNow(), $txId);
            if ($updatedPlan === null) {
                return ['status' => 404, 'data' => ['error' => 'Không tìm thấy kỳ trả sau.']];
            }
            return ['status' => 200, 'data' => ['item' => $updatedPlan]];
        }

        // DELETE /paylater/plans/{id}
        if ($method === 'DELETE' && preg_match('#^/paylater/plans/(\d+)$#', $route, $m) === 1) {
            if (!$db->deletePaylaterPlan((int) $m[1])) {
                return ['status' => 404, 'data' => ['error' => 'Không tìm thấy khoản trả sau.']];
            }
            return ['status' => 200, 'data' => ['deleted' => true]];
        }

        // GET /categories & POST /categories & DELETE /categories/{id} — custom categories
        if ($method === 'GET' && $route === '/categories') {
            return [
                'status' => 200,
                'data' => [
                    'all' => $db->listAllCategories(),
                    'custom' => $db->listCustomCategories(),
                ],
            ];
        }
        if ($method === 'POST' && $route === '/categories') {
            $name = trim((string) ($body['name'] ?? ''));
            if ($name === '' || mb_strlen($name, 'UTF-8') > 60) {
                return ['status' => 400, 'data' => ['error' => 'Tên danh mục phải từ 1–60 ký tự.']];
            }
            $created = $db->addCustomCategory($name);
            return ['status' => 201, 'data' => ['item' => $created, 'all' => $db->listAllCategories()]];
        }
        if ($method === 'DELETE' && preg_match('#^/categories/(\d+)$#', $route, $m) === 1) {
            if (!$db->deleteCustomCategory((int) $m[1])) {
                return ['status' => 404, 'data' => ['error' => 'Không tìm thấy danh mục tùy biến.']];
            }
            return ['status' => 200, 'data' => ['deleted' => true, 'all' => $db->listAllCategories()]];
        }

        // POST /ai/suggest-annotations — AI batch suggestion for unannotated transactions
        if ($method === 'POST' && $route === '/ai/suggest-annotations') {
            $month = trim((string) ($body['month'] ?? date('Y-m', $nowTs)));
            if (preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tháng phải có định dạng YYYY-MM.']];
            }
            $bankAccountId = $lockedBankId !== '' ? $lockedBankId : trim((string) ($body['bank_account_id'] ?? ''));
            $unannotatedTxs = $db->listTransactions([
                'month' => $month,
                'bankAccountId' => $bankAccountId,
                'includeManual' => $lockedBankId !== '',
                'onlyUnannotated' => true,
                'limit' => 20,
            ]);
            if (count($unannotatedTxs) === 0) {
                return ['status' => 200, 'data' => ['suggestions' => [], 'total' => 0]];
            }
            $ai = $aiClient ?? new AiClient(
                (string) ($config['ai_api_url'] ?? 'https://modelapi.vn/v1/chat/completions'),
                (string) ($config['ai_api_key'] ?? ''),
                (string) ($config['ai_model'] ?? 'claude-sonnet-5-5')
            );
            $suggestions = $ai->suggestTransactionAnnotations($unannotatedTxs, $db->listAllCategories());
            return ['status' => 200, 'data' => ['suggestions' => $suggestions, 'total' => count($suggestions)]];
        }

        // POST /sepay/dedupe — Preview or safely remove duplicate SePay transactions (keeping annotated/UUID rows)
        if ($method === 'POST' && $route === '/sepay/dedupe') {
            $dryRun = !array_key_exists('dry_run', $body) || !empty($body['dry_run']);
            $res = $db->deduplicateSepayTransactions($dryRun);
            return ['status' => 200, 'data' => $res];
        }

        // POST /sepay/webhook — Real-time SePay Webhook receiver (API Key or HMAC-SHA256)
        if ($method === 'POST' && $route === '/sepay/webhook') {
            $normHeaders = array_change_key_case($requestHeaders, CASE_LOWER);
            $expectedApiKey = trim((string) ($config['sepay_webhook_api_key'] ?? ''));
            $expectedSecret = trim((string) ($config['sepay_webhook_secret'] ?? ''));

            if ($expectedApiKey === '' && $expectedSecret === '') {
                return [
                    'status' => 503,
                    'data' => [
                        'success' => false,
                        'error' => 'Chưa cấu hình SEPAY_WEBHOOK_API_KEY hoặc SEPAY_WEBHOOK_SECRET trong .env.',
                    ],
                ];
            }

            $authOk = false;
            // 1) Check HMAC-SHA256 signature if configured
            if ($expectedSecret !== '' && !empty($normHeaders['x-sepay-signature']) && !empty($normHeaders['x-sepay-timestamp'])) {
                $tsHeader = (int) $normHeaders['x-sepay-timestamp'];
                if (abs($nowTs - $tsHeader) <= 300) {
                    $sigHeader = trim((string) $normHeaders['x-sepay-signature']);
                    $expectedSig = 'sha256=' . hash_hmac('sha256', $tsHeader . '.' . $rawBody, $expectedSecret);
                    if (hash_equals($expectedSig, $sigHeader)) {
                        $authOk = true;
                    }
                }
            }
            // 2) Check API Key header ("Authorization: Apikey <key>")
            if (!$authOk && $expectedApiKey !== '') {
                $authHeader = trim((string) ($normHeaders['authorization'] ?? ''));
                if (preg_match('/^(?:Apikey|Bearer)\s+(.+)$/i', $authHeader, $am) === 1) {
                    if (hash_equals($expectedApiKey, trim($am[1]))) {
                        $authOk = true;
                    }
                }
            }

            if (!$authOk) {
                return ['status' => 401, 'data' => ['success' => false, 'error' => 'Unauthorized webhook signature or API key.']];
            }

            $sepayId = trim((string) ($body['id'] ?? ''));
            $transferType = strtolower(trim((string) ($body['transferType'] ?? '')));
            $amount = (int) round((float) ($body['transferAmount'] ?? 0));
            $txDate = trim((string) ($body['transactionDate'] ?? ''));
            $txDay = FinanceDb::extractTxDay($txDate);

            if ($sepayId === '' || ($transferType !== 'in' && $transferType !== 'out') || $amount <= 0 || $txDay === '') {
                return ['status' => 400, 'data' => ['success' => false, 'error' => 'Invalid SePay webhook payload.']];
            }

            $gateway = trim((string) ($body['gateway'] ?? ''));
            $accLast4 = FinanceDb::maskAccountLast4((string) ($body['accountNumber'] ?? ''));
            $accumulated = isset($body['accumulated']) && $body['accumulated'] !== null && $body['accumulated'] !== ''
                ? (int) round((float) $body['accumulated'])
                : null;

            $savingsBankId = trim((string) ($config['savings_bank_account_id'] ?? ''));
            $isTpbankSavings = false;
            if ($savingsBankId !== '') {
                $savAccs = $db->listBankAccounts($savingsBankId);
                $savLast4 = count($savAccs) > 0 ? (string) ($savAccs[0]['account_last4'] ?? '') : '';
                if (($savLast4 !== '' && $savLast4 === $accLast4) || stripos($gateway, 'TPB') !== false) {
                    $isTpbankSavings = true;
                }
            }

            $targetBankId = $isTpbankSavings ? $savingsBankId : $lockedBankId;
            $row = [
                'sepay_id' => $sepayId,
                'bank_account_id' => $targetBankId,
                'bank_brand_name' => $gateway,
                'account_last4' => $accLast4,
                'transfer_type' => $transferType,
                'amount' => $amount,
                'accumulated' => $accumulated,
                'transaction_date' => $txDate,
                'tx_day' => $txDay,
                'transaction_content' => trim((string) ($body['content'] ?? ($body['description'] ?? ''))),
                'reference_number' => trim((string) ($body['referenceCode'] ?? '')),
                'payment_code' => trim((string) ($body['code'] ?? '')),
                'reason' => $isTpbankSavings ? ($transferType === 'in' ? 'Nạp quỹ tiết kiệm TPBank' : 'Rút quỹ tiết kiệm TPBank') : '',
                'category' => $isTpbankSavings ? 'Đầu tư' : ($transferType === 'in' ? 'Thu nhập' : 'Chưa phân loại'),
                'note' => '',
                'exclude_from_stats' => $isTpbankSavings ? 1 : 0,
            ];

            $insertRes = $db->insertSepayTransactions([$row]);
            if ($isTpbankSavings && $accumulated !== null && $accumulated > 0) {
                $db->updateBankAccountAccumulated($savingsBankId, $accumulated, $txDate);
            } elseif (!$isTpbankSavings && $insertRes['inserted'] > 0) {
                $db->recalculateMbRunningBalances($lockedBankId, $savingsBankId);
            }
            $db->setSyncState('last_sync_at', $formatNow());

            $pushSent = false;
            if ($insertRes['inserted'] > 0) {
                $osClient = $oneSignalClient ?? new OneSignalClient(
                    (string) ($config['onesignal_app_id'] ?? ''),
                    (string) ($config['onesignal_rest_api_key'] ?? '')
                );
                if ($osClient->isConfigured()) {
                    $appPublicUrl = trim((string) ($config['app_public_url'] ?? ''));
                    if ($isTpbankSavings) {
                        $sign = $transferType === 'in' ? '+' : '-';
                        $title = 'KN Finance — Biến động Quỹ TPBank';
                        $msg = "{$sign}" . number_format($amount, 0, ',', '.') . ' ₫ tại TPBank'
                            . ($accumulated !== null ? ' · Số dư: ' . number_format($accumulated, 0, ',', '.') . ' ₫' : '');
                        $url = $appPublicUrl !== '' ? $appPublicUrl . '/savings.php' : '';
                    } else {
                        $unannotated = $db->countUnannotatedTransactions($lockedBankId, $lockedBankId !== '');
                        $payload = OneSignalClient::buildNewTxNotification($insertRes['inserted_rows'], $unannotated);
                        $title = $payload['title'];
                        $msg = $payload['message'];
                        $url = $appPublicUrl !== '' ? $appPublicUrl . '/?filter=unannotated' : '';
                    }
                    try {
                        $pRes = $osClient->sendPush($title, $msg, $url);
                        $pushSent = true;
                        $db->setSyncState('last_remind_ts', (string) $nowTs);
                        $db->logNotification([
                            'kind' => 'webhook_sepay',
                            'title' => $title,
                            'message' => $msg,
                            'target_url' => $url,
                            'status' => 'sent',
                            'provider_id' => (string) ($pRes['id'] ?? ''),
                            'created_at' => $formatNow(),
                        ]);
                    } catch (OneSignalException $e) {
                        $db->logNotification([
                            'kind' => 'webhook_sepay',
                            'title' => $title,
                            'message' => $msg,
                            'target_url' => $url,
                            'status' => 'failed',
                            'error_text' => $e->getMessage(),
                            'created_at' => $formatNow(),
                        ]);
                    }
                }
            }

            return [
                'status' => 200,
                'data' => [
                    'success' => true,
                    'inserted' => $insertRes['inserted'],
                    'skipped' => $insertRes['skipped'],
                    'is_savings' => $isTpbankSavings,
                    'notified' => $pushSent,
                ],
            ];
        }

        // GET /networth — Net worth overview & monthly snapshots
        if ($method === 'GET' && $route === '/networth') {
            $savingsBankId = trim((string) ($config['savings_bank_account_id'] ?? ''));
            return ['status' => 200, 'data' => $db->getNetWorthOverview($savingsBankId, $lockedBankId)];
        }

        // POST /networth/balances — Save MBBank anchor balance (+ timestamp for live auto-delta) & Cash balance
        if ($method === 'POST' && $route === '/networth/balances') {
            $mbRaw = $body['mb_balance'] ?? 0;
            $cashRaw = $body['cash_balance'] ?? 0;
            $mbClean = preg_replace('/[^\d]/', '', (string) $mbRaw);
            $cashClean = preg_replace('/[^\d]/', '', (string) $cashRaw);
            $mbVal = $mbClean !== null && $mbClean !== '' ? (int) $mbClean : 0;
            $cashVal = $cashClean !== null && $cashClean !== '' ? (int) $cashClean : 0;

            $anchorAt = $normalizeDateTime($body['mb_anchor_at'] ?? '');
            if ($anchorAt === null) {
                return ['status' => 400, 'data' => ['error' => 'Thời điểm mốc số dư MBBank không hợp lệ (YYYY-MM-DD HH:mm:ss).']];
            }

            $db->saveManualBalances($mbVal, $cashVal, $anchorAt);
            $savingsBankId = trim((string) ($config['savings_bank_account_id'] ?? ''));
            $recalc = $db->recalculateMbRunningBalances($lockedBankId, $savingsBankId);
            $overview = $db->getNetWorthOverview($savingsBankId, $lockedBankId);
            $overview['mb_recalculated_tx_count'] = $recalc['total_txs'];
            $overview['mb_recalculated_updated'] = $recalc['updated'];
            return ['status' => 200, 'data' => $overview];
        }

        // POST /networth/recalculate-balances — Recalculate ending balance (`accumulated`) for all past & current MBBank SePay transactions from saved anchor
        if ($method === 'POST' && $route === '/networth/recalculate-balances') {
            $savingsBankId = trim((string) ($config['savings_bank_account_id'] ?? ''));
            $recalc = $db->recalculateMbRunningBalances($lockedBankId, $savingsBankId);
            if ($recalc['anchor_at'] === null) {
                return [
                    'status' => 400,
                    'data' => ['error' => 'Chưa có mốc số dư MBBank. Vui lòng nhập mốc số dư MBBank và lưu trước.'],
                ];
            }
            $overview = $db->getNetWorthOverview($savingsBankId, $lockedBankId);
            $overview['mb_recalculated_tx_count'] = $recalc['total_txs'];
            $overview['mb_recalculated_updated'] = $recalc['updated'];
            return ['status' => 200, 'data' => $overview];
        }

        // POST /networth/snapshot — Record a monthly net worth snapshot
        if ($method === 'POST' && $route === '/networth/snapshot') {
            $month = trim((string) ($body['snapshot_month'] ?? date('Y-m', $nowTs)));
            if (preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tháng lưu snapshot phải có định dạng YYYY-MM.']];
            }
            $note = mb_substr(trim((string) ($body['note'] ?? '')), 0, 240, 'UTF-8');
            $savingsBankId = trim((string) ($config['savings_bank_account_id'] ?? ''));
            return ['status' => 201, 'data' => $db->saveNetWorthSnapshot($month, $savingsBankId, $note, $lockedBankId)];
        }

        // GET /debts
        if ($method === 'GET' && $route === '/debts') {
            $direction = strtolower(trim((string) ($query['direction'] ?? '')));
            $status = strtolower(trim((string) ($query['status'] ?? '')));
            $q = trim((string) ($query['q'] ?? ''));

            if ($direction !== '' && $direction !== 'receivable' && $direction !== 'payable') {
                return ['status' => 400, 'data' => ['error' => 'Tham số direction chỉ nhận "receivable" hoặc "payable".']];
            }
            if ($status !== '' && $status !== 'open' && $status !== 'settled') {
                return ['status' => 400, 'data' => ['error' => 'Tham số status chỉ nhận "open" hoặc "settled".']];
            }

            $res = $db->listDebts([
                'direction' => $direction,
                'status' => $status,
                'q' => $q,
            ]);

            return [
                'status' => 200,
                'data' => [
                    'items' => $res['items'],
                    'total' => count($res['items']),
                    'summary' => $res['summary'],
                ],
            ];
        }

        // POST /debts
        if ($method === 'POST' && $route === '/debts') {
            $direction = strtolower(trim((string) ($body['direction'] ?? '')));
            if ($direction !== 'receivable' && $direction !== 'payable') {
                return ['status' => 400, 'data' => ['error' => 'Chiều nợ phải là "receivable" (người khác nợ tôi) hoặc "payable" (tôi nợ người khác).']];
            }

            $personName = trim((string) ($body['person_name'] ?? ''));
            if ($personName === '' || mb_strlen($personName, 'UTF-8') > 120) {
                return ['status' => 400, 'data' => ['error' => 'Vui lòng nhập tên người vay / cho vay (tối đa 120 ký tự).']];
            }

            $amount = $parsePositiveIntVnd($body['amount'] ?? null);
            if ($amount === null) {
                return ['status' => 400, 'data' => ['error' => 'Số tiền phải là số nguyên dương (VNĐ).']];
            }

            $reason = trim((string) ($body['reason'] ?? ''));
            if (mb_strlen($reason, 'UTF-8') > 240) {
                return ['status' => 400, 'data' => ['error' => 'Lý do ghi nợ tối đa 240 ký tự.']];
            }

            $debtDate = $normalizeDateTime($body['debt_date'] ?? '');
            if ($debtDate === null) {
                return ['status' => 400, 'data' => ['error' => 'Ngày ghi nợ không hợp lệ (YYYY-MM-DD HH:mm:ss).']];
            }

            $dueDateRaw = trim((string) ($body['due_date'] ?? ''));
            if ($dueDateRaw !== '' && preg_match($dayRe, $dueDateRaw) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Ngày hẹn trả không hợp lệ (YYYY-MM-DD).']];
            }

            $created = $db->createDebt([
                'direction' => $direction,
                'person_name' => $personName,
                'amount' => $amount,
                'reason' => $reason,
                'note' => mb_substr(trim((string) ($body['note'] ?? '')), 0, 500, 'UTF-8'),
                'debt_date' => $debtDate,
                'due_date' => $dueDateRaw !== '' ? $dueDateRaw : null,
            ]);

            $notifSent = false;
            $notifError = null;
            if ($created !== null) {
                $osClient = $oneSignalClient ?? new OneSignalClient(
                    (string) ($config['onesignal_app_id'] ?? ''),
                    (string) ($config['onesignal_rest_api_key'] ?? '')
                );
                if ($osClient->isConfigured()) {
                    $appPublicUrl = trim((string) ($config['app_public_url'] ?? ''));
                    $targetUrl = $appPublicUrl !== '' ? $appPublicUrl . '/debts.php' : '';
                    $payload = OneSignalClient::buildDebtCreatedNotification($created);
                    try {
                        $pushRes = $osClient->sendPush($payload['title'], $payload['message'], $targetUrl);
                        $notifSent = true;
                        $db->logNotification([
                            'kind' => 'debt_created',
                            'title' => $payload['title'],
                            'message' => $payload['message'],
                            'target_url' => $targetUrl,
                            'status' => 'sent',
                            'provider_id' => (string) ($pushRes['id'] ?? ''),
                            'created_at' => $formatNow(),
                        ]);
                    } catch (OneSignalException $pushErr) {
                        $notifError = $pushErr->getMessage();
                        $db->logNotification([
                            'kind' => 'debt_created',
                            'title' => $payload['title'],
                            'message' => $payload['message'],
                            'target_url' => $targetUrl,
                            'status' => 'failed',
                            'error_text' => $notifError,
                            'created_at' => $formatNow(),
                        ]);
                    }
                }
            }

            return [
                'status' => 201,
                'data' => [
                    'item' => $created,
                    'summary' => $db->getDebtSummary(),
                    'notification' => [
                        'sent' => $notifSent,
                        'error' => $notifError,
                    ],
                ],
            ];
        }

        // POST /debts/{id}/payments
        if ($method === 'POST' && preg_match('#^/debts/(\d+)/payments$#', $route, $m) === 1) {
            $debtId = (int) $m[1];
            if ($debtId <= 0) {
                return ['status' => 400, 'data' => ['error' => 'Mã khoản nợ không hợp lệ.']];
            }

            $existing = $db->getDebtById($debtId, false);
            if ($existing === null) {
                return ['status' => 404, 'data' => ['error' => 'Không tìm thấy khoản nợ.']];
            }

            $settleAll = !empty($body['settle_all']);
            if ($settleAll) {
                $amount = (int) $existing['remaining_amount'];
                if ($amount <= 0) {
                    return ['status' => 409, 'data' => ['error' => 'Khoản nợ này đã được tất toán xong.']];
                }
            } else {
                $amount = $parsePositiveIntVnd($body['amount'] ?? null);
                if ($amount === null) {
                    return ['status' => 400, 'data' => ['error' => 'Số tiền trả phải là số nguyên dương (VNĐ).']];
                }
            }

            $paidAt = $normalizeDateTime($body['paid_at'] ?? '');
            if ($paidAt === null) {
                return ['status' => 400, 'data' => ['error' => 'Thời gian trả nợ không hợp lệ (YYYY-MM-DD HH:mm:ss).']];
            }

            $linkedTxId = null;
            if (isset($body['transaction_id']) && $body['transaction_id'] !== '' && $body['transaction_id'] !== null) {
                $parsedTxId = (int) $body['transaction_id'];
                if ($parsedTxId <= 0) {
                    return ['status' => 400, 'data' => ['error' => 'Mã giao dịch liên kết không hợp lệ.']];
                }
                $linkedTxId = $parsedTxId;
            }

            $res = $db->addDebtPayment($debtId, [
                'amount' => $amount,
                'paid_at' => $paidAt,
                'note' => mb_substr(trim((string) ($body['note'] ?? '')), 0, 300, 'UTF-8'),
                'transaction_id' => $linkedTxId,
            ]);

            if ($res['error'] === 'not_found') {
                return ['status' => 404, 'data' => ['error' => 'Không tìm thấy khoản nợ.']];
            }
            if ($res['error'] === 'tx_not_found') {
                return ['status' => 404, 'data' => ['error' => 'Không tìm thấy giao dịch cần gắn vào khoản nợ.']];
            }
            if ($res['error'] === 'tx_already_linked') {
                return ['status' => 409, 'data' => ['error' => 'Giao dịch này đã được gắn vào khoản nợ này rồi.']];
            }
            if ($res['error'] === 'already_settled') {
                return ['status' => 409, 'data' => ['error' => 'Khoản nợ này đã được tất toán xong.']];
            }
            if ($res['error'] === 'exceeds_remaining') {
                $remFormatted = number_format((int) ($res['remaining'] ?? 0), 0, ',', '.');
                return [
                    'status' => 400,
                    'data' => [
                        'error' => "Số tiền trả vượt quá số dư còn lại ({$remFormatted} ₫).",
                    ],
                ];
            }

            return [
                'status' => 201,
                'data' => [
                    'item' => $res['item'],
                    'payment' => $res['payment'],
                    'summary' => $db->getDebtSummary(),
                ],
            ];
        }

        // DELETE /debts/{id}/payments/{paymentId}
        if ($method === 'DELETE' && preg_match('#^/debts/(\d+)/payments/(\d+)$#', $route, $m) === 1) {
            $debtId = (int) $m[1];
            $paymentId = (int) $m[2];
            if ($debtId <= 0 || $paymentId <= 0) {
                return ['status' => 400, 'data' => ['error' => 'Mã khoản nợ hoặc đợt trả không hợp lệ.']];
            }

            $res = $db->deleteDebtPayment($debtId, $paymentId);
            if (!$res['deleted']) {
                return ['status' => 404, 'data' => ['error' => 'Không tìm thấy đợt trả nợ.']];
            }

            return [
                'status' => 200,
                'data' => [
                    'deleted' => true,
                    'item' => $res['item'],
                    'summary' => $db->getDebtSummary(),
                ],
            ];
        }

        // GET/PATCH/PUT/DELETE /debts/{id}
        if (preg_match('#^/debts/(\d+)$#', $route, $m) === 1) {
            $id = (int) $m[1];
            if ($id <= 0) {
                return ['status' => 400, 'data' => ['error' => 'Mã khoản nợ không hợp lệ.']];
            }

            if ($method === 'GET') {
                $item = $db->getDebtById($id, true);
                if ($item === null) {
                    return ['status' => 404, 'data' => ['error' => 'Không tìm thấy khoản nợ.']];
                }
                return ['status' => 200, 'data' => ['item' => $item]];
            }

            if ($method === 'PATCH' || $method === 'PUT') {
                $existing = $db->getDebtById($id, false);
                if ($existing === null) {
                    return ['status' => 404, 'data' => ['error' => 'Không tìm thấy khoản nợ.']];
                }

                $updates = [];
                if (array_key_exists('direction', $body)) {
                    $dir = strtolower(trim((string) $body['direction']));
                    if ($dir !== 'receivable' && $dir !== 'payable') {
                        return ['status' => 400, 'data' => ['error' => 'Chiều nợ phải là "receivable" hoặc "payable".']];
                    }
                    $updates['direction'] = $dir;
                }
                if (array_key_exists('person_name', $body)) {
                    $person = trim((string) $body['person_name']);
                    if ($person === '' || mb_strlen($person, 'UTF-8') > 120) {
                        return ['status' => 400, 'data' => ['error' => 'Tên người vay / cho vay phải từ 1–120 ký tự.']];
                    }
                    $updates['person_name'] = $person;
                }
                if (array_key_exists('amount', $body)) {
                    $amount = $parsePositiveIntVnd($body['amount']);
                    if ($amount === null) {
                        return ['status' => 400, 'data' => ['error' => 'Số tiền phải là số nguyên dương (VNĐ).']];
                    }
                    $updates['amount'] = $amount;
                }
                if (array_key_exists('reason', $body)) {
                    $reason = trim((string) $body['reason']);
                    if (mb_strlen($reason, 'UTF-8') > 240) {
                        return ['status' => 400, 'data' => ['error' => 'Lý do ghi nợ tối đa 240 ký tự.']];
                    }
                    $updates['reason'] = $reason;
                }
                if (array_key_exists('note', $body)) {
                    $updates['note'] = mb_substr(trim((string) $body['note']), 0, 500, 'UTF-8');
                }
                if (array_key_exists('debt_date', $body)) {
                    $dt = $normalizeDateTime($body['debt_date']);
                    if ($dt === null) {
                        return ['status' => 400, 'data' => ['error' => 'Ngày ghi nợ không hợp lệ.']];
                    }
                    $updates['debt_date'] = $dt;
                }
                if (array_key_exists('due_date', $body)) {
                    $dueDateRaw = trim((string) ($body['due_date'] ?? ''));
                    if ($dueDateRaw !== '' && preg_match($dayRe, $dueDateRaw) !== 1) {
                        return ['status' => 400, 'data' => ['error' => 'Ngày hẹn trả không hợp lệ (YYYY-MM-DD).']];
                    }
                    $updates['due_date'] = $dueDateRaw !== '' ? $dueDateRaw : null;
                }

                $res = $db->updateDebt($id, $updates, $formatNow());
                if ($res['error'] === 'amount_below_paid') {
                    $paidFmt = number_format((int) ($res['paid_amount'] ?? 0), 0, ',', '.');
                    return [
                        'status' => 400,
                        'data' => [
                            'error' => "Số tiền gốc không thể nhỏ hơn tổng số tiền đã trả ({$paidFmt} ₫).",
                        ],
                    ];
                }

                return [
                    'status' => 200,
                    'data' => [
                        'item' => $res['item'],
                        'summary' => $db->getDebtSummary(),
                    ],
                ];
            }

            if ($method === 'DELETE') {
                $deleted = $db->deleteDebt($id);
                if (!$deleted) {
                    return ['status' => 404, 'data' => ['error' => 'Không tìm thấy khoản nợ.']];
                }
                return [
                    'status' => 200,
                    'data' => [
                        'deleted' => true,
                        'summary' => $db->getDebtSummary(),
                    ],
                ];
            }
        }

        // GET /ai/status — AI configuration & financial snapshot for the selected month
        if ($method === 'GET' && $route === '/ai/status') {
            $month = trim((string) ($query['month'] ?? date('Y-m', $nowTs)));
            if (preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tham số month phải có định dạng YYYY-MM.']];
            }
            $bankAccountId = $lockedBankId !== '' ? $lockedBankId : trim((string) ($query['bank_account_id'] ?? ''));
            $summary = $db->getMonthSummary($month, $bankAccountId, $lockedBankId !== '');
            $debtSummary = $db->getDebtSummary();

            return [
                'status' => 200,
                'data' => [
                    'configured' => !empty($config['has_ai_config']),
                    'model' => (string) ($config['ai_model'] ?? 'claude-sonnet-5-5'),
                    'month' => $month,
                    'totals' => $summary['totals'],
                    'categories' => $summary['categories'],
                    'debt_summary' => $debtSummary,
                ],
            ];
        }

        // POST /ai/analyze — Generate structured spending & savings analysis for a month
        if ($method === 'POST' && $route === '/ai/analyze') {
            $month = trim((string) ($body['month'] ?? date('Y-m', $nowTs)));
            if (preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tham số month phải có định dạng YYYY-MM.']];
            }

            $ai = $aiClient ?? new AiClient(
                (string) ($config['ai_api_url'] ?? 'https://modelapi.vn/v1/chat/completions'),
                (string) ($config['ai_api_key'] ?? ''),
                (string) ($config['ai_model'] ?? 'claude-sonnet-5-5')
            );

            $bankAccountId = $lockedBankId !== '' ? $lockedBankId : trim((string) ($body['bank_account_id'] ?? ''));
            $monthSummary = $db->getMonthSummary($month, $bankAccountId, $lockedBankId !== '');

            $prevTs = strtotime($month . '-01 -1 month');
            $prevMonth = $prevTs !== false ? date('Y-m', $prevTs) : '';
            $prevSummary = $prevMonth !== ''
                ? $db->getMonthSummary($prevMonth, $bankAccountId, $lockedBankId !== '')
                : [];

            $recentTxs = $db->listTransactions([
                'month' => $month,
                'bankAccountId' => $bankAccountId,
                'includeManual' => $lockedBankId !== '',
                'limit' => 50,
            ]);
            $debtData = $db->listDebts(['status' => 'open', 'limit' => 20]);
            $savingsBankId = trim((string) ($config['savings_bank_account_id'] ?? ''));
            $aiExtra = [
                'savings' => $db->getSavingsOverview($savingsBankId),
                'paylater' => $db->listPaylaterPlans('open', date('Y-m-d', $nowTs)),
                'budgets' => $db->listBudgetsWithProgress($month, $bankAccountId, $lockedBankId !== ''),
                'networth' => $db->getNetWorthOverview($savingsBankId, $lockedBankId),
            ];

            $context = AiClient::buildFinancialContext(
                $month,
                $monthSummary,
                $prevSummary,
                $recentTxs,
                $debtData['summary'],
                $debtData['items'],
                $aiExtra
            );

            $systemPrompt = implode("\n", [
                'Bạn là Trợ lý Tài chính cá nhân thông minh trong ứng dụng KN Finance.',
                'Hãy phân tích dữ liệu chi tiêu, thu nhập và sổ nợ thực tế của người dùng bằng tiếng Việt ngắn gọn, dễ hiểu, thực tế và mang tính hành động cao.',
                'Quy tắc bắt buộc:',
                '- Chỉ sử dụng số liệu có trong dữ liệu cung cấp, không tự bịa con số.',
                '- Trình bày rõ ràng thành 4 mục ngắn gọn bằng gạch đầu dòng:',
                '  1. Đánh giá dòng tiền tháng (tỷ lệ chi/thu, so sánh tháng trước nếu có).',
                '  2. Điểm nóng chi tiêu (top danh mục tốn tiền nhất & khoản đáng chú ý).',
                '  3. Cân đối Sổ nợ (phải thu vs phải trả so với dòng tiền hiện tại).',
                '  4. 3 hành động tiết kiệm cụ thể cho phần còn lại của tháng (có con số VNĐ gợi ý).',
                '- Không dùng bảng markdown phức tạp; ưu tiên gạch đầu dòng ngắn gọn.',
            ]);

            $aiRes = $ai->chat([
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => "Hãy phân tích tình hình tài chính tháng {$month} của tôi dựa trên dữ liệu sau:\n\n{$context}"],
            ], 0.4, 1400);

            return [
                'status' => 200,
                'data' => [
                    'month' => $month,
                    'model' => $aiRes['model'],
                    'analysis' => $aiRes['content'],
                    'totals' => $monthSummary['totals'],
                    'debt_summary' => $debtData['summary'],
                    'generated_at' => $formatNow(),
                ],
            ];
        }

        // POST /ai/chat — Conversational financial advisor grounded in real month + debt data
        if ($method === 'POST' && $route === '/ai/chat') {
            $month = trim((string) ($body['month'] ?? date('Y-m', $nowTs)));
            if (preg_match($monthRe, $month) !== 1) {
                return ['status' => 400, 'data' => ['error' => 'Tham số month phải có định dạng YYYY-MM.']];
            }

            $rawMessages = $body['messages'] ?? null;
            if (!is_array($rawMessages) || count($rawMessages) === 0) {
                return ['status' => 400, 'data' => ['error' => 'Vui lòng nhập nội dung câu hỏi cho trợ lý AI.']];
            }

            // Sanitize & cap conversation history (last 10 turns)
            $cleanMessages = [];
            foreach (array_slice($rawMessages, -10) as $msg) {
                if (!is_array($msg)) {
                    continue;
                }
                $role = strtolower(trim((string) ($msg['role'] ?? '')));
                $content = trim((string) ($msg['content'] ?? ''));
                if (($role === 'user' || $role === 'assistant') && $content !== '') {
                    $cleanMessages[] = [
                        'role' => $role,
                        'content' => mb_substr($content, 0, 1500, 'UTF-8'),
                    ];
                }
            }

            if (count($cleanMessages) === 0 || $cleanMessages[count($cleanMessages) - 1]['role'] !== 'user') {
                return ['status' => 400, 'data' => ['error' => 'Tin nhắn cuối cùng phải là câu hỏi của bạn.']];
            }

            $ai = $aiClient ?? new AiClient(
                (string) ($config['ai_api_url'] ?? 'https://modelapi.vn/v1/chat/completions'),
                (string) ($config['ai_api_key'] ?? ''),
                (string) ($config['ai_model'] ?? 'claude-sonnet-5-5')
            );

            $bankAccountId = $lockedBankId !== '' ? $lockedBankId : trim((string) ($body['bank_account_id'] ?? ''));
            $monthSummary = $db->getMonthSummary($month, $bankAccountId, $lockedBankId !== '');

            $prevTs = strtotime($month . '-01 -1 month');
            $prevMonth = $prevTs !== false ? date('Y-m', $prevTs) : '';
            $prevSummary = $prevMonth !== ''
                ? $db->getMonthSummary($prevMonth, $bankAccountId, $lockedBankId !== '')
                : [];

            $recentTxs = $db->listTransactions([
                'month' => $month,
                'bankAccountId' => $bankAccountId,
                'includeManual' => $lockedBankId !== '',
                'limit' => 50,
            ]);
            $debtData = $db->listDebts(['status' => 'open', 'limit' => 20]);
            $savingsBankId = trim((string) ($config['savings_bank_account_id'] ?? ''));
            $aiExtra = [
                'savings' => $db->getSavingsOverview($savingsBankId),
                'paylater' => $db->listPaylaterPlans('open', date('Y-m-d', $nowTs)),
                'budgets' => $db->listBudgetsWithProgress($month, $bankAccountId, $lockedBankId !== ''),
                'networth' => $db->getNetWorthOverview($savingsBankId, $lockedBankId),
            ];

            $context = AiClient::buildFinancialContext(
                $month,
                $monthSummary,
                $prevSummary,
                $recentTxs,
                $debtData['summary'],
                $debtData['items'],
                $aiExtra
            );

            $systemPrompt = implode("\n", [
                'Bạn là Trợ lý Tài chính cá nhân trong ứng dụng KN Finance.',
                'Trả lời bằng tiếng Việt thân thiện, súc tích, đi thẳng vào vấn đề, bám sát dữ liệu thực tế bên dưới.',
                'Không bịa số liệu; nếu thiếu thông tin (ví dụ giao dịch chưa gắn lý do), hãy nhắc người dùng.',
                '',
                $context,
            ]);

            $payloadMessages = array_merge(
                [['role' => 'system', 'content' => $systemPrompt]],
                $cleanMessages
            );

            $aiRes = $ai->chat($payloadMessages, 0.5, 1200);

            return [
                'status' => 200,
                'data' => [
                    'month' => $month,
                    'model' => $aiRes['model'],
                    'reply' => $aiRes['content'],
                    'replied_at' => $formatNow(),
                ],
            ];
        }

        return ['status' => 404, 'data' => ['error' => 'API endpoint không tồn tại.']];
    } catch (AiClientException $e) {
        return [
            'status' => $e->getHttpStatus(),
            'data' => [
                'error' => $e->getMessage(),
                'code' => $e->getErrorCode(),
            ],
        ];
    } catch (OneSignalException $e) {
        return [
            'status' => $e->getHttpStatus(),
            'data' => [
                'error' => $e->getMessage(),
                'code' => $e->getErrorCode(),
            ],
        ];
    } catch (SepayClientException $e) {
        return [
            'status' => $e->getHttpStatus(),
            'data' => [
                'error' => $e->getMessage(),
                'code' => $e->getErrorCode(),
                'retry_after' => $e->getRetryAfter(),
            ],
        ];
    } catch (Throwable $e) {
        // Never leak stack traces, DB paths, or secrets
        error_log('[kn-finance-php] internal_error route=' . $route);
        return [
            'status' => 500,
            'data' => [
                'error' => 'Đã xảy ra lỗi nội bộ trên máy chủ. Vui lòng thử lại.',
                'code' => 'INTERNAL_ERROR',
            ],
        ];
    }
}

// Execute HTTP entrypoint only when invoked directly via web server (not included by CLI tests)
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');

    $config = loadAppConfig(__DIR__);
    $db = new FinanceDb((string) $config['db_path']);
    $sepayClient = new SepayClient(
        (string) $config['sepay_base_url'],
        (string) $config['sepay_api_key']
    );

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    // Support method override for restricted shared-hosting firewalls if needed
    if ($method === 'POST' && !empty($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'])) {
        $override = strtoupper(trim((string) $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']));
        if (in_array($override, ['PATCH', 'PUT', 'DELETE'], true)) {
            $method = $override;
        }
    }

    $route = (string) ($_GET['route'] ?? '');
    if ($route === '') {
        $pathInfo = (string) ($_SERVER['PATH_INFO'] ?? '');
        $route = $pathInfo !== '' ? $pathInfo : '/';
    }
    $normRoute = '/' . ltrim(trim($route), '/');
    $normRoute = rtrim($normRoute, '/') ?: '/';

    // Download endpoints (CSV export & SQLite DB backup)
    if ($method === 'GET' && $normRoute === '/export/csv') {
        $month = trim((string) ($_GET['month'] ?? date('Y-m')));
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            http_response_code(400);
            echo json_encode(['error' => 'Tham số month phải có định dạng YYYY-MM.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $lockedId = trim((string) ($config['default_bank_account_id'] ?? ''));
        $items = $db->listTransactions([
            'month' => $month,
            'bankAccountId' => $lockedId,
            'includeManual' => $lockedId !== '',
            'limit' => 500,
        ]);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="kn-finance-' . $month . '.csv"');
        echo buildTransactionsCsv($items);
        exit;
    }

    if ($method === 'GET' && $normRoute === '/backup/sqlite') {
        $dbFile = (string) ($config['db_path'] ?? '');
        if ($dbFile === '' || $dbFile === ':memory:' || !is_file($dbFile) || !is_readable($dbFile)) {
            http_response_code(404);
            echo json_encode(['error' => 'Không tìm thấy file cơ sở dữ liệu để sao lưu.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $filename = 'kn-finance-backup-' . date('Ymd-His') . '.sqlite';
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . (string) filesize($dbFile));
        readfile($dbFile);
        exit;
    }

    $rawBody = file_get_contents('php://input');
    $rawBodyStr = is_string($rawBody) ? $rawBody : '';
    $body = [];
    if (trim($rawBodyStr) !== '') {
        $decoded = json_decode($rawBodyStr, true);
        if (is_array($decoded)) {
            $body = $decoded;
        }
    }

    $reqHeaders = [];
    if (function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $hk => $hv) {
            $reqHeaders[strtolower((string) $hk)] = (string) $hv;
        }
    }
    if (!isset($reqHeaders['authorization'])) {
        $authVal = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if ($authVal !== '') {
            $reqHeaders['authorization'] = $authVal;
        }
    }
    if (!isset($reqHeaders['x-sepay-signature']) && !empty($_SERVER['HTTP_X_SEPAY_SIGNATURE'])) {
        $reqHeaders['x-sepay-signature'] = (string) $_SERVER['HTTP_X_SEPAY_SIGNATURE'];
    }
    if (!isset($reqHeaders['x-sepay-timestamp']) && !empty($_SERVER['HTTP_X_SEPAY_TIMESTAMP'])) {
        $reqHeaders['x-sepay-timestamp'] = (string) $_SERVER['HTTP_X_SEPAY_TIMESTAMP'];
    }

    $response = handleApiRequest($method, $route, $_GET, $body, $config, $db, $sepayClient, null, null, null, $reqHeaders, $rawBodyStr);
    http_response_code($response['status']);
    echo json_encode($response['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
