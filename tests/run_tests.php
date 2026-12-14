<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/api.php';
require_once dirname(__DIR__) . '/cron_sync_remind.php';

$passed = 0;
$failed = 0;

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ' — expected: ' . json_encode($expected, JSON_UNESCAPED_UNICODE)
            . ', got: ' . json_encode($actual, JSON_UNESCAPED_UNICODE)
        );
    }
}

function runTest(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "ok {$passed} - {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "not ok - {$name}: {$e->getMessage()}\n";
    }
}

function makeTestConfig(array $overrides = []): array
{
    return array_merge([
        'root_dir' => dirname(__DIR__),
        'db_path' => ':memory:',
        'sepay_env' => 'production',
        'sepay_base_url' => 'https://userapi.sepay.vn/v2',
        'sepay_api_key' => 'test-secret-key',
        'has_sepay_api_key' => true,
        'default_bank_account_id' => '',
        'auto_sync_on_reload' => true,
        'auto_sync_cooldown_seconds' => 15,
        'auto_sync_days' => 30,
    ], $overrides);
}

// Test 1: Fail-closed when API key is missing
runTest('SePay client fails closed when API key is missing', function (): void {
    $client = new SepayClient(
        'https://userapi.sepay.vn/v2',
        '',
        0,
        1,
        function (): array {
            throw new RuntimeException('HTTP must not be invoked without API key');
        }
    );

    $caught = null;
    try {
        $client->fetchTransactions();
    } catch (SepayClientException $e) {
        $caught = $e;
    }

    assertSameValue(true, $caught !== null, 'Expected SepayClientException');
    assertSameValue('MISSING_API_KEY', $caught->getErrorCode(), 'Error code');
    assertSameValue(503, $caught->getHttpStatus(), 'HTTP status');
});

// Test 2: Retry HTTP 429 respecting Retry-After
runTest('SePay client retries HTTP 429 respecting Retry-After header', function (): void {
    $calls = 0;
    $sleeps = [];

    $client = new SepayClient(
        'https://userapi.sepay.vn/v2',
        'dummy-key',
        0,
        2,
        function (string $url) use (&$calls): array {
            $calls++;
            if ($calls === 1) {
                return [
                    'status' => 429,
                    'headers' => ['Retry-After' => '2'],
                    'body' => '{"error_code":"rate_limited"}',
                ];
            }
            return [
                'status' => 200,
                'headers' => [],
                'body' => json_encode([
                    'status' => 'success',
                    'data' => [
                        [
                            'id' => 'uuid-tx-1',
                            'transaction_date' => '2026-12-03 09:15:00',
                            'account_number' => '0123456789',
                            'bank_account_id' => 'mb-uuid',
                            'bank_brand_name' => 'MBBank',
                            'transfer_type' => 'out',
                            'amount_in' => 0,
                            'amount_out' => 65000,
                            'accumulated' => 1500000,
                            'transaction_content' => 'CAFE SANG',
                            'reference_number' => 'FT261203001',
                        ],
                    ],
                    'meta' => ['has_more' => false, 'current_page' => 1, 'page_count' => 1],
                ]),
            ];
        },
        function (int $ms) use (&$sleeps): void {
            $sleeps[] = $ms;
        }
    );

    $res = $client->fetchTransactions();
    assertSameValue(2, $calls, 'Total HTTP attempts');
    assertSameValue([2000], $sleeps, 'Backoff sleep ms');
    assertSameValue(1, count($res['transactions']), 'Transaction count');
    assertSameValue(65000, $res['transactions'][0]['amount'], 'Amount integer VND');
    assertSameValue('6789', $res['transactions'][0]['account_last4'], 'Masked last 4 digits');
});

// Test 3: Account masking & dropping holder name
runTest('Bank account normalization masks number and drops holder name', function (): void {
    $acc = SepayClient::normalizeBankAccount([
        'id' => 'mb-uuid',
        'account_holder_name' => 'NGUYEN VAN A',
        'account_number' => '09001122331108',
        'bank_short_name' => 'MBBank',
        'accumulated' => 5000000,
        'active' => 1,
    ]);

    assertSameValue('1108', $acc['account_last4'], 'Last 4 digits');
    assertSameValue(false, array_key_exists('account_number', $acc), 'No raw account_number');
    assertSameValue(false, array_key_exists('account_holder_name', $acc), 'No holder name');
});

// Test 4: Deduplication, preserving spending reason, and protecting SePay delete
runTest('POST /sepay/sync deduplicates IDs and preserves user spending reasons', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig();

    $client = new SepayClient(
        'https://userapi.sepay.vn/v2',
        'dummy-key',
        0,
        1,
        function (string $url): array {
            if (str_contains($url, '/bank-accounts')) {
                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => json_encode([
                        'status' => 'success',
                        'data' => [
                            [
                                'id' => 'mb-uuid',
                                'account_number' => '00001108',
                                'bank_short_name' => 'MBBank',
                                'label' => 'MB Chi tiêu cá nhân',
                                'accumulated' => 2000000,
                                'active' => 1,
                            ],
                        ],
                        'meta' => ['has_more' => false],
                    ]),
                ];
            }
            return [
                'status' => 200,
                'headers' => [],
                'body' => json_encode([
                    'status' => 'success',
                    'data' => [
                        [
                            'id' => 'sepay-uuid-100',
                            'transaction_date' => '2026-12-03 11:00:00',
                            'account_number' => '00001108',
                            'bank_account_id' => 'mb-uuid',
                            'bank_brand_name' => 'MBBank',
                            'transfer_type' => 'out',
                            'amount_in' => 0,
                            'amount_out' => 120000,
                            'accumulated' => 2000000,
                            'transaction_content' => 'CK COM TRUA',
                            'reference_number' => 'REF100',
                        ],
                    ],
                    'meta' => ['has_more' => false],
                ]),
            ];
        }
    );

    $sync1 = handleApiRequest('POST', '/sepay/sync', [], ['date_from' => '2026-12-01', 'date_to' => '2026-12-31'], $config, $db, $client, 1796276000);
    assertSameValue(200, $sync1['status'], 'Sync 1 status');
    assertSameValue(1, $sync1['data']['inserted'], 'Sync 1 inserted');

    $list = handleApiRequest('GET', '/transactions', ['day' => '2026-12-03'], [], $config, $db, $client, 1796276000);
    $txId = $list['data']['items'][0]['id'];

    $patch = handleApiRequest('PATCH', "/transactions/{$txId}", [], [
        'reason' => 'Ăn trưa văn phòng',
        'category' => 'Ăn uống',
        'amount' => 99999999,
    ], $config, $db, $client, 1796276000);
    assertSameValue('Ăn trưa văn phòng', $patch['data']['item']['reason'], 'Updated reason');
    assertSameValue(120000, $patch['data']['item']['amount'], 'Bank amount immutable');

    $sync2 = handleApiRequest('POST', '/sepay/sync', [], ['date_from' => '2026-12-01', 'date_to' => '2026-12-31'], $config, $db, $client, 1796276000);
    assertSameValue(0, $sync2['data']['inserted'], 'Sync 2 deduped');
    assertSameValue(1, $sync2['data']['skipped'], 'Sync 2 skipped');

    $del = handleApiRequest('DELETE', "/transactions/{$txId}", [], [], $config, $db, $client, 1796276000);
    assertSameValue(409, $del['status'], 'SePay record protected from deletion');
});

// Test 5: Auto-sync cooldown on rapid reloads + manual sync bypass
runTest('Auto-sync respects reload cooldown while manual sync bypasses it', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig(['auto_sync_cooldown_seconds' => 15]);
    $txCalls = 0;

    $client = new SepayClient(
        'https://userapi.sepay.vn/v2',
        'dummy-key',
        0,
        1,
        function (string $url) use (&$txCalls): array {
            if (str_contains($url, '/transactions')) {
                $txCalls++;
            }
            return [
                'status' => 200,
                'headers' => [],
                'body' => json_encode(['status' => 'success', 'data' => [], 'meta' => ['has_more' => false]]),
            ];
        }
    );

    // First auto reload at t=1000 -> executes
    $r1 = handleApiRequest('POST', '/sepay/sync', [], ['auto' => true], $config, $db, $client, 1000);
    assertSameValue(false, $r1['data']['skipped_cooldown'], 'First auto-sync runs');
    assertSameValue(1, $txCalls, 'Calls after first auto-sync');

    // Rapid reload 5s later -> skipped by cooldown
    $r2 = handleApiRequest('POST', '/sepay/sync', [], ['auto' => true], $config, $db, $client, 1005);
    assertSameValue(true, $r2['data']['skipped_cooldown'], 'Rapid reload skipped by cooldown');
    assertSameValue(10, $r2['data']['retry_in_seconds'], 'Remaining cooldown seconds');
    assertSameValue(1, $txCalls, 'No upstream call during cooldown');

    // Manual sync during cooldown -> bypasses cooldown
    $r3 = handleApiRequest('POST', '/sepay/sync', [], ['auto' => false], $config, $db, $client, 1006);
    assertSameValue(false, $r3['data']['skipped_cooldown'], 'Manual sync bypasses cooldown');
    assertSameValue(2, $txCalls, 'Manual sync executed');

    // Auto reload after cooldown (t=1020) -> executes again
    $r4 = handleApiRequest('POST', '/sepay/sync', [], ['auto' => true], $config, $db, $client, 1020);
    assertSameValue(false, $r4['data']['skipped_cooldown'], 'Auto-sync runs after cooldown');
    assertSameValue(3, $txCalls, 'Auto-sync executed after cooldown');
});

