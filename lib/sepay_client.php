<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

final class SepayClientException extends RuntimeException
{
    private string $errorCode;
    private int $httpStatus;
    private ?int $retryAfter;

    public function __construct(
        string $message,
        string $errorCode = 'SEPAY_ERROR',
        int $httpStatus = 502,
        ?int $retryAfter = null
    ) {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;
        $this->retryAfter = $retryAfter;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }
}

final class SepayClient
{
    private string $baseUrl;
    private string $apiKey;
    private int $pageDelayMs;
    private int $maxRetries;
    /** @var callable|null */
    private $httpTransport;
    /** @var callable|null */
    private $sleepFn;

    /**
     * @param callable|null $httpTransport fn(string $url, array $headers): array{status: int, headers: array<string, string>, body: string}
     * @param callable|null $sleepFn fn(int $ms): void
     */
    public function __construct(
        string $baseUrl,
        string $apiKey,
        int $pageDelayMs = 380,
        int $maxRetries = 3,
        ?callable $httpTransport = null,
        ?callable $sleepFn = null
    ) {
        $this->baseUrl = rtrim($baseUrl !== '' ? $baseUrl : 'https://userapi.sepay.vn/v2', '/');
        $this->apiKey = trim($apiKey);
        $this->pageDelayMs = max(0, $pageDelayMs);
        $this->maxRetries = max(0, $maxRetries);
        $this->httpTransport = $httpTransport;
        $this->sleepFn = $sleepFn;
    }

    private static function toIntVnd($value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (!is_numeric($value)) {
            return 0;
        }
        return (int) round((float) $value);
    }

    /**
     * Normalize a SePay API v2 transaction object.
     * Docs: https://developer.sepay.vn/vi/sepay-api/v2/giao-dich/danh-sach
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|null
     */
    public static function normalizeTransaction(array $raw): ?array
    {
        $sepayId = trim((string) ($raw['id'] ?? ''));
        if ($sepayId === '') {
            return null;
        }

        $amountIn = self::toIntVnd($raw['amount_in'] ?? 0);
        $amountOut = self::toIntVnd($raw['amount_out'] ?? 0);

        $transferType = strtolower(trim((string) ($raw['transfer_type'] ?? '')));
        if ($transferType !== 'in' && $transferType !== 'out') {
            $transferType = ($amountOut > 0 && $amountIn === 0) ? 'out' : 'in';
        }

        $amount = $transferType === 'out'
            ? ($amountOut > 0 ? $amountOut : $amountIn)
            : ($amountIn > 0 ? $amountIn : $amountOut);

        if ($amount <= 0) {
            return null;
        }

        $transactionDate = trim((string) ($raw['transaction_date'] ?? ''));
        $txDay = FinanceDb::extractTxDay($transactionDate);
        if ($txDay === '') {
            return null;
        }

        $hasAccum = array_key_exists('accumulated', $raw) && $raw['accumulated'] !== null && $raw['accumulated'] !== '';
        $accumulated = $hasAccum ? self::toIntVnd($raw['accumulated']) : null;

        return [
            'sepay_id' => $sepayId,
            'bank_account_id' => trim((string) ($raw['bank_account_id'] ?? '')),
            'bank_brand_name' => trim((string) ($raw['bank_brand_name'] ?? ($raw['gateway'] ?? ''))),
            'account_last4' => FinanceDb::maskAccountLast4((string) ($raw['account_number'] ?? '')),
            'transfer_type' => $transferType,
            'amount' => $amount,
            'accumulated' => $accumulated,
            'transaction_date' => $transactionDate,
            'tx_day' => $txDay,
            'transaction_content' => trim((string) ($raw['transaction_content'] ?? '')),
            'reference_number' => trim((string) ($raw['reference_number'] ?? '')),
            'payment_code' => trim((string) ($raw['code'] ?? '')),
            'reason' => '',
            'category' => $transferType === 'in' ? 'Thu nhập' : 'Chưa phân loại',
            'note' => '',
        ];
    }

