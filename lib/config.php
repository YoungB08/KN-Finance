<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Ho_Chi_Minh');

/**
 * Minimal zero-dependency .env parser (PHP 8.0+ compatible).
 * Reads key=value pairs without ever logging or echoing secret values.
 *
 * @return array<string, string>
 */
function parseEnvFile(string $envPath): array
{
    if (!is_file($envPath) || !is_readable($envPath)) {
        return [];
    }

    $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return [];
    }

    $values = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        $eqPos = strpos($trimmed, '=');
        if ($eqPos === false) {
            continue;
        }
        $key = trim(substr($trimmed, 0, $eqPos));
        $val = trim(substr($trimmed, $eqPos + 1));

        if ($key === '') {
            continue;
        }

        // Strip optional surrounding single or double quotes
        if (
            strlen($val) >= 2 &&
            (($val[0] === '"' && $val[strlen($val) - 1] === '"') ||
             ($val[0] === "'" && $val[strlen($val) - 1] === "'"))
        ) {
            $val = substr($val, 1, -1);
        }

        $values[$key] = $val;
    }

    return $values;
}

/**
 * Load application configuration from .env + process environment.
 *
 * @param array<string, string>|null $overrideEnv Optional override array for tests
 * @return array<string, mixed>
 */
function loadAppConfig(?string $baseDir = null, ?array $overrideEnv = null): array
{
    $root = $baseDir ?? dirname(__DIR__);
    $fileEnv = $overrideEnv !== null ? [] : parseEnvFile($root . DIRECTORY_SEPARATOR . '.env');

    $get = static function (string $key, string $default = '') use ($fileEnv, $overrideEnv): string {
        if ($overrideEnv !== null && array_key_exists($key, $overrideEnv)) {
            return trim((string) $overrideEnv[$key]);
        }
        if (array_key_exists($key, $fileEnv)) {
            return trim((string) $fileEnv[$key]);
        }
        $sys = getenv($key);
        if ($sys !== false) {
            return trim((string) $sys);
        }
        return $default;
    };

    $rawEnv = strtolower($get('SEPAY_ENV', 'production'));
    $sepayEnv = $rawEnv === 'sandbox' ? 'sandbox' : 'production';
    $sepayBaseUrl = $sepayEnv === 'sandbox'
        ? 'https://userapi-sandbox.sepay.vn/v2'
        : 'https://userapi.sepay.vn/v2';

    $sepayApiKey = $get('SEPAY_API_KEY', '');
    $dbPathRaw = $get('DB_PATH', 'storage/kn-finance.sqlite');
    if ($dbPathRaw === ':memory:') {
        $dbPath = ':memory:';
    } elseif (preg_match('/^([A-Za-z]:[\\\\\/]|\/)/', $dbPathRaw) === 1) {
        $dbPath = $dbPathRaw;
    } else {
        $dbPath = $root . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $dbPathRaw);
    }

    $autoSyncRaw = strtolower($get('AUTO_SYNC_ON_RELOAD', '1'));
    $autoSyncEnabled = !in_array($autoSyncRaw, ['0', 'false', 'no', 'off'], true);

    $cooldown = (int) $get('AUTO_SYNC_COOLDOWN_SECONDS', '3');
    if ($cooldown < 0) {
        $cooldown = 0;
    }

    $autoSyncDays = (int) $get('AUTO_SYNC_DAYS', '30');
    if ($autoSyncDays < 1) {
        $autoSyncDays = 30;
    } elseif ($autoSyncDays > 365) {
        $autoSyncDays = 365;
    }

    $onesignalAppId = $get('ONESIGNAL_APP_ID', '');
    $onesignalRestKey = $get('ONESIGNAL_REST_API_KEY', '');

    $aiApiUrl = $get('AI_API_URL', 'https://modelapi.vn/v1/chat/completions');
    $aiApiKey = $get('AI_API_KEY', '');
    $aiModel = $get('AI_MODEL', 'claude-sonnet-5-5');

    $remindMinutes = (int) $get('REMIND_INTERVAL_MINUTES', '60');
    if ($remindMinutes < 1) {
        $remindMinutes = 60;
    }

    $quietStartRaw = $get('REMIND_QUIET_START', '');
    $quietEndRaw = $get('REMIND_QUIET_END', '');
    $quietStart = $quietStartRaw !== '' && is_numeric($quietStartRaw) ? max(0, min(23, (int) $quietStartRaw)) : null;
    $quietEnd = $quietEndRaw !== '' && is_numeric($quietEndRaw) ? max(0, min(23, (int) $quietEndRaw)) : null;

    return [
        'root_dir' => $root,
        'db_path' => $dbPath,
        'sepay_env' => $sepayEnv,
        'sepay_base_url' => $sepayBaseUrl,
        'sepay_api_key' => $sepayApiKey,
        'has_sepay_api_key' => $sepayApiKey !== '',
        'default_bank_account_id' => $get('SEPAY_DEFAULT_BANK_ACCOUNT_ID', ''),
        'savings_bank_account_id' => $get('SEPAY_SAVINGS_BANK_ACCOUNT_ID', ''),
        'sepay_webhook_api_key' => $get('SEPAY_WEBHOOK_API_KEY', ''),
        'sepay_webhook_secret' => $get('SEPAY_WEBHOOK_SECRET', ''),
        'auto_sync_on_reload' => $autoSyncEnabled,
        'auto_sync_cooldown_seconds' => $cooldown,
        'auto_sync_days' => $autoSyncDays,
        'app_public_url' => rtrim($get('APP_PUBLIC_URL', ''), '/'),
        'onesignal_app_id' => $onesignalAppId,
        'onesignal_rest_api_key' => $onesignalRestKey,
        'has_onesignal_config' => $onesignalAppId !== '' && $onesignalRestKey !== '',
        'ai_api_url' => $aiApiUrl,
        'ai_api_key' => $aiApiKey,
        'ai_model' => $aiModel,
        'has_ai_config' => $aiApiKey !== '',
        'remind_interval_minutes' => $remindMinutes,
        'remind_quiet_start' => $quietStart,
        'remind_quiet_end' => $quietEnd,
    ];
}