// Test 6: Single-account lock mode + manual cash CRUD
runTest('Single-account lock mode isolates MBBank while keeping manual expenses visible', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig(['default_bank_account_id' => 'mb-uuid']);
    $capturedQuery = '';

    $client = new SepayClient(
        'https://userapi.sepay.vn/v2',
        'dummy-key',
        0,
        1,
        function (string $url) use (&$capturedQuery): array {
            if (str_contains($url, '/bank-accounts')) {
                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => json_encode([
                        'status' => 'success',
                        'data' => [
                            ['id' => 'mb-uuid', 'account_number' => '00001108', 'bank_short_name' => 'MBBank', 'active' => 1],
                            ['id' => 'tp-uuid', 'account_number' => '00005275', 'bank_short_name' => 'TPBank', 'active' => 1],
                        ],
                        'meta' => ['has_more' => false],
                    ]),
                ];
            }
            $capturedQuery = $url;
            return [
                'status' => 200,
                'headers' => [],
                'body' => json_encode(['status' => 'success', 'data' => [], 'meta' => ['has_more' => false]]),
            ];
        }
    );

    // Seed both accounts' transactions directly
    $db->insertSepayTransactions([
        [
            'sepay_id' => 'mb-1',
            'bank_account_id' => 'mb-uuid',
            'bank_brand_name' => 'MBBank',
            'account_last4' => '1108',
            'transfer_type' => 'out',
            'amount' => 50000,
            'transaction_date' => '2026-12-03 09:00:00',
            'tx_day' => '2026-12-03',
            'transaction_content' => 'MB CAFE',
        ],
        [
            'sepay_id' => 'tp-1',
            'bank_account_id' => 'tp-uuid',
            'bank_brand_name' => 'TPBank',
            'account_last4' => '5275',
            'transfer_type' => 'out',
            'amount' => 888000,
            'transaction_date' => '2026-12-03 08:00:00',
            'tx_day' => '2026-12-03',
            'transaction_content' => 'TP OTHER',
        ],
    ]);

    // Refresh accounts -> only MBBank returned
    $accRes = handleApiRequest('GET', '/sepay/accounts', ['refresh' => '1'], [], $config, $db, $client);
    assertSameValue(1, count($accRes['data']['accounts']), 'Only locked account returned');
    assertSameValue('mb-uuid', $accRes['data']['accounts'][0]['id'], 'Locked account ID');

    // Sync request trying to pass tp-uuid still locks to mb-uuid
    handleApiRequest('POST', '/sepay/sync', [], ['bank_account_id' => 'tp-uuid'], $config, $db, $client);
    assertSameValue(true, str_contains($capturedQuery, 'bank_account_id=mb-uuid'), 'Sync URL forced to mb-uuid');

    // Reject float amount on manual create
    $bad = handleApiRequest('POST', '/transactions', [], [
        'transfer_type' => 'out',
        'amount' => 12.5,
        'reason' => 'Float test',
    ], $config, $db, $client);
    assertSameValue(400, $bad['status'], 'Float amount rejected');

    // Create manual cash expense
    $manual = handleApiRequest('POST', '/transactions', [], [
        'transfer_type' => 'out',
        'amount' => 25000,
        'transaction_date' => '2026-12-03 12:30:00',
        'reason' => 'Gửi xe',
        'category' => 'Di chuyển',
    ], $config, $db, $client);
    assertSameValue(201, $manual['status'], 'Manual expense created');

    // Calendar totals = MBBank (50k) + manual (25k) = 75k (excludes TPBank 888k)
    $cal = handleApiRequest('GET', '/calendar', ['month' => '2026-12'], [], $config, $db, $client);
    assertSameValue(75000, $cal['data']['totals']['total_out'], 'Calendar excludes unlocked bank');
});

// Test 7: Cron sync sends instant push on new tx, repeats after 1 hour if forgotten, stops once annotated
runTest('Cron sync notifies immediately on new tx, reminds every 1 hour, stops once classified', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig([
        'default_bank_account_id' => 'mb-uuid',
        'app_public_url' => 'https://knf.example.com',
        'onesignal_app_id' => 'os-app-uuid',
        'onesignal_rest_api_key' => 'os-secret-key',
        'has_onesignal_config' => true,
        'remind_interval_minutes' => 60,
        'remind_quiet_start' => null,
        'remind_quiet_end' => null,
    ]);

    $sentPushes = [];
    $oneSignal = new OneSignalClient(
        'os-app-uuid',
        'os-secret-key',
        'https://api.onesignal.com/notifications',
        function (string $url, array $headers, string $body) use (&$sentPushes): array {
            $sentPushes[] = json_decode($body, true);
            return ['status' => 200, 'body' => '{"id":"notif-1"}'];
        }
    );

    $sepayClient = new SepayClient(
        'https://userapi.sepay.vn/v2',
        'dummy-key',
        0,
        1,
        function (): array {
            return [
                'status' => 200,
                'headers' => [],
                'body' => json_encode([
                    'status' => 'success',
                    'data' => [
                        [
                            'id' => 'mb-tx-new-1',
                            'transaction_date' => '2026-12-03 14:00:00',
                            'account_number' => '00001108',
                            'bank_account_id' => 'mb-uuid',
                            'bank_brand_name' => 'MBBank',
                            'transfer_type' => 'out',
                            'amount_in' => 0,
                            'amount_out' => 45000,
                            'accumulated' => 1000000,
                            'transaction_content' => 'CAFE CHIEU',
                            'reference_number' => 'FT99',
                        ],
                    ],
                    'meta' => ['has_more' => false],
                ]),
            ];
        }
    );

    $t0 = strtotime('2026-12-03 14:01:00');

    // Run 1: New transaction arrives -> immediate push!
    $r1 = runSyncAndRemind($config, $db, $sepayClient, $oneSignal, $t0);
    assertSameValue('notified_new_tx', $r1['action'], 'Instant notification on new tx');
    assertSameValue(true, $r1['notified'], 'Notified flag true');
    assertSameValue(1, count($sentPushes), '1 push sent');
    assertSameValue('https://knf.example.com/?filter=unannotated', $sentPushes[0]['url'], 'Deep link URL');

    // Run 2: 30 minutes later, still forgotten -> waiting_interval (no spam)
    $r2 = runSyncAndRemind($config, $db, $sepayClient, $oneSignal, $t0 + 1800);
    assertSameValue('waiting_interval', $r2['action'], 'Waits before 60 min elapsed');
    assertSameValue(1, count($sentPushes), 'Still 1 push');

    // Run 3: 60 minutes later, still forgotten -> hourly reminder sent!
    $r3 = runSyncAndRemind($config, $db, $sepayClient, $oneSignal, $t0 + 3600);
    assertSameValue('notified_reminder', $r3['action'], 'Hourly reminder sent');
    assertSameValue(2, count($sentPushes), '2 pushes total');

    // User annotates the transaction reason
    $txs = $db->listTransactions(['day' => '2026-12-03']);
    $db->updateTransaction($txs[0]['id'], ['reason' => 'Cà phê chiều', 'category' => 'Ăn uống']);

    // Run 4: Next cron run -> zero unannotated, no push!
    $r4 = runSyncAndRemind($config, $db, $sepayClient, $oneSignal, $t0 + 7200);
    assertSameValue('none_pending', $r4['action'], 'Stops notifying once classified');
    assertSameValue(2, count($sentPushes), 'No extra push sent');
});

// Test 8: /notifications/test fails closed without OneSignal config
runTest('POST /notifications/test fails closed without OneSignal credentials', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig(['onesignal_app_id' => '', 'onesignal_rest_api_key' => '', 'has_onesignal_config' => false]);
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'dummy-key');

    $res = handleApiRequest('POST', '/notifications/test', [], [], $config, $db, $sepayClient);
    assertSameValue(503, $res['status'], 'Fails closed with 503');
    assertSameValue('MISSING_ONESIGNAL_CONFIG', $res['data']['code'], 'Error code');
});

// Test 9: Custom & preset notifications send, validate URL, and write audit logs
runTest('POST /notifications/send supports custom & all presets and records logs', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig([
        'app_public_url' => 'https://knf.kntech.co',
        'onesignal_app_id' => 'os-app-uuid',
        'onesignal_rest_api_key' => 'os-secret-key',
        'has_onesignal_config' => true,
    ]);
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'dummy-key');

    $sent = [];
    $oneSignal = new OneSignalClient(
        'os-app-uuid',
        'os-secret-key',
        'https://api.onesignal.com/notifications',
        function (string $url, array $headers, string $body) use (&$sent): array {
            $sent[] = json_decode($body, true);
            return ['status' => 200, 'body' => '{"id":"notif-' . count($sent) . '"}'];
        }
    );

    // Reject javascript: URL
    $badUrl = handleApiRequest('POST', '/notifications/send', [], [
        'mode' => 'custom',
        'title' => 'Test',
        'message' => 'Hello',
        'url' => 'javascript:alert(1)',
    ], $config, $db, $sepayClient, null, $oneSignal);
    assertSameValue(400, $badUrl['status'], 'Reject unsafe URL scheme');

    // Send custom notification
    $custom = handleApiRequest('POST', '/notifications/send', [], [
        'mode' => 'custom',
        'title' => 'Tự nhập KNF',
        'message' => 'Nhớ ghi lý do chi tiêu tối nay!',
        'url' => 'https://knf.kntech.co/?filter=unannotated',
    ], $config, $db, $sepayClient, null, $oneSignal);
    assertSameValue(200, $custom['status'], 'Custom send ok');
    assertSameValue('notif-1', $custom['data']['provider_id'], 'Provider id returned');

    // Send preset notification
    $preset = handleApiRequest('POST', '/notifications/send', [], [
        'mode' => 'preset',
        'preset' => 'hourly_reminder',
    ], $config, $db, $sepayClient, null, $oneSignal);
    assertSameValue(200, $preset['status'], 'Preset send ok');
    assertSameValue('preset_hourly_reminder', $preset['data']['kind'], 'Preset kind');

    // Verify logs endpoint returns both entries
    $logsRes = handleApiRequest('GET', '/notifications/logs', [], [], $config, $db, $sepayClient, null, $oneSignal);
    assertSameValue(200, $logsRes['status'], 'Logs status');
    assertSameValue(2, count($logsRes['data']['logs']), '2 notification logs stored');
    assertSameValue('preset_hourly_reminder', $logsRes['data']['logs'][0]['kind'], 'Latest log first');
    assertSameValue('custom', $logsRes['data']['logs'][1]['kind'], 'Previous custom log');
});