    /**
     * Normalize a SePay API v2 bank account object (masks number to last 4 digits, drops holder name).
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|null
     */
    public static function normalizeBankAccount(array $raw): ?array
    {
        $id = trim((string) ($raw['id'] ?? ''));
        if ($id === '') {
            return null;
        }

        return [
            'id' => $id,
            'bank_short_name' => trim((string) ($raw['bank_short_name'] ?? ($raw['bank_code'] ?? ''))),
            'bank_full_name' => trim((string) ($raw['bank_full_name'] ?? '')),
            'account_last4' => FinanceDb::maskAccountLast4((string) ($raw['account_number'] ?? '')),
            'label' => trim((string) ($raw['label'] ?? '')),
            'account_type' => trim((string) ($raw['account_type'] ?? '')),
            'accumulated' => self::toIntVnd($raw['accumulated'] ?? 0),
            'last_transaction' => trim((string) ($raw['last_transaction'] ?? '')),
            'active' => !empty($raw['active'] ?? 1),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchBankAccounts(int $maxPages = 5): array
    {
        $accounts = [];
        for ($page = 1; $page <= $maxPages; $page++) {
            if ($page > 1 && $this->pageDelayMs > 0) {
                $this->sleepMs($this->pageDelayMs);
            }

            $payload = $this->requestJson('/bank-accounts', ['page' => $page, 'per_page' => 50]);
            $rows = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            foreach ($rows as $item) {
                if (is_array($item)) {
                    $normalized = self::normalizeBankAccount($item);
                    if ($normalized !== null) {
                        $accounts[] = $normalized;
                    }
                }
            }

            $pagination = is_array($payload['meta']['pagination'] ?? null)
                ? $payload['meta']['pagination']
                : (is_array($payload['meta'] ?? null) ? $payload['meta'] : []);

            $lastPage = (int) ($pagination['last_page'] ?? ($pagination['page_count'] ?? 1));
            $hasMore = !empty($pagination['has_more']) || $page < $lastPage;
            if (!$hasMore || count($rows) === 0) {
                break;
            }
        }

        return $accounts;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{transactions: array<int, array<string, mixed>>, pages_fetched: int, truncated: bool}
     */
    public function fetchTransactions(array $options = []): array
    {
        $dateFrom = trim((string) ($options['date_from'] ?? ''));
        $dateTo = trim((string) ($options['date_to'] ?? ''));
        $bankAccountId = trim((string) ($options['bank_account_id'] ?? ''));
        $transferType = trim((string) ($options['transfer_type'] ?? ''));
        $sinceId = trim((string) ($options['since_id'] ?? ''));
        $q = trim((string) ($options['q'] ?? ''));
        $perPage = min(max((int) ($options['per_page'] ?? 100), 1), 100);
        $maxPages = min(max((int) ($options['max_pages'] ?? 15), 1), 50);

        $transactions = [];
        $pagesFetched = 0;
        $truncated = false;

        for ($page = 1; $page <= $maxPages; $page++) {
            if ($page > 1 && $this->pageDelayMs > 0) {
                $this->sleepMs($this->pageDelayMs);
            }

            $payload = $this->requestJson('/transactions', [
                'transaction_date_from' => $dateFrom,
                'transaction_date_to' => $dateTo,
                'bank_account_id' => $bankAccountId,
                'transfer_type' => $transferType,
                'since_id' => $sinceId,
                'q' => $q,
                'page' => $page,
                'per_page' => $perPage,
            ]);

            $pagesFetched += 1;
            $rows = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            foreach ($rows as $item) {
                if (is_array($item)) {
                    $normalized = self::normalizeTransaction($item);
                    if ($normalized !== null) {
                        $transactions[] = $normalized;
                    }
                }
            }

            $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
            $pagination = is_array($meta['pagination'] ?? null) ? $meta['pagination'] : $meta;
            $pageCount = (int) ($pagination['page_count'] ?? ($pagination['last_page'] ?? 1));
            $hasMore = !empty($pagination['has_more']) || $page < $pageCount;

            if (!$hasMore || count($rows) === 0) {
                break;
            }
            if ($page === $maxPages && $hasMore) {
                $truncated = true;
            }
        }

        return [
            'transactions' => $transactions,
            'pages_fetched' => $pagesFetched,
            'truncated' => $truncated,
        ];
    }

    /**
     * @param array<string, mixed> $queryParams
     * @return array<string, mixed>
     */
    private function requestJson(string $endpointPath, array $queryParams = []): array
    {
        if ($this->apiKey === '') {
            throw new SepayClientException(
                'Chưa cấu hình SEPAY_API_KEY trong file .env trên máy chủ.',
                'MISSING_API_KEY',
                503
            );
        }

        $filteredParams = [];
        foreach ($queryParams as $k => $v) {
            if ($v !== null && trim((string) $v) !== '') {
                $filteredParams[$k] = trim((string) $v);
            }
        }

        $url = $this->baseUrl . $endpointPath;
        if (count($filteredParams) > 0) {
            $url .= '?' . http_build_query($filteredParams, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Accept: application/json',
        ];

        for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
            try {
                $res = $this->executeHttpGet($url, $headers);
            } catch (RuntimeException $e) {
                if ($attempt < $this->maxRetries) {
                    $this->sleepMs(400 * ($attempt + 1));
                    continue;
                }
                throw new SepayClientException(
                    'Không thể kết nối tới máy chủ SePay API v2. Kiểm tra mạng cPanel và thử lại.',
                    'SEPAY_NETWORK_ERROR',
                    502
                );
            }

            $status = (int) ($res['status'] ?? 0);
            $resHeaders = array_change_key_case((array) ($res['headers'] ?? []), CASE_LOWER);
            $body = (string) ($res['body'] ?? '');

            if ($status === 429) {
                $retryHeader = $resHeaders['retry-after'] ?? ($resHeaders['x-ratelimit-reset'] ?? '1');
                $waitSeconds = max((int) $retryHeader, 1);
                if ($attempt < $this->maxRetries) {
                    $this->sleepMs($waitSeconds * 1000);
                    continue;
                }
                throw new SepayClientException(
                    'SePay API đang giới hạn tần suất (429). Vui lòng đợi vài giây rồi thử lại.',
                    'SEPAY_RATE_LIMITED',
                    429,
                    $waitSeconds
                );
            }

            if ($status === 401 || $status === 403) {
                throw new SepayClientException(
                    'SEPAY_API_KEY không hợp lệ, đã bị thu hồi hoặc không đủ quyền truy cập.',
                    'SEPAY_UNAUTHORIZED',
                    401
                );
            }

            if ($status < 200 || $status >= 300) {
                throw new SepayClientException(
                    "SePay API trả về lỗi HTTP {$status}.",
                    'SEPAY_UPSTREAM_ERROR',
                    502
                );
            }

            $decoded = json_decode($body, true);
            if (!is_array($decoded)) {
                throw new SepayClientException(
                    'Phản hồi từ SePay API không đúng định dạng JSON.',
                    'SEPAY_INVALID_JSON',
                    502
                );
            }

            return $decoded;
        }

        throw new SepayClientException('Hết số lần thử kết nối SePay API.', 'SEPAY_RETRY_EXHAUSTED', 502);
    }

    /**
     * @param array<int, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function executeHttpGet(string $url, array $headers): array
    {
        if ($this->httpTransport !== null) {
            return ($this->httpTransport)($url, $headers);
        }

        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required.');
        }

        $responseHeaders = [];
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ]);

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $body === false) {
            throw new RuntimeException('cURL request failed.');
        }

        return [
            'status' => $status,
            'headers' => $responseHeaders,
            'body' => (string) $body,
        ];
    }

    private function sleepMs(int $ms): void
    {
        if ($ms <= 0) {
            return;
        }
        if ($this->sleepFn !== null) {
            ($this->sleepFn)($ms);
            return;
        }
        usleep($ms * 1000);
    }
}
