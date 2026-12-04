<?php
declare(strict_types=1);

final class AiClientException extends RuntimeException
{
    private string $errorCode;
    private int $httpStatus;

    public function __construct(string $message, string $errorCode = 'AI_ERROR', int $httpStatus = 502)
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
 * Zero-dependency PHP cURL client for OpenAI-compatible Chat Completions API.
 * Server-side ONLY — never expose AI_API_KEY to browser or logs.
 */
final class AiClient
{
    private string $apiUrl;
    private string $apiKey;
    private string $model;
    /** @var callable|null */
    private $httpTransport;

    /**
     * @param callable|null $httpTransport fn(string $url, array $headers, string $jsonBody): array{status: int, body: string}
     */
    public function __construct(
        string $apiUrl,
        string $apiKey,
        string $model = 'claude-sonnet-5-5',
        ?callable $httpTransport = null
    ) {
        $this->apiUrl = trim($apiUrl) !== '' ? trim($apiUrl) : 'https://modelapi.vn/v1/chat/completions';
        $this->apiKey = trim($apiKey);
        $this->model = trim($model) !== '' ? trim($model) : 'claude-sonnet-5-5';
        $this->httpTransport = $httpTransport;
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '' && $this->apiUrl !== '' && $this->model !== '';
    }

    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * @param array<int, array{role: string, content: string}> $messages
     * @return array{content: string, model: string, usage: array<string, mixed>|null}
     */
    public function chat(array $messages, float $temperature = 0.5, int $maxTokens = 1400): array
    {
        if (!$this->isConfigured()) {
            throw new AiClientException(
                'Chưa cấu hình AI_API_KEY trong file .env trên server.',
                'MISSING_AI_CONFIG',
                503
            );
        }

        $payload = [
            'model' => $this->model,
            'messages' => array_values($messages),
            'temperature' => $temperature,
            'max_tokens' => $maxTokens,
        ];

        $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonBody === false) {
            throw new AiClientException('Không thể mã hóa yêu cầu gửi sang AI.', 'AI_ENCODE_ERROR', 500);
        }

        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json; charset=utf-8',
            'Accept: application/json',
        ];

        $res = $this->executeHttpPost($this->apiUrl, $headers, $jsonBody);
        $status = (int) ($res['status'] ?? 0);
        $decoded = json_decode((string) ($res['body'] ?? ''), true);

        if ($status === 401 || $status === 403) {
            throw new AiClientException(
                'AI_API_KEY không hợp lệ hoặc đã hết quyền truy cập.',
                'AI_UNAUTHORIZED',
                401
            );
        }

        if ($status === 429) {
            throw new AiClientException(
                'AI API đang bị giới hạn tốc độ (429). Vui lòng thử lại sau ít giây.',
                'AI_RATE_LIMITED',
                429
            );
        }

        if ($status < 200 || $status >= 300) {
            $upstreamMsg = is_array($decoded) && isset($decoded['error']['message'])
                ? (string) $decoded['error']['message']
                : '';
            $safeDetail = $upstreamMsg !== '' ? ' (' . mb_substr($upstreamMsg, 0, 120, 'UTF-8') . ')' : '';
            throw new AiClientException(
                "AI API trả về lỗi HTTP {$status}{$safeDetail}.",
                'AI_UPSTREAM_ERROR',
                502
            );
        }