// Test 10: Debts CRUD, partial payments, overpayment rejection, quick settle, and payment deletion reopen
runTest('Debts API supports two-way debts, partial payments, quick settle, and reopen on payment delete', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig();
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'dummy-key');

    // Reject invalid direction
    $badDir = handleApiRequest('POST', '/debts', [], [
        'direction' => 'unknown',
        'person_name' => 'Minh Anh',
        'amount' => 500000,
    ], $config, $db, $sepayClient);
    assertSameValue(400, $badDir['status'], 'Reject invalid direction');

    // Create receivable (Người khác nợ tôi)
    $recRes = handleApiRequest('POST', '/debts', [], [
        'direction' => 'receivable',
        'person_name' => 'Minh Anh',
        'amount' => 1000000,
        'reason' => 'Ứng tiền ăn nhóm',
        'debt_date' => '2026-12-01 12:00:00',
    ], $config, $db, $sepayClient);
    assertSameValue(201, $recRes['status'], 'Create receivable status');
    $recId = $recRes['data']['item']['id'];
    assertSameValue(1000000, $recRes['data']['item']['remaining_amount'], 'Initial remaining');
    assertSameValue('open', $recRes['data']['item']['status'], 'Initial status open');

    // Create payable (Tôi nợ người khác)
    $payRes = handleApiRequest('POST', '/debts', [], [
        'direction' => 'payable',
        'person_name' => 'Quốc Bảo',
        'amount' => 400000,
        'reason' => 'Mượn tiền đổ xăng',
        'debt_date' => '2026-12-02 18:30:00',
    ], $config, $db, $sepayClient);
    assertSameValue(201, $payRes['status'], 'Create payable status');
    $payId = $payRes['data']['item']['id'];

    // Partial payment 1: 300,000 on receivable
    $p1 = handleApiRequest('POST', "/debts/{$recId}/payments", [], [
        'amount' => 300000,
        'paid_at' => '2026-12-03 10:00:00',
        'note' => 'Chuyển khoản đợt 1',
    ], $config, $db, $sepayClient);
    assertSameValue(201, $p1['status'], 'Partial payment 1 ok');
    assertSameValue(300000, $p1['data']['item']['paid_amount'], 'Paid amount after p1');
    assertSameValue(700000, $p1['data']['item']['remaining_amount'], 'Remaining after p1');
    assertSameValue('open', $p1['data']['item']['status'], 'Still open after partial');

    // Reject overpayment (> 700,000)
    $over = handleApiRequest('POST', "/debts/{$recId}/payments", [], [
        'amount' => 700001,
        'paid_at' => '2026-12-03 11:00:00',
    ], $config, $db, $sepayClient);
    assertSameValue(400, $over['status'], 'Reject overpayment');

    // Reject reducing debt amount below paid_amount (300,000)
    $belowPaid = handleApiRequest('PATCH', "/debts/{$recId}", [], [
        'amount' => 250000,
    ], $config, $db, $sepayClient);
    assertSameValue(400, $belowPaid['status'], 'Reject amount below already paid');

    // Quick settle remaining 700,000
    $settle = handleApiRequest('POST', "/debts/{$recId}/payments", [], [
        'settle_all' => true,
        'paid_at' => '2026-12-04 09:00:00',
        'note' => 'Tất toán nhanh',
    ], $config, $db, $sepayClient);
    assertSameValue(201, $settle['status'], 'Quick settle ok');
    assertSameValue(1000000, $settle['data']['item']['paid_amount'], 'Paid equals total');
    assertSameValue(0, $settle['data']['item']['remaining_amount'], 'Remaining is zero');
    assertSameValue('settled', $settle['data']['item']['status'], 'Status becomes settled');
    $settlePaymentId = $settle['data']['payment']['id'];

    // Summary check: receivable_remaining=0, payable_remaining=400000, net=-400000
    assertSameValue(0, $settle['data']['summary']['receivable_remaining'], 'Receivable remaining 0');
    assertSameValue(400000, $settle['data']['summary']['payable_remaining'], 'Payable remaining 400k');
    assertSameValue(-400000, $settle['data']['summary']['net_balance'], 'Net balance -400k');
    assertSameValue(1, $settle['data']['summary']['open_count'], '1 open debt');
    assertSameValue(1, $settle['data']['summary']['settled_count'], '1 settled debt');

    // Delete the settlement payment -> debt must automatically reopen
    $delPay = handleApiRequest('DELETE', "/debts/{$recId}/payments/{$settlePaymentId}", [], [], $config, $db, $sepayClient);
    assertSameValue(200, $delPay['status'], 'Delete payment ok');
    assertSameValue('open', $delPay['data']['item']['status'], 'Debt reopened after deleting payment');
    assertSameValue(700000, $delPay['data']['item']['remaining_amount'], 'Remaining restored to 700k');

    // Filter GET /debts by direction and search query
    $filtered = handleApiRequest('GET', '/debts', ['direction' => 'payable', 'q' => 'Bảo'], [], $config, $db, $sepayClient);
    assertSameValue(200, $filtered['status'], 'List filtered debts ok');
    assertSameValue(1, $filtered['data']['total'], '1 matching payable');
    assertSameValue($payId, $filtered['data']['items'][0]['id'], 'Matched payable id');

    // Delete debt removes it cleanly
    $delDebt = handleApiRequest('DELETE', "/debts/{$payId}", [], [], $config, $db, $sepayClient);
    assertSameValue(200, $delDebt['status'], 'Delete debt ok');
    assertSameValue(0, $delDebt['data']['summary']['payable_remaining'], 'Payable remaining after delete');

    // Verify transactions table remained completely untouched (0 rows)
    assertSameValue(0, count($db->listTransactions()), 'Transactions table untouched by debts');
});

// Test 11: Manual debt creation sends OneSignal push and handles push failures gracefully
runTest('POST /debts sends OneSignal push notification and logs audit entry', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig([
        'app_public_url' => 'https://knf.example.com',
        'onesignal_app_id' => 'os-app-uuid',
        'onesignal_rest_api_key' => 'os-secret-key',
        'has_onesignal_config' => true,
    ]);
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'dummy-key');

    $sent = [];
    $oneSignal = new OneSignalClient(
        'os-app-uuid',
        'os-secret-key',
        'https://api.onesignal.com/notifications',
        function (string $url, array $headers, string $body) use (&$sent): array {
            $sent[] = json_decode($body, true);
            return ['status' => 200, 'body' => '{"id":"debt-notif-1"}'];
        }
    );

    $res = handleApiRequest('POST', '/debts', [], [
        'direction' => 'receivable',
        'person_name' => 'Hải Nam',
        'amount' => 350000,
        'reason' => 'Ứng tiền vé xem phim',
    ], $config, $db, $sepayClient, null, $oneSignal);

    assertSameValue(201, $res['status'], 'Debt created');
    assertSameValue(true, $res['data']['notification']['sent'], 'Debt push sent');
    assertSameValue(1, count($sent), '1 push sent');
    assertSameValue('https://knf.example.com/debts.php', $sent[0]['url'], 'Deep link to debts.php');
    assertSameValue(true, str_contains($sent[0]['contents']['vi'], 'Hải Nam nợ bạn 350.000 ₫'), 'Push content includes person and amount');

    $logs = $db->listNotificationLogs(5);
    assertSameValue('debt_created', $logs[0]['kind'], 'Logged kind debt_created');
    assertSameValue('sent', $logs[0]['status'], 'Logged status sent');

    // If OneSignal returns 500, debt is still created and failure is logged
    $failingOs = new OneSignalClient(
        'os-app-uuid',
        'os-secret-key',
        'https://api.onesignal.com/notifications',
        fn (): array => ['status' => 500, 'body' => 'upstream error']
    );
    $res2 = handleApiRequest('POST', '/debts', [], [
        'direction' => 'payable',
        'person_name' => 'Tuấn',
        'amount' => 120000,
    ], $config, $db, $sepayClient, null, $failingOs);

    assertSameValue(201, $res2['status'], 'Debt still created when push fails');
    assertSameValue(false, $res2['data']['notification']['sent'], 'Notification marked not sent');
    $logs2 = $db->listNotificationLogs(5);
    assertSameValue('failed', $logs2[0]['status'], 'Failed push logged');
});

