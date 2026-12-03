<?php
declare(strict_types=1);

final class OneSignalException extends RuntimeException
{
    private string $errorCode;
    private int $httpStatus;

    public function __construct(string $message, string $errorCode = 'ONESIGNAL_ERROR', int $httpStatus = 502)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}

/**
 * Zero-dependency PHP cURL client for OneSignal REST API.
 * Docs: https://documentation.onesignal.com/reference/create-message
 * Server-side ONLY — never expose REST API Key to client or logs.
 */
final class OneSignalClient
{
    private string $appId;
    private string $restApiKey;
    private string $endpoint;
    /** @var callable|null */
    private $httpTransport;

    /**
     * @param callable|null $httpTransport fn(string $url, array $headers, string $jsonBody): array{status: int, body: string}
     */
    public function __construct(
        string $appId,
        string $restApiKey,
        string $endpoint = 'https://api.onesignal.com/notifications',
        ?callable $httpTransport = null
    ) {
        $this->appId = trim($appId);
        $this->restApiKey = trim($restApiKey);
        $this->endpoint = $endpoint;
        $this->httpTransport = $httpTransport;
    }

    public function isConfigured(): bool
    {
        return $this->appId !== '' && $this->restApiKey !== '';
    }

    /**
     * Send a Web Push notification to all subscribed devices (e.g. pinned iPhone PWA).
     *
     * @return array<string, mixed>
     */
    public function sendPush(string $title, string $message, string $url = ''): array
    {
        if (!$this->isConfigured()) {
            throw new OneSignalException(
                'Chưa cấu hình ONESIGNAL_APP_ID hoặc ONESIGNAL_REST_API_KEY trong file .env.',
                'MISSING_ONESIGNAL_CONFIG',
                503
            );
        }

        $payload = [
            'app_id' => $this->appId,
            'target_channel' => 'push',
            'included_segments' => ['All'],
            'headings' => [
                'en' => $title,
                'vi' => $title,
            ],
            'contents' => [
                'en' => $message,
                'vi' => $message,
            ],
        ];

        if ($url !== '') {
            $payload['url'] = $url;
        }

        $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonBody === false) {
            throw new OneSignalException('Không thể mã hóa payload thông báo.', 'ONESIGNAL_ENCODE_ERROR', 500);
        }

        $headers = [
            'Authorization: Key ' . $this->restApiKey,
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
        ];

        $res = $this->executeHttpPost($this->endpoint, $headers, $jsonBody);
        $status = (int) ($res['status'] ?? 0);
        $decoded = json_decode((string) ($res['body'] ?? ''), true);

        if ($status === 401 || $status === 403) {
            throw new OneSignalException(
                'ONESIGNAL_REST_API_KEY không hợp lệ hoặc không đúng App ID.',
                'ONESIGNAL_UNAUTHORIZED',
                401
            );
        }

        if ($status < 200 || $status >= 300) {
            throw new OneSignalException(
                "OneSignal API trả về lỗi HTTP {$status}.",
                'ONESIGNAL_UPSTREAM_ERROR',
                502
            );
        }

        return is_array($decoded) ? $decoded : ['status' => 'sent'];
    }

    /**
     * @param array<int, string> $headers
     * @return array{status: int, body: string}
     */
    private function executeHttpPost(string $url, array $headers, string $jsonBody): array
    {
        if ($this->httpTransport !== null) {
            return ($this->httpTransport)($url, $headers, $jsonBody);
        }

        if (!function_exists('curl_init')) {
            throw new OneSignalException('PHP cURL extension is required.', 'MISSING_CURL', 500);
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new OneSignalException('Failed to initialize cURL.', 'CURL_INIT_ERROR', 500);
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
        ]);

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $body === false) {
            throw new OneSignalException('Không thể kết nối tới máy chủ OneSignal.', 'ONESIGNAL_NETWORK_ERROR', 502);
        }

        return [
            'status' => $status,
            'body' => (string) $body,
        ];
    }
}