        $content = '';
        if (is_array($decoded) && isset($decoded['choices'][0]['message']['content'])) {
            $rawContent = $decoded['choices'][0]['message']['content'];
            if (is_string($rawContent)) {
                $content = trim($rawContent);
            } elseif (is_array($rawContent)) {
                $parts = [];
                foreach ($rawContent as $part) {
                    if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                        $parts[] = $part['text'];
                    }
                }
                $content = trim(implode("\n", $parts));
            }
        }

        if ($content === '') {
            throw new AiClientException('AI không trả về nội dung phản hồi.', 'AI_EMPTY_RESPONSE', 502);
        }

        return [
            'content' => $content,
            'model' => is_array($decoded) && !empty($decoded['model']) ? (string) $decoded['model'] : $this->model,
            'usage' => is_array($decoded) && isset($decoded['usage']) && is_array($decoded['usage']) ? $decoded['usage'] : null,
        ];
    }

    /**
     * Build a compact, privacy-safe financial context string from DB data
     * (strips account numbers, bank IDs, and reference numbers).
     *
     * @param array<string, mixed> $monthSummary
     * @param array<string, mixed> $prevSummary
     * @param array<int, array<string, mixed>> $recentTxs
     * @param array<string, int> $debtSummary
     * @param array<int, array<string, mixed>> $openDebts
     */
    public static function buildFinancialContext(
        string $yearMonth,
        array $monthSummary,
        array $prevSummary,
        array $recentTxs,
        array $debtSummary,
        array $openDebts
    ): string {
        $fmt = static fn (int $n): string => number_format($n, 0, ',', '.') . ' ₫';
        $t = $monthSummary['totals'] ?? [];
        $pt = $prevSummary['totals'] ?? [];

        $lines = [];
        $lines[] = "=== TỔNG QUAN TÀI CHÍNH THÁNG {$yearMonth} ===";
        $lines[] = '- Tổng thu (tiền vào): ' . $fmt((int) ($t['total_in'] ?? 0)) . ' (' . (int) ($t['count_in'] ?? 0) . ' GD)';
        $lines[] = '- Tổng chi (tiền ra): ' . $fmt((int) ($t['total_out'] ?? 0)) . ' (' . (int) ($t['count_out'] ?? 0) . ' GD)';
        $lines[] = '- Dòng tiền ròng (Net): ' . $fmt((int) ($t['net'] ?? 0));
        $lines[] = '- Giao dịch chưa gắn lý do: ' . (int) ($t['unannotated_count'] ?? 0);

        $prevMonth = (string) ($prevSummary['month'] ?? '');
        if ($prevMonth !== '') {
            $lines[] = "=== SO SÁNH THÁNG TRƯỚC ({$prevMonth}) ===";
            $lines[] = '- Thu tháng trước: ' . $fmt((int) ($pt['total_in'] ?? 0));
            $lines[] = '- Chi tháng trước: ' . $fmt((int) ($pt['total_out'] ?? 0));
            $lines[] = '- Net tháng trước: ' . $fmt((int) ($pt['net'] ?? 0));
        }

        $categories = $monthSummary['categories'] ?? [];
        if (is_array($categories) && count($categories) > 0) {
            $lines[] = '=== PHÂN BỔ CHI TIÊU THEO DANH MỤC (THÁNG ' . $yearMonth . ') ===';
            $totalOut = max(1, (int) ($t['total_out'] ?? 0));
            foreach ($categories as $cat) {
                $catOut = (int) ($cat['total_out'] ?? 0);
                $pct = round(($catOut / $totalOut) * 100, 1);
                $lines[] = sprintf(
                    '- %s: %s (%s%%, %d GD)',
                    (string) ($cat['category'] ?? 'Khác'),
                    $fmt($catOut),
                    $pct,
                    (int) ($cat['count'] ?? 0)
                );
            }
        }

        if (count($recentTxs) > 0) {
            $lines[] = '=== CÁC GIAO DỊCH NỔI BẬT / GẦN ĐÂY TRONG THÁNG (TỐI ĐA 25 GD, ĐÃ ẨN SỐ TK) ===';
            $shown = 0;
            foreach ($recentTxs as $tx) {
                if ($shown >= 25) {
                    break;
                }
                $sign = ($tx['transfer_type'] ?? 'out') === 'in' ? '+' : '-';
                $day = (string) ($tx['tx_day'] ?? '');
                $cat = (string) ($tx['category'] ?? 'Khác');
                $reason = trim((string) ($tx['reason'] ?? ''));
                if ($reason === '') {
                    $reason = '(chưa gắn lý do)';
                }
                $lines[] = sprintf(
                    '- %s | %s%s | %s | %s',
                    $day,
                    $sign,
                    $fmt((int) ($tx['amount'] ?? 0)),
                    $cat,
                    mb_substr($reason, 0, 80, 'UTF-8')
                );
                $shown++;
            }
        }

        $lines[] = '=== SỔ CÔNG NỢ HIỆN TẠI ===';
        $lines[] = '- Người khác nợ tôi (Phải thu còn lại): ' . $fmt((int) ($debtSummary['receivable_remaining'] ?? 0))
            . ' (' . (int) ($debtSummary['receivable_open_count'] ?? 0) . ' khoản)';
        $lines[] = '- Tôi nợ người khác (Phải trả còn lại): ' . $fmt((int) ($debtSummary['payable_remaining'] ?? 0))
            . ' (' . (int) ($debtSummary['payable_open_count'] ?? 0) . ' khoản)';
        $lines[] = '- Công nợ ròng: ' . $fmt((int) ($debtSummary['net_balance'] ?? 0));

        if (count($openDebts) > 0) {
            $shownDebts = 0;
            foreach ($openDebts as $d) {
                if ($shownDebts >= 15) {
                    break;
                }
                $dirLabel = ($d['direction'] ?? '') === 'receivable' ? 'Phải thu' : 'Phải trả';
                $person = trim((string) ($d['person_name'] ?? ''));
                $reason = trim((string) ($d['reason'] ?? ''));
                $lines[] = sprintf(
                    '  * [%s] %s: còn %s / gốc %s%s',
                    $dirLabel,
                    $person,
                    $fmt((int) ($d['remaining_amount'] ?? 0)),
                    $fmt((int) ($d['amount'] ?? 0)),
                    $reason !== '' ? ' — ' . mb_substr($reason, 0, 60, 'UTF-8') : ''
                );
                $shownDebts++;
            }
        }

        return implode("\n", $lines);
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
            throw new AiClientException('PHP cURL extension is required.', 'MISSING_CURL', 500);
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new AiClientException('Failed to initialize cURL.', 'CURL_INIT_ERROR', 500);
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $headers,
        ]);

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $body === false) {
            throw new AiClientException('Không thể kết nối tới máy chủ AI API.', 'AI_NETWORK_ERROR', 502);
        }

        return [
            'status' => $status,
            'body' => (string) $body,
        ];
    }
}