// Test 12: POST /sepay/sync pushes immediately on new tx and avoids duplicate pushes
runTest('POST /sepay/sync sends OneSignal push when new transactions are inserted', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig([
        'app_public_url' => 'https://knf.example.com',
        'onesignal_app_id' => 'os-app-uuid',
        'onesignal_rest_api_key' => 'os-secret-key',
        'has_onesignal_config' => true,
        'auto_sync_cooldown_seconds' => 0,
    ]);

    $sent = [];
    $oneSignal = new OneSignalClient(
        'os-app-uuid',
        'os-secret-key',
        'https://api.onesignal.com/notifications',
        function (string $url, array $headers, string $body) use (&$sent): array {
            $sent[] = json_decode($body, true);
            return ['status' => 200, 'body' => '{"id":"sync-notif-1"}'];
        }
    );

    $sepayClient = new SepayClient(
        'https://userapi.sepay.vn/v2',
        'dummy-key',
        0,
        1,
        function (string $url): array {
            if (str_contains($url, '/bank-accounts')) {
                return ['status' => 200, 'headers' => [], 'body' => '{"status":"success","data":[]}'];
            }
            return [
                'status' => 200,
                'headers' => [],
                'body' => json_encode([
                    'status' => 'success',
                    'data' => [
                        [
                            'id' => 'sync-tx-100',
                            'transaction_date' => '2026-12-04 14:20:00',
                            'account_number' => '00001108',
                            'bank_account_id' => 'mb-uuid',
                            'bank_brand_name' => 'MBBank',
                            'transfer_type' => 'out',
                            'amount_in' => 0,
                            'amount_out' => 95000,
                            'accumulated' => 2000000,
                            'transaction_content' => 'GRABFOOD TRUA',
                            'reference_number' => 'FT100',
                        ],
                    ],
                    'meta' => ['has_more' => false],
                ]),
            ];
        }
    );

    // First sync inserts 1 new tx -> sends 1 push
    $r1 = handleApiRequest('POST', '/sepay/sync', [], ['auto' => true], $config, $db, $sepayClient, null, $oneSignal);
    assertSameValue(200, $r1['status'], 'Sync 1 ok');
    assertSameValue(1, $r1['data']['inserted'], '1 inserted');
    assertSameValue(true, $r1['data']['notified'], 'Notified true');
    assertSameValue(1, count($sent), '1 push sent');
    assertSameValue('KN Finance · -95.000 ₫', $sent[0]['headings']['vi'], 'Push title has amount');

    // Second sync finds only duplicate -> no push
    $r2 = handleApiRequest('POST', '/sepay/sync', [], ['auto' => true], $config, $db, $sepayClient, null, $oneSignal);
    assertSameValue(200, $r2['status'], 'Sync 2 ok');
    assertSameValue(0, $r2['data']['inserted'], '0 inserted on repeat');
    assertSameValue(false, $r2['data']['notified'], 'No duplicate push');
    assertSameValue(1, count($sent), 'Still 1 push total');
});

// Test 13: AI advisor endpoints fail closed without key, anonymize context, and support analyze + chat
runTest('AI endpoints fail closed without key and support analyze & chat with anonymized context', function (): void {
    $db = new FinanceDb(':memory:');
    $configNoKey = makeTestConfig([
        'ai_api_url' => 'https://modelapi.vn/v1/chat/completions',
        'ai_api_key' => '',
        'ai_model' => 'claude-sonnet-5-5',
        'has_ai_config' => false,
    ]);
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'dummy-key');

    // Fail closed when AI_API_KEY is missing
    $missing = handleApiRequest('POST', '/ai/analyze', [], ['month' => '2026-12'], $configNoKey, $db, $sepayClient);
    assertSameValue(503, $missing['status'], 'Missing AI key returns 503');
    assertSameValue('MISSING_AI_CONFIG', $missing['data']['code'], 'Error code MISSING_AI_CONFIG');

    // Seed a transaction & an open debt
    $db->insertSepayTransactions([[
        'sepay_id' => 'ai-tx-1',
        'bank_account_id' => 'mb-uuid',
        'bank_brand_name' => 'MBBank',
        'account_last4' => '1108',
        'transfer_type' => 'out',
        'amount' => 150000,
        'accumulated' => 5000000,
        'transaction_date' => '2026-12-04 12:00:00',
        'tx_day' => '2026-12-04',
        'transaction_content' => 'SECRET_ACC_99998888',
        'reference_number' => 'REF_SECRET_777',
        'payment_code' => '',
        'reason' => 'Ăn trưa nhóm',
        'category' => 'Ăn uống',
        'note' => '',
    ]]);
    $db->createDebt([
        'direction' => 'payable',
        'person_name' => 'Quốc Bảo',
        'amount' => 500000,
        'reason' => 'Mượn đóng tiền nhà',
        'note' => '',
        'debt_date' => '2026-12-02 10:00:00',
    ]);

    $capturedPayloads = [];
    $aiClient = new AiClient(
        'https://modelapi.vn/v1/chat/completions',
        'test-ai-key',
        'claude-sonnet-5-5',
        function (string $url, array $headers, string $body) use (&$capturedPayloads): array {
            $capturedPayloads[] = json_decode($body, true);
            return [
                'status' => 200,
                'body' => json_encode([
                    'model' => 'claude-sonnet-5-5',
                    'choices' => [
                        ['message' => ['role' => 'assistant', 'content' => '**Đánh giá:** Chi tiêu hợp lý, nên tiết kiệm thêm 20%.']],
                    ],
                ]),
            ];
        }
    );

    $configWithKey = makeTestConfig([
        'ai_api_url' => 'https://modelapi.vn/v1/chat/completions',
        'ai_api_key' => 'test-ai-key',
        'ai_model' => 'claude-sonnet-5-5',
        'has_ai_config' => true,
    ]);

    // GET /ai/status
    $st = handleApiRequest('GET', '/ai/status', ['month' => '2026-12'], [], $configWithKey, $db, $sepayClient, null, null, $aiClient);
    assertSameValue(200, $st['status'], 'AI status ok');
    assertSameValue(true, $st['data']['configured'], 'AI configured true');
    assertSameValue(150000, $st['data']['totals']['total_out'], 'Month total out in status');

    // POST /ai/analyze
    $an = handleApiRequest('POST', '/ai/analyze', [], ['month' => '2026-12'], $configWithKey, $db, $sepayClient, null, null, $aiClient);
    assertSameValue(200, $an['status'], 'AI analyze ok');
    assertSameValue('claude-sonnet-5-5', $an['data']['model'], 'Model returned');
    assertSameValue(true, str_contains($an['data']['analysis'], 'tiết kiệm'), 'Analysis content returned');

    // Verify account/reference secrets were NOT leaked into prompt
    $sentUserPrompt = $capturedPayloads[0]['messages'][1]['content'];
    assertSameValue(false, str_contains($sentUserPrompt, 'SECRET_ACC_99998888'), 'Raw bank content not leaked');
    assertSameValue(false, str_contains($sentUserPrompt, 'REF_SECRET_777'), 'Reference number not leaked');
    assertSameValue(true, str_contains($sentUserPrompt, 'Ăn trưa nhóm'), 'Spending reason included');
    assertSameValue(true, str_contains($sentUserPrompt, 'Quốc Bảo'), 'Open debt included');

    // POST /ai/chat
    $chat = handleApiRequest('POST', '/ai/chat', [], [
        'month' => '2026-12',
        'messages' => [
            ['role' => 'user', 'content' => 'Tháng này nên tiết kiệm thế nào?'],
        ],
    ], $configWithKey, $db, $sepayClient, null, null, $aiClient);
    assertSameValue(200, $chat['status'], 'AI chat ok');
    assertSameValue(true, str_contains($chat['data']['reply'], 'Đánh giá'), 'Chat reply returned');
});

// Phase 1 Test A: exclude_from_stats removes internal transfers from month totals
runTest('Phase 1: exclude_from_stats excludes internal transfers from calendar totals', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig();
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'test', 0, 0);

    $t1 = handleApiRequest('POST', '/transactions', [], [
        'transfer_type' => 'out',
        'amount' => 100000,
        'transaction_date' => '2026-12-10 09:00:00',
        'reason' => 'Ăn sáng',
        'category' => 'Ăn uống',
    ], $config, $db, $sepayClient);
    assertSameValue(201, $t1['status'], 'Normal tx created');

    $t2 = handleApiRequest('POST', '/transactions', [], [
        'transfer_type' => 'out',
        'amount' => 5000000,
        'transaction_date' => '2026-12-10 10:00:00',
        'reason' => 'Chuyển sang TK tiết kiệm TPBank',
        'category' => 'Chuyển khoản',
        'exclude_from_stats' => true,
    ], $config, $db, $sepayClient);
    assertSameValue(201, $t2['status'], 'Excluded tx created');
    assertSameValue(1, $t2['data']['item']['exclude_from_stats'], 'Flag saved as 1');

    $cal = handleApiRequest('GET', '/calendar', ['month' => '2026-12'], [], $config, $db, $sepayClient);
    assertSameValue(200, $cal['status'], 'Calendar ok');
    assertSameValue(100000, $cal['data']['totals']['total_out'], 'Excluded tx not counted in total_out');
    assertSameValue(1, $cal['data']['totals']['excluded_count'], 'Excluded count tracked');
    assertSameValue(2, $cal['data']['totals']['total_count'], 'Total tx count still 2');

    // Toggle exclude off via PATCH
    $patch = handleApiRequest('PATCH', '/transactions/' . $t2['data']['item']['id'], [], [
        'exclude_from_stats' => false,
    ], $config, $db, $sepayClient);
    assertSameValue(200, $patch['status'], 'Patch exclude ok');
    assertSameValue(0, $patch['data']['item']['exclude_from_stats'], 'Flag toggled to 0');

    $cal2 = handleApiRequest('GET', '/calendar', ['month' => '2026-12'], [], $config, $db, $sepayClient);
    assertSameValue(5100000, $cal2['data']['totals']['total_out'], 'Now counted in total_out');
});

