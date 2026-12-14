<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/config.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/sepay_client.php';
require_once __DIR__ . '/lib/onesignal_client.php';

function isWithinQuietHours(int $hour, ?int $quietStart, ?int $quietEnd): bool
{
    if ($quietStart === null || $quietEnd === null || $quietStart === $quietEnd) {
        return false;
    }
    if ($quietStart < $quietEnd) {
        return $hour >= $quietStart && $hour < $quietEnd;
    }
    // Overnight range e.g. 23 -> 7
    return $hour >= $quietStart || $hour < $quietEnd;
}

/**
 * Sync latest SePay transactions and send OneSignal push notification:
 * - Immediately when new unannotated transactions arrive (inserted > 0)
 * - Every REMIND_INTERVAL_MINUTES (default 60 min = 1 hour) while unannotated transactions remain
 *
 * @param array<string, mixed> $config
 * @return array<string, mixed>
 */
function runSyncAndRemind(
    array $config,
    FinanceDb $db,
    SepayClient $sepayClient,
    OneSignalClient $oneSignal,
    ?int $nowTimestamp = null
): array {
    $nowTs = $nowTimestamp ?? time();
    $lockedBankId = trim((string) ($config['default_bank_account_id'] ?? ''));

    // 1. Sync latest transactions from SePay API v2
    $inserted = 0;
    $fetched = 0;
    $insertedRows = [];
    if (!empty($config['has_sepay_api_key'])) {
        $result = $sepayClient->fetchTransactions([
            'bank_account_id' => $lockedBankId,
            'max_pages' => 3,
        ]);
        $fetched = count($result['transactions']);
        $insertRes = $db->insertSepayTransactions($result['transactions']);
        $inserted = $insertRes['inserted'];
        $insertedRows = $insertRes['inserted_rows'];
        if ($inserted > 0) {
            $savingsBankId = trim((string) ($config['savings_bank_account_id'] ?? ''));
            $db->recalculateMbRunningBalances($lockedBankId, $savingsBankId);
        }
        $db->setSyncState('last_sync_at', date('Y-m-d H:i:s', $nowTs));
    }

    // Helper: check open debts due within 3 days or overdue (max 1 reminder per day, respects quiet hours)
    $checkAndNotifyDueDebts = static function () use ($config, $db, $oneSignal, $nowTs): bool {
        if (!$oneSignal->isConfigured()) {
            return false;
        }
        $hour = (int) date('G', $nowTs);
        $quietStart = $config['remind_quiet_start'] ?? null;
        $quietEnd = $config['remind_quiet_end'] ?? null;
        if (isWithinQuietHours($hour, $quietStart, $quietEnd)) {
            return false;
        }

        $todayYmd = date('Y-m-d', $nowTs);
        $lastDebtRemind = $db->getSyncState('last_debt_remind_day');
        if ($lastDebtRemind !== null && $lastDebtRemind['value'] === $todayYmd) {
            return false;
        }

        $dueDebts = $db->listDueDebtsForReminder($todayYmd, 3);
        if (count($dueDebts) === 0) {
            return false;
        }

        $parts = [];
        foreach (array_slice($dueDebts, 0, 3) as $d) {
            $days = (int) ($d['days_until_due'] ?? 0);
            $when = $days < 0
                ? 'quá hạn ' . abs($days) . ' ngày'
                : ($days === 0 ? 'hôm nay' : "còn {$days} ngày");
            $rem = number_format((int) ($d['remaining_amount'] ?? 0), 0, ',', '.') . ' ₫';
            $parts[] = ($d['person_name'] ?? '') . " ({$rem}, {$when})";
        }
        $extra = count($dueDebts) > 3 ? ' và ' . (count($dueDebts) - 3) . ' khoản khác' : '';
        $title = 'KN Finance — Nhắc hạn sổ nợ';
        $message = 'Có ' . count($dueDebts) . ' khoản nợ đến hạn: ' . implode('; ', $parts) . $extra . '.';
        $appPublicUrl = trim((string) ($config['app_public_url'] ?? ''));
        $targetUrl = $appPublicUrl !== '' ? $appPublicUrl . '/debts.php' : '';

        try {
            $res = $oneSignal->sendPush($title, $message, $targetUrl);
            $db->setSyncState('last_debt_remind_day', $todayYmd);
            $db->logNotification([
                'kind' => 'cron_debt_due',
                'title' => $title,
                'message' => $message,
                'target_url' => $targetUrl,
                'status' => 'sent',
                'provider_id' => (string) ($res['id'] ?? ''),
                'created_at' => date('Y-m-d H:i:s', $nowTs),
            ]);
            return true;
        } catch (OneSignalException $pushErr) {
            $db->logNotification([
                'kind' => 'cron_debt_due',
                'title' => $title,
                'message' => $message,
                'target_url' => $targetUrl,
                'status' => 'failed',
                'error_text' => $pushErr->getMessage(),
                'created_at' => date('Y-m-d H:i:s', $nowTs),
            ]);
            return false;
        }
    };

    // Helper: check monthly budgets (>= 80% warning / >= 100% exceeded) & recurring bills due within 3 days
    $checkBudgetsAndBills = static function () use ($config, $db, $oneSignal, $nowTs, $lockedBankId): array {
        $result = ['budget_notified' => false, 'bill_notified' => false];
        if (!$oneSignal->isConfigured()) {
            return $result;
        }
        $hour = (int) date('G', $nowTs);
        if (isWithinQuietHours($hour, $config['remind_quiet_start'] ?? null, $config['remind_quiet_end'] ?? null)) {
            return $result;
        }

        $todayYmd = date('Y-m-d', $nowTs);
        $currentYm = date('Y-m', $nowTs);
        $appPublicUrl = trim((string) ($config['app_public_url'] ?? ''));
        $targetUrl = $appPublicUrl !== '' ? $appPublicUrl . '/budgets.php' : '';

        // 1) Budget threshold alerts (once per month+category+level)
        $budgets = $db->listBudgetsWithProgress($currentYm, $lockedBankId, $lockedBankId !== '');
        $alerts = [];
        $keysToMark = [];
        foreach ($budgets as $b) {
            if ($b['status'] !== 'warning' && $b['status'] !== 'exceeded') {
                continue;
            }
            $stateKey = 'budget_alert_' . $currentYm . '_' . md5((string) $b['category']) . '_' . $b['status'];
            if ($db->getSyncState($stateKey) !== null) {
                continue;
            }
            $alerts[] = sprintf('%s (%.0f%%)', (string) $b['category'], (float) $b['percent']);
            $keysToMark[] = $stateKey;
        }
        if (count($alerts) > 0) {
            $title = 'KN Finance — Cảnh báo ngân sách';
            $message = 'Ngân sách tháng ' . $currentYm . ' chạm ngưỡng: ' . implode(', ', array_slice($alerts, 0, 4)) . '.';
            try {
                $res = $oneSignal->sendPush($title, $message, $targetUrl);
                foreach ($keysToMark as $k) {
                    $db->setSyncState($k, $todayYmd);
                }
                $db->logNotification([
                    'kind' => 'cron_budget_alert',
                    'title' => $title,
                    'message' => $message,
                    'target_url' => $targetUrl,
                    'status' => 'sent',
                    'provider_id' => (string) ($res['id'] ?? ''),
                    'created_at' => date('Y-m-d H:i:s', $nowTs),
                ]);
                $result['budget_notified'] = true;
            } catch (OneSignalException $e) {
                $db->logNotification([
                    'kind' => 'cron_budget_alert',
                    'title' => $title,
                    'message' => $message,
                    'target_url' => $targetUrl,
                    'status' => 'failed',
                    'error_text' => $e->getMessage(),
                    'created_at' => date('Y-m-d H:i:s', $nowTs),
                ]);
            }
        }

        // 2) Recurring bills due within 3 days or overdue (once per day)
        $lastBillRemind = $db->getSyncState('last_bill_remind_day');
        if ($lastBillRemind === null || $lastBillRemind['value'] !== $todayYmd) {
            $bills = $db->listRecurringBillsForMonth($currentYm, $todayYmd);
            $dueBills = array_values(array_filter(
                $bills,
                static fn (array $b): bool => !empty($b['active']) && $b['month_status'] === 'pending' && ($b['due_state'] === 'due_soon' || $b['due_state'] === 'overdue')
            ));
            if (count($dueBills) > 0) {
                $parts = [];
                foreach (array_slice($dueBills, 0, 3) as $b) {
                    $parts[] = $b['title'] . ' (' . number_format((int) $b['amount'], 0, ',', '.') . ' ₫)';
                }
                $title = 'KN Finance — Nhắc hóa đơn định kỳ';
                $message = 'Có ' . count($dueBills) . ' hóa đơn sắp/đến hạn: ' . implode(', ', $parts) . '.';
                try {
                    $res = $oneSignal->sendPush($title, $message, $targetUrl);
                    $db->setSyncState('last_bill_remind_day', $todayYmd);
                    $db->logNotification([
                        'kind' => 'cron_bill_due',
                        'title' => $title,
                        'message' => $message,
                        'target_url' => $targetUrl,
                        'status' => 'sent',
                        'provider_id' => (string) ($res['id'] ?? ''),
                        'created_at' => date('Y-m-d H:i:s', $nowTs),
                    ]);
                    $result['bill_notified'] = true;
                } catch (OneSignalException $e) {
                    $db->logNotification([
                        'kind' => 'cron_bill_due',
                        'title' => $title,
                        'message' => $message,
                        'target_url' => $targetUrl,
                        'status' => 'failed',
                        'error_text' => $e->getMessage(),
                        'created_at' => date('Y-m-d H:i:s', $nowTs),
                    ]);
                }
            }
        }

        // 3) PayLater / BNPL installments due within 3 days or overdue (once per day)
        $result['paylater_notified'] = false;
        $lastPlRemind = $db->getSyncState('last_paylater_remind_day');
        if ($lastPlRemind === null || $lastPlRemind['value'] !== $todayYmd) {
            $duePl = $db->listDuePaylaterInstallmentsForReminder($todayYmd, 3);
            if (count($duePl) > 0) {
                $parts = [];
                foreach (array_slice($duePl, 0, 3) as $pl) {
                    $d = (int) $pl['days_until_due'];
                    $when = $d < 0 ? 'quá hạn ' . abs($d) . ' ngày' : ($d === 0 ? 'hôm nay' : "còn {$d} ngày");
                    $parts[] = $pl['provider'] . ' - ' . $pl['title'] . ' (' . number_format((int) $pl['amount'], 0, ',', '.') . " ₫, {$when})";
                }
                $title = 'KN Finance — Nhắc lịch Trả sau';
                $message = 'Có ' . count($duePl) . ' kỳ trả sau đến hạn: ' . implode('; ', $parts) . '.';
                $plUrl = $appPublicUrl !== '' ? $appPublicUrl . '/paylater.php' : '';
                try {
                    $res = $oneSignal->sendPush($title, $message, $plUrl);
                    $db->setSyncState('last_paylater_remind_day', $todayYmd);
                    $db->logNotification([
                        'kind' => 'cron_paylater_due',
                        'title' => $title,
                        'message' => $message,
                        'target_url' => $plUrl,
                        'status' => 'sent',
                        'provider_id' => (string) ($res['id'] ?? ''),
                        'created_at' => date('Y-m-d H:i:s', $nowTs),
                    ]);
                    $result['paylater_notified'] = true;
                } catch (OneSignalException $e) {
                    $db->logNotification([
                        'kind' => 'cron_paylater_due',
                        'title' => $title,
                        'message' => $message,
                        'target_url' => $plUrl,
                        'status' => 'failed',
                        'error_text' => $e->getMessage(),
                        'created_at' => date('Y-m-d H:i:s', $nowTs),
                    ]);
                }
            }
        }

        // 4) Weekly digest (Sunday >= 19:00) & Monthly digest (last day of month >= 20:00)
        $result['weekly_digest_notified'] = false;
        $result['monthly_digest_notified'] = false;
        $dayOfWeek = (int) date('w', $nowTs); // 0 = Sunday
        if ($dayOfWeek === 0 && $hour >= 19) {
            $weekKey = date('o-W', $nowTs);
            $lastWk = $db->getSyncState('last_weekly_digest_week');
            if ($lastWk === null || $lastWk['value'] !== $weekKey) {
                $wk = $db->getWeeklySummary($todayYmd, $lockedBankId, $lockedBankId !== '');
                $duePlCnt = count($db->listDuePaylaterInstallmentsForReminder($todayYmd, 7));
                $dueDebtCnt = count($db->listDueDebtsForReminder($todayYmd, 7));
                $title = 'KN Finance — Tổng kết tuần';
                $message = sprintf(
                    '7 ngày qua (%s→%s): Thu +%s ₫ · Chi -%s ₫ · Ròng %s%s ₫. Tuần tới có %d kỳ trả sau & %d khoản nợ đến hạn.',
                    substr($wk['from_day'], 5),
                    substr($wk['to_day'], 5),
                    number_format($wk['total_in'], 0, ',', '.'),
                    number_format($wk['total_out'], 0, ',', '.'),
                    $wk['net'] >= 0 ? '+' : '-',
                    number_format(abs($wk['net']), 0, ',', '.'),
                    $duePlCnt,
                    $dueDebtCnt
                );
                try {
                    $res = $oneSignal->sendPush($title, $message, $appPublicUrl !== '' ? $appPublicUrl . '/budgets.php' : '');
                    $db->setSyncState('last_weekly_digest_week', $weekKey);
                    $db->logNotification([
                        'kind' => 'cron_weekly_digest',
                        'title' => $title,
                        'message' => $message,
                        'target_url' => $appPublicUrl !== '' ? $appPublicUrl . '/budgets.php' : '',
                        'status' => 'sent',
                        'provider_id' => (string) ($res['id'] ?? ''),
                        'created_at' => date('Y-m-d H:i:s', $nowTs),
                    ]);
                    $result['weekly_digest_notified'] = true;
                } catch (OneSignalException $e) {
                    $db->logNotification([
                        'kind' => 'cron_weekly_digest',
                        'title' => $title,
                        'message' => $message,
                        'status' => 'failed',
                        'error_text' => $e->getMessage(),
                        'created_at' => date('Y-m-d H:i:s', $nowTs),
                    ]);
                }
            }
        }

        if ((int) date('j', $nowTs) === (int) date('t', $nowTs) && $hour >= 20) {
            $lastMo = $db->getSyncState('last_monthly_digest_month');
            if ($lastMo === null || $lastMo['value'] !== $currentYm) {
                $ms = $db->getMonthSummary($currentYm, $lockedBankId, $lockedBankId !== '');
                $sav = $db->getSavingsOverview(trim((string) ($config['savings_bank_account_id'] ?? '')));
                $t = $ms['totals'];
                $title = "KN Finance — Tổng kết tháng {$currentYm}";
                $message = sprintf(
                    'Tháng %s: Thu +%s ₫ · Chi -%s ₫ · Ròng %s%s ₫ · Quỹ TPBank: %s ₫.',
                    $currentYm,
                    number_format((int) $t['total_in'], 0, ',', '.'),
                    number_format((int) $t['total_out'], 0, ',', '.'),
                    ((int) $t['net']) >= 0 ? '+' : '-',
                    number_format(abs((int) $t['net']), 0, ',', '.'),
                    number_format((int) ($sav['bank_balance'] ?? 0), 0, ',', '.')
                );
                try {
                    $res = $oneSignal->sendPush($title, $message, $appPublicUrl !== '' ? $appPublicUrl . '/networth.php' : '');
                    $db->setSyncState('last_monthly_digest_month', $currentYm);
                    $db->logNotification([
                        'kind' => 'cron_monthly_digest',
                        'title' => $title,
                        'message' => $message,
                        'target_url' => $appPublicUrl !== '' ? $appPublicUrl . '/networth.php' : '',
                        'status' => 'sent',
                        'provider_id' => (string) ($res['id'] ?? ''),
                        'created_at' => date('Y-m-d H:i:s', $nowTs),
                    ]);
                    $result['monthly_digest_notified'] = true;
                } catch (OneSignalException $e) {
                    $db->logNotification([
                        'kind' => 'cron_monthly_digest',
                        'title' => $title,
                        'message' => $message,
                        'status' => 'failed',
                        'error_text' => $e->getMessage(),
                        'created_at' => date('Y-m-d H:i:s', $nowTs),
                    ]);
                }
            }
        }

        // 5) Daily rotating SQLite backup (keeps last 7 daily files in storage/backups)
        $dbPath = (string) ($config['db_path'] ?? '');
        if ($dbPath !== '' && $dbPath !== ':memory:' && is_file($dbPath)) {
            $lastBk = $db->getSyncState('last_db_backup_day');
            if ($lastBk === null || $lastBk['value'] !== $todayYmd) {
                $bkDir = dirname($dbPath) . DIRECTORY_SEPARATOR . 'backups';
                if (!is_dir($bkDir)) {
                    @mkdir($bkDir, 0755, true);
                }
                if (is_dir($bkDir)) {
                    $ht = $bkDir . DIRECTORY_SEPARATOR . '.htaccess';
                    if (!is_file($ht)) {
                        @file_put_contents($ht, "Require all denied\nDeny from all\n");
                    }
                    $dest = $bkDir . DIRECTORY_SEPARATOR . 'kn-finance-' . $todayYmd . '.sqlite';
                    if (@copy($dbPath, $dest)) {
                        $db->setSyncState('last_db_backup_day', $todayYmd);
                        $files = glob($bkDir . DIRECTORY_SEPARATOR . 'kn-finance-*.sqlite') ?: [];
                        rsort($files);
                        foreach (array_slice($files, 7) as $oldFile) {
                            @unlink($oldFile);
                        }
                    }
                }
            }
        }

        return $result;
    };

    // 2. Count transactions still missing spending reason / classification
    $unannotated = $db->countUnannotatedTransactions($lockedBankId, $lockedBankId !== '');
    $debtDueNotified = $checkAndNotifyDueDebts();
    $phase2Notifs = $checkBudgetsAndBills();
    $anyExtraNotified = $debtDueNotified
        || $phase2Notifs['budget_notified']
        || $phase2Notifs['bill_notified']
        || !empty($phase2Notifs['paylater_notified'])
        || !empty($phase2Notifs['weekly_digest_notified'])
        || !empty($phase2Notifs['monthly_digest_notified']);

    if ($inserted === 0 && $unannotated === 0) {
        $db->setSyncState('last_remind_ts', '0');
        return [
            'action' => $debtDueNotified ? 'notified_debt_due' : ($anyExtraNotified ? 'notified_schedule' : 'none_pending'),
            'notified' => $anyExtraNotified,
            'debt_due_notified' => $debtDueNotified,
            'budget_notified' => $phase2Notifs['budget_notified'],
            'bill_notified' => $phase2Notifs['bill_notified'],
            'paylater_notified' => !empty($phase2Notifs['paylater_notified']),
            'weekly_digest_notified' => !empty($phase2Notifs['weekly_digest_notified']),
            'monthly_digest_notified' => !empty($phase2Notifs['monthly_digest_notified']),
            'fetched' => $fetched,
            'inserted' => 0,
            'unannotated' => 0,
        ];
    }

    if (!$oneSignal->isConfigured()) {
        return [
            'action' => 'onesignal_not_configured',
            'notified' => false,
            'fetched' => $fetched,
            'inserted' => $inserted,
            'unannotated' => $unannotated,
        ];
    }

    $appPublicUrl = trim((string) ($config['app_public_url'] ?? ''));
    $targetUrl = $appPublicUrl !== '' ? $appPublicUrl . '/?filter=unannotated' : '';

    // 3A. Immediate push whenever new transaction(s) arrive
    if ($inserted > 0) {
        $payload = OneSignalClient::buildNewTxNotification($insertedRows, $unannotated);
        $title = $payload['title'];
        $message = $payload['message'];
        try {
            $res = $oneSignal->sendPush($title, $message, $targetUrl);
            $db->setSyncState('last_remind_ts', (string) $nowTs);
            $db->logNotification([
                'kind' => 'cron_new_tx',
                'title' => $title,
                'message' => $message,
                'target_url' => $targetUrl,
                'status' => 'sent',
                'provider_id' => (string) ($res['id'] ?? ''),
                'created_at' => date('Y-m-d H:i:s', $nowTs),
            ]);
        } catch (OneSignalException $pushErr) {
            $db->logNotification([
                'kind' => 'cron_new_tx',
                'title' => $title,
                'message' => $message,
                'target_url' => $targetUrl,
                'status' => 'failed',
                'error_text' => $pushErr->getMessage(),
                'created_at' => date('Y-m-d H:i:s', $nowTs),
            ]);
            throw $pushErr;
        }

        return [
            'action' => 'notified_new_tx',
            'notified' => true,
            'fetched' => $fetched,
            'inserted' => $inserted,
            'unannotated' => $unannotated,
            'message' => $message,
        ];
    }

    // 3B. Periodic reminder every REMIND_INTERVAL_MINUTES (default 60 min) if user forgot
    $hour = (int) date('G', $nowTs);
    $quietStart = $config['remind_quiet_start'] ?? null;
    $quietEnd = $config['remind_quiet_end'] ?? null;
    if (isWithinQuietHours($hour, $quietStart, $quietEnd)) {
        return [
            'action' => 'quiet_hours',
            'notified' => false,
            'fetched' => $fetched,
            'inserted' => 0,
            'unannotated' => $unannotated,
        ];
    }

    $intervalSeconds = max(1, (int) ($config['remind_interval_minutes'] ?? 60)) * 60;
    $lastRemindRow = $db->getSyncState('last_remind_ts');
    $lastRemindTs = $lastRemindRow !== null ? (int) $lastRemindRow['value'] : 0;

    if ($lastRemindTs === 0 || ($nowTs - $lastRemindTs) >= $intervalSeconds) {
        $title = 'KN Finance — Nhắc phân loại';
        $message = "Có {$unannotated} giao dịch chưa được phân loại. Chạm để ghi lý do kẻo quên nhé!";
        try {
            $res = $oneSignal->sendPush($title, $message, $targetUrl);
            $db->setSyncState('last_remind_ts', (string) $nowTs);
            $db->logNotification([
                'kind' => 'cron_reminder',
                'title' => $title,
                'message' => $message,
                'target_url' => $targetUrl,
                'status' => 'sent',
                'provider_id' => (string) ($res['id'] ?? ''),
                'created_at' => date('Y-m-d H:i:s', $nowTs),
            ]);
        } catch (OneSignalException $pushErr) {
            $db->logNotification([
                'kind' => 'cron_reminder',
                'title' => $title,
                'message' => $message,
                'target_url' => $targetUrl,
                'status' => 'failed',
                'error_text' => $pushErr->getMessage(),
                'created_at' => date('Y-m-d H:i:s', $nowTs),
            ]);
            throw $pushErr;
        }

        return [
            'action' => 'notified_reminder',
            'notified' => true,
            'fetched' => $fetched,
            'inserted' => 0,
            'unannotated' => $unannotated,
            'message' => $message,
        ];
    }

    return [
        'action' => 'waiting_interval',
        'notified' => false,
        'fetched' => $fetched,
        'inserted' => 0,
        'unannotated' => $unannotated,
        'next_remind_in_seconds' => $intervalSeconds - ($nowTs - $lastRemindTs),
    ];
}

// Run only when invoked directly from CLI (e.g. cPanel Cron Job)
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Forbidden: CLI only.\n";
        exit(1);
    }

    $config = loadAppConfig(__DIR__);
    $db = new FinanceDb((string) $config['db_path']);
    $sepayClient = new SepayClient(
        (string) $config['sepay_base_url'],
        (string) $config['sepay_api_key']
    );
    $oneSignal = new OneSignalClient(
        (string) $config['onesignal_app_id'],
        (string) $config['onesignal_rest_api_key']
    );

    try {
        $summary = runSyncAndRemind($config, $db, $sepayClient, $oneSignal);
        // Log counts/status only — never log secrets or memos
        echo sprintf(
            "[kn-finance-cron] action=%s fetched=%d inserted=%d unannotated=%d notified=%s\n",
            $summary['action'],
            $summary['fetched'],
            $summary['inserted'],
            $summary['unannotated'],
            $summary['notified'] ? 'true' : 'false'
        );
    } catch (Throwable $e) {
        fwrite(STDERR, "[kn-finance-cron] error=" . $e->getMessage() . "\n");
        exit(1);
    }
}
