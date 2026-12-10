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

    // 2. Count transactions still missing spending reason / classification
    $unannotated = $db->countUnannotatedTransactions($lockedBankId, $lockedBankId !== '');
    $debtDueNotified = $checkAndNotifyDueDebts();

    if ($inserted === 0 && $unannotated === 0) {
        $db->setSyncState('last_remind_ts', '0');
        return [
            'action' => $debtDueNotified ? 'notified_debt_due' : 'none_pending',
            'notified' => $debtDueNotified,
            'debt_due_notified' => $debtDueNotified,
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