// Phase 1 Test B: category_rules auto-categorize on SePay insert & retroactive apply
runTest('Phase 1: category_rules auto-categorize new SePay tx and apply retroactively', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig();
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'test', 0, 0);

    // Pre-existing unannotated transaction before rule exists
    $db->insertSepayTransactions([
        [
            'sepay_id' => 'sp-old-1',
            'bank_account_id' => 'mb-1',
            'bank_brand_name' => 'MBBank',
            'account_last4' => '1108',
            'transfer_type' => 'out',
            'amount' => 45000,
            'transaction_date' => '2026-12-09 08:00:00',
            'tx_day' => '2026-12-09',
            'transaction_content' => 'THANH TOAN GRAB BIKE',
        ],
    ]);

    // Create 2 rules
    $r1 = handleApiRequest('POST', '/rules', [], [
        'keyword' => 'GRAB|XANHSM',
        'transfer_type' => 'out',
        'category' => 'Di chuyển',
        'default_reason' => 'Đặt xe công nghệ',
    ], $config, $db, $sepayClient);
    assertSameValue(201, $r1['status'], 'Rule 1 created');

    $r2 = handleApiRequest('POST', '/rules', [], [
        'keyword' => 'TPBANK',
        'transfer_type' => 'out',
        'category' => 'Chuyển khoản',
        'default_reason' => 'Chuyển quỹ tiết kiệm TPBank',
        'exclude_from_stats' => true,
    ], $config, $db, $sepayClient);
    assertSameValue(201, $r2['status'], 'Rule 2 created');

    // Retroactive apply to existing unannotated tx
    $apply = handleApiRequest('POST', '/rules/apply', [], [], $config, $db, $sepayClient);
    assertSameValue(200, $apply['status'], 'Rules apply ok');
    assertSameValue(1, $apply['data']['updated'], '1 existing tx updated');

    // New SePay insert should auto-apply rule 2
    $ins = $db->insertSepayTransactions([
        [
            'sepay_id' => 'sp-new-2',
            'bank_account_id' => 'mb-1',
            'bank_brand_name' => 'MBBank',
            'account_last4' => '1108',
            'transfer_type' => 'out',
            'amount' => 2000000,
            'transaction_date' => '2026-12-10 10:00:00',
            'tx_day' => '2026-12-10',
            'transaction_content' => 'CK SANG TPBANK TIET KIEM',
        ],
    ]);
    assertSameValue(1, $ins['inserted'], '1 new tx inserted');
    assertSameValue(1, $ins['auto_categorized'], '1 new tx auto-categorized');

    $txs = $db->listTransactions(['month' => '2026-12']);
    assertSameValue('Chuyển quỹ tiết kiệm TPBank', $txs[0]['reason'], 'Reason auto-filled');
    assertSameValue(1, $txs[0]['exclude_from_stats'], 'Exclude auto-flagged');
    assertSameValue('Di chuyển', $txs[1]['category'], 'Retroactive category applied');
});

// Phase 1 Test C: Debt due_date reminder + linking debt_payment to transaction_id
runTest('Phase 1: Debt due_date cron reminder and transaction_id link with dedupe', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig([
        'onesignal_app_id' => 'os-app',
        'onesignal_rest_api_key' => 'os-key',
        'has_onesignal_config' => true,
        'has_sepay_api_key' => false,
        'app_public_url' => 'https://knf.example.com',
    ]);
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', '', 0, 0);

    // Create a debt due in 2 days (today = 2026-12-10)
    $dRes = handleApiRequest('POST', '/debts', [], [
        'direction' => 'receivable',
        'person_name' => 'Minh Anh',
        'amount' => 500000,
        'debt_date' => '2026-12-01 10:00:00',
        'due_date' => '2026-12-12',
        'reason' => 'Ứng tiền ăn tối',
    ], $config, $db, $sepayClient);
    assertSameValue(201, $dRes['status'], 'Debt with due_date created');
    assertSameValue('2026-12-12', $dRes['data']['item']['due_date'], 'due_date persisted');
    $debtId = $dRes['data']['item']['id'];

    // Create a transaction to link as partial payment
    $txRes = handleApiRequest('POST', '/transactions', [], [
        'transfer_type' => 'in',
        'amount' => 200000,
        'transaction_date' => '2026-12-10 11:00:00',
        'reason' => 'Minh Anh trả đợt 1',
        'category' => 'Thu nhập',
    ], $config, $db, $sepayClient);
    $txId = $txRes['data']['item']['id'];

    $payRes = handleApiRequest('POST', "/debts/{$debtId}/payments", [], [
        'amount' => 200000,
        'paid_at' => '2026-12-10 11:00:00',
        'note' => 'Trả đợt 1',
        'transaction_id' => $txId,
    ], $config, $db, $sepayClient);
    assertSameValue(201, $payRes['status'], 'Linked payment created');
    assertSameValue($txId, $payRes['data']['payment']['transaction_id'], 'transaction_id saved');

    // Duplicate link of same transaction to same debt must fail 409
    $dupRes = handleApiRequest('POST', "/debts/{$debtId}/payments", [], [
        'amount' => 100000,
        'paid_at' => '2026-12-10 12:00:00',
        'transaction_id' => $txId,
    ], $config, $db, $sepayClient);
    assertSameValue(409, $dupRes['status'], 'Duplicate tx link rejected');

    // Cron debt due reminder fires once per day
    $pushed = [];
    $oneSignal = new OneSignalClient(
        'os-app',
        'os-key',
        'https://api.onesignal.com/notifications',
        function (string $url, array $headers, string $body) use (&$pushed): array {
            $pushed[] = json_decode($body, true);
            return ['status' => 200, 'body' => '{"id":"notif-due-1"}'];
        }
    );
    $nowTs = strtotime('2026-12-10 14:00:00');
    $c1 = runSyncAndRemind($config, $db, $sepayClient, $oneSignal, $nowTs);
    assertSameValue(true, $c1['debt_due_notified'], 'First cron notifies due debt');
    assertSameValue(1, count($pushed), '1 push sent');

    // Running again same day does not spam
    $c2 = runSyncAndRemind($config, $db, $sepayClient, $oneSignal, $nowTs + 3600);
    assertSameValue(false, $c2['debt_due_notified'], 'Second cron same day skips debt reminder');
    assertSameValue(1, count($pushed), 'Still 1 push total');
});

// Phase 2 Test: Budgets, Recurring Bills & Multi-Month Analytics
runTest('Phase 2: Budgets progress, copy-prev, recurring bills and multi-month analytics', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig();
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'test', 0, 0);

    // Spend 900k on Ăn uống in 2026-12 and 400k in 2026-11
    handleApiRequest('POST', '/transactions', [], [
        'transfer_type' => 'out',
        'amount' => 900000,
        'transaction_date' => '2026-12-05 12:00:00',
        'reason' => 'Ăn uống tháng 12',
        'category' => 'Ăn uống',
    ], $config, $db, $sepayClient);
    handleApiRequest('POST', '/transactions', [], [
        'transfer_type' => 'out',
        'amount' => 400000,
        'transaction_date' => '2026-11-15 12:00:00',
        'reason' => 'Ăn uống tháng 11',
        'category' => 'Ăn uống',
    ], $config, $db, $sepayClient);

    // Set 1M budget -> 90% warning
    $b1 = handleApiRequest('POST', '/budgets', [], [
        'year_month' => '2026-12',
        'category' => 'Ăn uống',
        'limit_amount' => 1000000,
    ], $config, $db, $sepayClient);
    assertSameValue(201, $b1['status'], 'Budget created');

    $bList = handleApiRequest('GET', '/budgets', ['month' => '2026-12'], [], $config, $db, $sepayClient);
    assertSameValue(200, $bList['status'], 'Budgets list ok');
    assertSameValue('warning', $bList['data']['items'][0]['status'], '90% triggers warning');
    assertSameValue(900000, $bList['data']['items'][0]['spent_amount'], 'Spent matches');

    // Copy budgets to 2027-01
    $cp = handleApiRequest('POST', '/budgets/copy-prev', [], ['year_month' => '2027-01'], $config, $db, $sepayClient);
    assertSameValue(1, $cp['data']['copied'], 'Copied 1 budget to next month');

    // Recurring bill
    $bill = handleApiRequest('POST', '/bills', [], [
        'title' => 'Tiền mạng FPT',
        'amount' => 250000,
        'category' => 'Hóa đơn',
        'due_day' => 12,
    ], $config, $db, $sepayClient);
    assertSameValue(201, $bill['status'], 'Bill created');
    $billId = $bill['data']['item']['id'];

    $mark = handleApiRequest('POST', "/bills/{$billId}/status", [], [
        'year_month' => '2026-12',
        'status' => 'paid',
        'paid_amount' => 250000,
    ], $config, $db, $sepayClient);
    assertSameValue(200, $mark['status'], 'Bill marked paid');

    // Analytics 6 months
    $an = handleApiRequest('GET', '/analytics', ['month' => '2026-12', 'months' => 6], [], $config, $db, $sepayClient);
    assertSameValue(200, $an['status'], 'Analytics ok');
    assertSameValue(6, count($an['data']['months']), '6 months returned');
    assertSameValue(500000, $an['data']['category_comparison'][0]['diff'], 'MoM diff is +500k');
});

// Phase 3A Test: TPBank Savings Fund sync & saving goals allocations
runTest('Phase 3A: TPBank savings sync isolates from MBBank and manages saving jars', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig([
        'default_bank_account_id' => 'mb-uuid',
        'savings_bank_account_id' => 'tpb-uuid',
    ]);

    $sepayClient = new SepayClient(
        'https://userapi.sepay.vn/v2',
        'test-key',
        0,
        1,
        function (string $url): array {
            if (str_contains($url, '/bank-accounts')) {
                return [
                    'status' => 200,
                    'headers' => [],
                    'body' => json_encode([
                        'status' => 'success',
                        'data' => [
                            [
                                'id' => 'tpb-uuid',
                                'bank_short_name' => 'TPBank',
                                'account_number' => '000012345678',
                                'accumulated' => 15000000,
                                'active' => 1,
                            ],
                        ],
                        'meta' => ['has_more' => false],
                    ]),
                ];
            }
            return [
                'status' => 200,
                'headers' => [],
                'body' => json_encode([
                    'status' => 'success',
                    'data' => [
                        [
                            'id' => 'tpb-tx-1',
                            'transaction_date' => '2026-12-10 09:00:00',
                            'account_number' => '000012345678',
                            'bank_account_id' => 'tpb-uuid',
                            'bank_brand_name' => 'TPBank',
                            'transfer_type' => 'in',
                            'amount_in' => 5000000,
                            'amount_out' => 0,
                            'accumulated' => 15000000,
                            'transaction_content' => 'NAP TIET KIEM',
                        ],
                    ],
                    'meta' => ['has_more' => false],
                ]),
            ];
        }
    );

    $sync = handleApiRequest('POST', '/savings/sync', [], ['days' => 30], $config, $db, $sepayClient);
    assertSameValue(200, $sync['status'], 'TPBank sync ok');
    assertSameValue(1, $sync['data']['inserted'], '1 TPBank tx inserted');
    assertSameValue(15000000, $sync['data']['overview']['bank_balance'], 'TPBank balance synced');

    // Main MBBank calendar must NOT include TPBank transaction
    $cal = handleApiRequest('GET', '/calendar', ['month' => '2026-12'], [], $config, $db, $sepayClient);
    assertSameValue(0, $cal['data']['totals']['total_in'], 'Main calendar isolated from TPBank');

    // Create saving jar & allocate 5M
    $g = handleApiRequest('POST', '/savings/goals', [], [
        'name' => 'Quỹ khẩn cấp',
        'target_amount' => 20000000,
    ], $config, $db, $sepayClient);
    assertSameValue(201, $g['status'], 'Goal created');
    $goalId = $g['data']['item']['id'];

    $al = handleApiRequest('POST', "/savings/goals/{$goalId}/allocations", [], [
        'entry_type' => 'deposit',
        'amount' => 5000000,
        'note' => 'Trích tháng 12',
    ], $config, $db, $sepayClient);
    assertSameValue(201, $al['status'], 'Deposit added');
    assertSameValue(5000000, $al['data']['item']['current_amount'], 'Goal balance 5M');

    $ov = handleApiRequest('GET', '/savings/overview', [], [], $config, $db, $sepayClient);
    assertSameValue(10000000, $ov['data']['unallocated_balance'], '15M TPBank - 5M jar = 10M unallocated');
});

// Phase 3B Test: PayLater AI strict JSON image extraction, save & installment settlement
runTest('Phase 3B: PayLater AI strict JSON image parse, save to DB and settle installments', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig(['ai_api_key' => 'test-ai', 'has_ai_config' => true]);
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'test', 0, 0);

    $aiClient = new AiClient(
        'https://modelapi.vn/v1/chat/completions',
        'test-ai',
        'claude-sonnet-5-5',
        function (): array {
            // Simulate AI wrapping JSON in markdown fence
            $raw = "```json\n{\"provider\":\"SPayLater\",\"title\":\"Tai nghe Sony\",\"total_amount\":1500000,\"fee_amount\":45000,\"purchase_date\":\"2026-12-10\",\"installments\":[{\"period_no\":1,\"due_date\":\"2026-12-12\",\"amount\":750000,\"status\":\"pending\"},{\"period_no\":2,\"due_date\":\"2027-01-12\",\"amount\":750000,\"status\":\"pending\"}],\"confidence\":0.94,\"notes\":\"2 kỳ\"}\n```";
            return [
                'status' => 200,
                'body' => json_encode([
                    'model' => 'claude-sonnet-5-5',
                    'choices' => [['message' => ['role' => 'assistant', 'content' => $raw]]],
                ]),
            ];
        }
    );

    $fakeImg = 'data:image/jpeg;base64,' . base64_encode('fake-jpeg-bytes');
    $parseRes = handleApiRequest('POST', '/paylater/parse-image', [], [
        'image_data_url' => $fakeImg,
        'hint' => 'SPayLater 2 kỳ',
    ], $config, $db, $sepayClient, null, null, $aiClient);
    assertSameValue(200, $parseRes['status'], 'AI parse image ok');
    assertSameValue('SPayLater', $parseRes['data']['parsed']['provider'], 'Provider parsed');
    assertSameValue(2, count($parseRes['data']['parsed']['installments']), '2 installments parsed');

    // Save confirmed preview into DB
    $saveRes = handleApiRequest('POST', '/paylater/plans', [], [
        'provider' => $parseRes['data']['parsed']['provider'],
        'title' => $parseRes['data']['parsed']['title'],
        'total_amount' => $parseRes['data']['parsed']['total_amount'],
        'fee_amount' => $parseRes['data']['parsed']['fee_amount'],
        'purchase_date' => $parseRes['data']['parsed']['purchase_date'],
        'installments' => $parseRes['data']['parsed']['installments'],
        'raw_ai_json' => $parseRes['data']['raw_json'],
    ], $config, $db, $sepayClient);
    assertSameValue(201, $saveRes['status'], 'PayLater plan saved');
    $inst1 = $saveRes['data']['item']['installments'][0]['id'];
    $inst2 = $saveRes['data']['item']['installments'][1]['id'];

    // Mark both installments paid -> plan auto-settles
    $m1 = handleApiRequest('POST', "/paylater/installments/{$inst1}/status", [], ['status' => 'paid'], $config, $db, $sepayClient);
    assertSameValue('open', $m1['data']['item']['status'], 'Still open after 1/2');
    $m2 = handleApiRequest('POST', "/paylater/installments/{$inst2}/status", [], ['status' => 'paid'], $config, $db, $sepayClient);
    assertSameValue('settled', $m2['data']['item']['status'], 'Auto-settled after 2/2');
});

// Phase 3C Test: Custom categories, transaction tags & AI batch annotation suggestions
runTest('Phase 3C: Custom categories, tags and AI batch suggestions', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig(['ai_api_key' => 'test-ai', 'has_ai_config' => true]);
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'test', 0, 0);

    $catRes = handleApiRequest('POST', '/categories', [], ['name' => 'Thú cưng'], $config, $db, $sepayClient);
    assertSameValue(201, $catRes['status'], 'Custom category created');
    assertSameValue(true, in_array('Thú cưng', $catRes['data']['all'], true), 'Included in all categories');

    $txRes = handleApiRequest('POST', '/transactions', [], [
        'transfer_type' => 'out',
        'amount' => 300000,
        'transaction_date' => '2026-12-10 15:00:00',
        'reason' => 'Mua hạt cho mèo',
        'category' => 'Thú cưng',
        'tags' => '#pet #thang12',
    ], $config, $db, $sepayClient);
    assertSameValue(201, $txRes['status'], 'Tx with custom category & tags created');
    assertSameValue('Thú cưng', $txRes['data']['item']['category'], 'Custom category accepted');
    assertSameValue('#pet #thang12', $txRes['data']['item']['tags'], 'Tags persisted');
});

// Phase 4 Test A: Real-time SePay Webhook (API Key auth, dedupe, TPBank routing, OneSignal)
runTest('Phase 4: SePay Webhook verifies auth, dedupes, routes TPBank savings and notifies', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig([
        'default_bank_account_id' => 'mb-uuid',
        'savings_bank_account_id' => 'tpb-uuid',
        'sepay_webhook_api_key' => 'wh-secret-123',
        'onesignal_app_id' => 'os-app',
        'onesignal_rest_api_key' => 'os-key',
        'has_onesignal_config' => true,
        'app_public_url' => 'https://knf.example.com',
    ]);
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'test', 0, 0);

    $pushed = [];
    $os = new OneSignalClient(
        'os-app',
        'os-key',
        'https://api.onesignal.com/notifications',
        function (string $url, array $headers, string $body) use (&$pushed): array {
            $pushed[] = json_decode($body, true);
            return ['status' => 200, 'body' => '{"id":"wh-push-1"}'];
        }
    );

    $payload = [
        'id' => 998877,
        'gateway' => 'TPBank',
        'transactionDate' => '2026-12-12 10:30:00',
        'accountNumber' => '10004185275',
        'transferType' => 'in',
        'transferAmount' => 3000000,
        'accumulated' => 18000000,
        'content' => 'NAP QUY TIET KIEM',
        'referenceCode' => 'FT261212001',
    ];

    // Wrong auth -> 401
    $bad = handleApiRequest('POST', '/sepay/webhook', [], $payload, $config, $db, $sepayClient, null, $os, null, ['Authorization' => 'Apikey wrong']);
    assertSameValue(401, $bad['status'], 'Wrong webhook key rejected');

    // Valid auth -> 200, routed to TPBank savings, notified
    $ok = handleApiRequest('POST', '/sepay/webhook', [], $payload, $config, $db, $sepayClient, null, $os, null, ['Authorization' => 'Apikey wh-secret-123']);
    assertSameValue(200, $ok['status'], 'Valid webhook accepted');
    assertSameValue(true, $ok['data']['success'], 'success=true');
    assertSameValue(1, $ok['data']['inserted'], '1 tx inserted');
    assertSameValue(true, $ok['data']['is_savings'], 'Routed to TPBank savings');
    assertSameValue(1, count($pushed), 'OneSignal notified immediately');

    // Replay same id -> deduped, no duplicate push
    $dup = handleApiRequest('POST', '/sepay/webhook', [], $payload, $config, $db, $sepayClient, null, $os, null, ['Authorization' => 'Apikey wh-secret-123']);
    assertSameValue(200, $dup['status'], 'Replay returns 200');
    assertSameValue(0, $dup['data']['inserted'], 'Replay skipped');
    assertSameValue(1, count($pushed), 'No duplicate push');
});

// Phase 4 Test B: Net Worth (manual MBBank + Cash + TPBank + Debts - PayLater) & CSV Export
runTest('Phase 4: Net Worth overview, snapshots and UTF-8 BOM CSV export', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig(['savings_bank_account_id' => 'tpb-uuid']);
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'test', 0, 0);

    $db->upsertBankAccounts([[
        'id' => 'tpb-uuid',
        'bank_short_name' => 'TPBank',
        'account_last4' => '5275',
        'accumulated' => 10000000,
        'active' => 1,
    ]]);

    // Manual MBBank 5M (anchored at 2026-12-10 10:00:00) + Cash 1M = 6M; TPBank 10M => Assets 16M
    $bal = handleApiRequest('POST', '/networth/balances', [], [
        'mb_balance' => 5000000,
        'mb_anchor_at' => '2026-12-10 10:00:00',
        'cash_balance' => 1000000,
    ], $config, $db, $sepayClient);
    assertSameValue(200, $bal['status'], 'Balances saved');
    assertSameValue(16000000, $bal['data']['net_worth'], 'Net worth = 16M');

    // Insert 2 MBBank SePay txs after anchor (+1M in, -400k out => +600k live delta => MBBank 5.6M, Net worth 16.6M)
    $db->insertSepayTransactions([
        [
            'sepay_id' => 'mb-live-1',
            'bank_account_id' => '',
            'bank_brand_name' => 'MBBank',
            'account_last4' => '1108',
            'transfer_type' => 'in',
            'amount' => 1000000,
            'transaction_date' => '2026-12-11 09:00:00',
            'tx_day' => '2026-12-11',
            'transaction_content' => 'NHAN TIEN',
        ],
        [
            'sepay_id' => 'mb-live-2',
            'bank_account_id' => '',
            'bank_brand_name' => 'MBBank',
            'account_last4' => '1108',
            'transfer_type' => 'out',
            'amount' => 400000,
            'transaction_date' => '2026-12-12 09:00:00',
            'tx_day' => '2026-12-12',
            'transaction_content' => 'CHI TIEU',
        ],
    ]);

    $nwLive = handleApiRequest('GET', '/networth', [], [], $config, $db, $sepayClient);
    assertSameValue(5600000, $nwLive['data']['mb_balance'], 'Live MBBank balance = 5M + 1M - 400k');
    assertSameValue(600000, $nwLive['data']['mb_delta_since_anchor'], 'Delta since anchor = +600k');
    assertSameValue(2, $nwLive['data']['mb_tx_count_since_anchor'], '2 SePay txs since anchor');

    // Add 2M PayLater => Net worth = 16.6M - 2M = 14.6M
    $db->createPaylaterPlan([
        'provider' => 'SPayLater',
        'title' => 'Đơn test',
        'total_amount' => 2000000,
        'purchase_date' => '2026-12-12',
        'installments' => [['period_no' => 1, 'due_date' => '2027-01-12', 'amount' => 2000000, 'status' => 'pending']],
    ]);

    $snap = handleApiRequest('POST', '/networth/snapshot', [], ['snapshot_month' => '2026-12'], $config, $db, $sepayClient);
    assertSameValue(201, $snap['status'], 'Snapshot saved');
    assertSameValue(14600000, $snap['data']['net_worth'], 'Net worth after live MB + 2M paylater = 14.6M');
    assertSameValue(1, count($snap['data']['snapshots']), '1 monthly snapshot recorded');

    // CSV export UTF-8 BOM check
    $csv = buildTransactionsCsv([
        ['id' => 1, 'transaction_date' => '2026-12-12 09:00:00', 'transfer_type' => 'out', 'amount' => 50000, 'category' => 'Ăn uống', 'reason' => 'Phở bò', 'tags' => '#sang', 'note' => '', 'source' => 'manual', 'bank_brand_name' => 'Tiền mặt', 'transaction_content' => '', 'exclude_from_stats' => 0],
    ]);
    assertSameValue(true, str_starts_with($csv, "\xEF\xBB\xBF"), 'CSV starts with UTF-8 BOM');
    assertSameValue(true, str_contains($csv, 'Phở bò'), 'CSV contains Vietnamese text');
});

// Phase 4 Test C: Cron Weekly Digest & Expanded AI Context
runTest('Phase 4: Cron weekly digest on Sunday evening and expanded AI context', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig([
        'onesignal_app_id' => 'os-app',
        'onesignal_rest_api_key' => 'os-key',
        'has_onesignal_config' => true,
        'has_sepay_api_key' => false,
        'savings_bank_account_id' => 'tpb-uuid',
    ]);
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', '', 0, 0);

    $pushed = [];
    $os = new OneSignalClient(
        'os-app',
        'os-key',
        'https://api.onesignal.com/notifications',
        function (string $url, array $headers, string $body) use (&$pushed): array {
            $pushed[] = json_decode($body, true);
            return ['status' => 200, 'body' => '{"id":"wk-1"}'];
        }
    );

    // 2026-12-13 is a Sunday, 20:00
    $sundayTs = strtotime('2026-12-13 20:00:00');
    $res = runSyncAndRemind($config, $db, $sepayClient, $os, $sundayTs);
    assertSameValue(true, $res['weekly_digest_notified'], 'Weekly digest fires on Sunday >= 19:00');
    assertSameValue(1, count($pushed), '1 weekly push sent');

    // Expanded AI context includes TPBank, PayLater & Net Worth sections
    $ctx = AiClient::buildFinancialContext(
        '2026-12',
        $db->getMonthSummary('2026-12'),
        [],
        [],
        $db->getDebtSummary(),
        [],
        [
            'savings' => $db->getSavingsOverview('tpb-uuid'),
            'paylater' => $db->listPaylaterPlans('open'),
            'networth' => $db->getNetWorthOverview('tpb-uuid'),
        ]
    );
    assertSameValue(true, str_contains($ctx, 'QUỸ TIẾT KIỆM TPBANK'), 'AI context has TPBank');
    assertSameValue(true, str_contains($ctx, 'QUẢN LÝ TRẢ SAU'), 'AI context has PayLater');
    assertSameValue(true, str_contains($ctx, 'TỔNG TÀI SẢN RÒNG'), 'AI context has Net Worth');
});

// Phase 4 Test D: Cross-source dedupe between SePay Webhook (numeric ID) & SePay API v2 (UUID) + /sepay/dedupe
runTest('Phase 4: Cross-source dedupe prevents Webhook vs API v2 duplicates and /sepay/dedupe cleans old duplicates', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig([
        'default_bank_account_id' => 'mb-uuid',
        'sepay_webhook_api_key' => 'wh-key',
    ]);
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'test', 0, 0);

    // 1. Webhook arrives first with numeric ID "900123"
    $whRes = handleApiRequest('POST', '/sepay/webhook', [], [
        'id' => 900123,
        'gateway' => 'MBBank',
        'transactionDate' => '2026-12-13 10:00:00',
        'accountNumber' => '4523151108',
        'transferType' => 'out',
        'transferAmount' => 55000,
        'content' => 'MUA CAFE SANG',
        'referenceCode' => 'FT26347000111',
    ], $config, $db, $sepayClient, null, null, null, ['Authorization' => 'Apikey wh-key']);
    assertSameValue(200, $whRes['status'], 'Webhook ok');
    assertSameValue(1, $whRes['data']['inserted'], '1 row inserted from webhook');

    // User annotates the webhook row
    $txs1 = $db->listTransactions(['month' => '2026-12']);
    assertSameValue(1, count($txs1), 'Exactly 1 row');
    $db->updateTransaction($txs1[0]['id'], ['reason' => 'Cafe sáng với bạn', 'category' => 'Ăn uống']);

    // 2. API v2 Sync arrives later with UUID sepay_id for the exact same transfer
    $syncIns = $db->insertSepayTransactions([[
        'sepay_id' => 'aaaa1111-bbbb-2222-cccc-333344445555',
        'bank_account_id' => 'mb-uuid',
        'bank_brand_name' => 'MBBank',
        'account_last4' => '1108',
        'transfer_type' => 'out',
        'amount' => 55000,
        'transaction_date' => '2026-12-13 10:00:00',
        'tx_day' => '2026-12-13',
        'transaction_content' => 'MUA CAFE SANG',
        'reference_number' => 'FT26347000111',
    ]]);
    assertSameValue(0, $syncIns['inserted'], 'API v2 sync must NOT create duplicate');
    assertSameValue(1, $syncIns['skipped'], 'API v2 sync skipped duplicate');

    // Verify user reason is preserved and sepay_id was upgraded to canonical UUID
    $txs2 = $db->listTransactions(['month' => '2026-12']);
    assertSameValue(1, count($txs2), 'Still exactly 1 row');
    assertSameValue('Cafe sáng với bạn', $txs2[0]['reason'], 'Reason preserved');
    assertSameValue('aaaa1111-bbbb-2222-cccc-333344445555', $txs2[0]['sepay_id'], 'sepay_id upgraded to UUID');

    // 3. Dry-run & execute /sepay/dedupe returns 0 duplicates now
    $dedupeDry = handleApiRequest('POST', '/sepay/dedupe', [], ['dry_run' => true], $config, $db, $sepayClient);
    assertSameValue(0, $dedupeDry['data']['duplicates_found'], 'No duplicates left');
});

// Test 25: Recalculate ending balance (`accumulated`) for all past & current MBBank transactions from anchor
runTest('Phase 4: Recalculate ending balance for all past and current MBBank transactions', function (): void {
    $db = new FinanceDb(':memory:');
    $config = makeTestConfig([
        'default_bank_account_id' => 'mb-uuid',
        'savings_bank_account_id' => 'tpb-uuid',
        'sepay_webhook_api_key' => 'wh-key-25',
    ]);
    $sepayClient = new SepayClient('https://userapi.sepay.vn/v2', 'test-key', 0, 1);

    $db->upsertBankAccounts([
        [
            'id' => 'mb-uuid',
            'bank_short_name' => 'MBBank',
            'account_last4' => '1108',
            'accumulated' => 0,
            'active' => 1,
        ],
        [
            'id' => 'tpb-uuid',
            'bank_short_name' => 'TPBank',
            'account_last4' => '5275',
            'accumulated' => 9000000,
            'active' => 1,
        ],
    ]);

    // Insert 4 MBBank SePay txs (2 before anchor, 2 after anchor) + 1 TPBank tx + 1 Manual cash tx
    $db->insertSepayTransactions([
        [
            'sepay_id' => 'mb-past-1',
            'bank_account_id' => 'mb-uuid',
            'bank_brand_name' => 'MBBank',
            'account_last4' => '1108',
            'transfer_type' => 'in',
            'amount' => 1000000,
            'accumulated' => 0,
            'transaction_date' => '2026-12-08 08:00:00',
            'tx_day' => '2026-12-08',
            'transaction_content' => 'LUONG',
        ],
        [
            'sepay_id' => 'mb-past-2',
            'bank_account_id' => 'mb-uuid',
            'bank_brand_name' => 'MBBank',
            'account_last4' => '1108',
            'transfer_type' => 'out',
            'amount' => 200000,
            'accumulated' => 0,
            'transaction_date' => '2026-12-09 09:00:00',
            'tx_day' => '2026-12-09',
            'transaction_content' => 'AN TOI',
        ],
        [
            'sepay_id' => 'mb-fwd-1',
            'bank_account_id' => 'mb-uuid',
            'bank_brand_name' => 'MBBank',
            'account_last4' => '1108',
            'transfer_type' => 'out',
            'amount' => 300000,
            'accumulated' => 0,
            'transaction_date' => '2026-12-11 11:00:00',
            'tx_day' => '2026-12-11',
            'transaction_content' => 'MUA SAM',
        ],
        [
            'sepay_id' => 'mb-fwd-2',
            'bank_account_id' => 'mb-uuid',
            'bank_brand_name' => 'MBBank',
            'account_last4' => '1108',
            'transfer_type' => 'in',
            'amount' => 500000,
            'accumulated' => 0,
            'transaction_date' => '2026-12-12 12:00:00',
            'tx_day' => '2026-12-12',
            'transaction_content' => 'HOAN TIEN',
        ],
        [
            'sepay_id' => 'tpb-1',
            'bank_account_id' => 'tpb-uuid',
            'bank_brand_name' => 'TPBank',
            'account_last4' => '5275',
            'transfer_type' => 'in',
            'amount' => 1000000,
            'accumulated' => 9000000,
            'transaction_date' => '2026-12-10 09:00:00',
            'tx_day' => '2026-12-10',
            'transaction_content' => 'NAP QUY',
        ],
    ]);

    $manualTx = $db->createManualTransaction([
        'transfer_type' => 'out',
        'amount' => 50000,
        'transaction_date' => '2026-12-10 12:00:00',
        'reason' => 'Trà đá tiền mặt',
        'category' => 'Ăn uống',
    ]);

    // Before anchor is saved, POST /networth/recalculate-balances returns 400
    $noAnchor = handleApiRequest('POST', '/networth/recalculate-balances', [], [], $config, $db, $sepayClient);
    assertSameValue(400, $noAnchor['status'], 'Recalculate requires anchor first');

    // Save anchor: 5,000,000 at 2026-12-10 10:00:00
    // Expected ending balances:
    // - mb-past-2 (out 200k @ 12-09): 5,000,000
    // - mb-past-1 (in 1M @ 12-08):    5,200,000 (because 5,200,000 - 200,000 = 5,000,000)
    // - mb-fwd-1  (out 300k @ 12-11): 4,700,000
    // - mb-fwd-2  (in 500k @ 12-12):  5,200,000
    $saved = handleApiRequest('POST', '/networth/balances', [], [
        'mb_balance' => 5000000,
        'mb_anchor_at' => '2026-12-10 10:00:00',
        'cash_balance' => 200000,
    ], $config, $db, $sepayClient);
    assertSameValue(200, $saved['status'], 'Anchor saved');
    assertSameValue(4, $saved['data']['mb_recalculated_tx_count'], '4 MBBank txs recalculated');
    assertSameValue(4, $saved['data']['mb_recalculated_updated'], '4 MBBank txs updated');
    assertSameValue(5200000, $saved['data']['mb_balance'], 'Live MBBank balance = 5.2M');

    $bySepayId = [];
    foreach ($db->listTransactions(['month' => '2026-12']) as $t) {
        if ($t['sepay_id'] !== null) {
            $bySepayId[$t['sepay_id']] = $t;
        }
    }
    assertSameValue(5200000, $bySepayId['mb-past-1']['accumulated'], 'mb-past-1 ending balance = 5,200,000');
    assertSameValue(5000000, $bySepayId['mb-past-2']['accumulated'], 'mb-past-2 ending balance = 5,000,000');
    assertSameValue(4700000, $bySepayId['mb-fwd-1']['accumulated'], 'mb-fwd-1 ending balance = 4,700,000');
    assertSameValue(5200000, $bySepayId['mb-fwd-2']['accumulated'], 'mb-fwd-2 ending balance = 5,200,000');
    assertSameValue(9000000, $bySepayId['tpb-1']['accumulated'], 'TPBank accumulated must stay untouched');

    $manualAfter = $db->getTransactionById((int) $manualTx['id']);
    assertSameValue(null, $manualAfter['accumulated'], 'Manual cash tx accumulated must stay null');

    $mbAccs = $db->listBankAccounts('mb-uuid');
    assertSameValue(5200000, $mbAccs[0]['accumulated'], 'MBBank bank_accounts.accumulated updated to live balance');

    // New webhook tx arrives -> automatically gets ending balance 5,200,000 - 150,000 = 5,050,000
    $wh = handleApiRequest(
        'POST',
        '/sepay/webhook',
        [],
        [
            'id' => '99990001',
            'gateway' => 'MBBank',
            'accountNumber' => '0901231108',
            'transferType' => 'out',
            'transferAmount' => 150000,
            'accumulated' => 0,
            'transactionDate' => '2026-12-13 15:00:00',
            'content' => 'CAFE CHIEU',
            'referenceCode' => 'FT99990001',
        ],
        $config,
        $db,
        $sepayClient,
        null,
        null,
        null,
        ['authorization' => 'Apikey wh-key-25']
    );
    assertSameValue(200, $wh['status'], 'Webhook accepted');
    $txsAfterWh = $db->listTransactions(['day' => '2026-12-13']);
    assertSameValue(5050000, $txsAfterWh[0]['accumulated'], 'Webhook tx auto-computed ending balance = 5,050,000');

    // Dedicated POST /networth/recalculate-balances is idempotent (0 updated when already up-to-date)
    $recalcRes = handleApiRequest('POST', '/networth/recalculate-balances', [], [], $config, $db, $sepayClient);
    assertSameValue(200, $recalcRes['status'], 'Recalculate endpoint succeeds');
    assertSameValue(5, $recalcRes['data']['mb_recalculated_tx_count'], '5 total MBBank txs');
    assertSameValue(0, $recalcRes['data']['mb_recalculated_updated'], '0 rows needed update on idempotent rerun');
});

echo "\nSummary: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
