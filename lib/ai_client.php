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
     * @param array<int, array{role: string, content: string|array<int, array<string, mixed>>}> $messages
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
     * Strip optional markdown fences and parse a strict JSON object from AI output.
     *
     * @return array<string, mixed>
     */
    public static function parseStrictJsonObject(string $raw): array
    {
        $clean = trim($raw);
        if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $clean, $m) === 1) {
            $clean = trim($m[1]);
        }
        $decoded = json_decode($clean, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $firstBrace = strpos($clean, '{');
        $lastBrace = strrpos($clean, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $slice = substr($clean, $firstBrace, $lastBrace - $firstBrace + 1);
            $decoded2 = json_decode($slice, true);
            if (is_array($decoded2)) {
                return $decoded2;
            }
        }
        throw new AiClientException(
            'AI trả về dữ liệu không đúng định dạng JSON chuẩn. Vui lòng thử lại với ảnh rõ hơn.',
            'AI_INVALID_JSON_FORMAT',
            502
        );
    }

    /**
     * Analyze an uploaded BNPL / PayLater screenshot via multimodal AI and enforce a strict JSON schema.
     *
     * @return array{parsed: array<string, mixed>, raw_json: string, model: string}
     */
    public function extractPaylaterFromImage(string $imageDataUrl, string $hint = '', ?string $todayYmd = null): array
    {
        $today = $todayYmd ?? date('Y-m-d');
        $systemPrompt = implode("\n", [
            'Bạn là hệ thống OCR & bóc tách hóa đơn TRẢ SAU / TRẢ GÓP (SPayLater, MoMo Ví Trả Sau, Kredivo, Home PayLater, Thẻ tín dụng...) chính xác cao.',
            'NHIỆM VỤ: Đọc ảnh người dùng cung cấp và CHỈ TRẢ VỀ DUY NHẤT 1 JSON OBJECT HỢP LỆ (không markdown, không ```json, không giải thích).',
            'SCHEMA BẮT BUỘC:',
            '{',
            '  "provider": "SPayLater | MoMo Ví Trả Sau | Kredivo | Home PayLater | Thẻ tín dụng | Khác",',
            '  "title": "Tên đơn hàng hoặc kỳ sao kê ngắn gọn (tiếng Việt)",',
            '  "total_amount": 1500000,',
            '  "fee_amount": 0,',
            '  "purchase_date": "YYYY-MM-DD",',
            '  "installments": [',
            '    { "period_no": 1, "due_date": "YYYY-MM-DD", "amount": 500000, "status": "pending" }',
            '  ],',
            '  "confidence": 0.9,',
            '  "notes": "Ghi chú ngắn nếu có"',
            '}',
            'QUY TẮC NGHIÊM NGẶT:',
            '- Tất cả số tiền (total_amount, fee_amount, installments[].amount) PHẢI là số nguyên VNĐ (không dấu chấm/phẩy, không chữ đ/VND).',
            '- Ngày phải có định dạng YYYY-MM-DD. Nếu ảnh chỉ ghi ngày/tháng không có năm, suy luận theo ngày hiện tại: ' . $today . '.',
            '- status của mỗi kỳ chỉ được là "pending" (chưa thanh toán) hoặc "paid" (đã thanh toán).',
            '- Nếu hóa đơn chỉ có 1 kỳ thanh toán, vẫn trả mảng installments gồm 1 phần tử.',
        ]);

        $userText = 'Hãy phân tích ảnh hóa đơn trả sau này và trả về đúng JSON theo schema bắt buộc.';
        if (trim($hint) !== '') {
            $userText .= ' Gợi ý từ người dùng: ' . mb_substr(trim($hint), 0, 200, 'UTF-8');
        }

        $res = $this->chat([
            ['role' => 'system', 'content' => $systemPrompt],
            [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $userText],
                    ['type' => 'image_url', 'image_url' => ['url' => $imageDataUrl]],
                ],
            ],
        ], 0.1, 1400);

        $rawObj = self::parseStrictJsonObject($res['content']);
        $normalized = self::normalizePaylaterPayload($rawObj, $today);

        return [
            'parsed' => $normalized,
            'raw_json' => json_encode($rawObj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            'model' => $res['model'],
        ];
    }

    /**
     * Validate & normalize AI JSON response for PayLater into a safe strict structure.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function normalizePaylaterPayload(array $raw, ?string $todayYmd = null): array
    {
        $today = $todayYmd ?? date('Y-m-d');
        $toInt = static function ($v): int {
            if (is_int($v)) {
                return max(0, $v);
            }
            if (is_float($v)) {
                return max(0, (int) round($v));
            }
            $digits = preg_replace('/[^\d]/', '', (string) $v);
            return $digits !== null && $digits !== '' ? max(0, (int) $digits) : 0;
        };
        $toDate = static function ($v, string $fallback): string {
            $s = trim((string) $v);
            if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $s, $m) === 1) {
                return $m[1];
            }
            if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $s, $m) === 1) {
                return sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
            }
            return $fallback;
        };

        $provider = mb_substr(trim((string) ($raw['provider'] ?? 'Khác')) ?: 'Khác', 0, 80, 'UTF-8');
        $title = mb_substr(trim((string) ($raw['title'] ?? 'Khoản trả sau')) ?: 'Khoản trả sau', 0, 180, 'UTF-8');
        $feeAmount = $toInt($raw['fee_amount'] ?? 0);
        $purchaseDate = $toDate($raw['purchase_date'] ?? '', $today);
        $confidence = isset($raw['confidence']) && is_numeric($raw['confidence'])
            ? max(0.0, min(1.0, round((float) $raw['confidence'], 2)))
            : 0.8;
        $notes = mb_substr(trim((string) ($raw['notes'] ?? '')), 0, 400, 'UTF-8');

        $installments = [];
        $rawInst = is_array($raw['installments'] ?? null) ? $raw['installments'] : [];
        $idx = 1;
        foreach ($rawInst as $item) {
            if (!is_array($item)) {
                continue;
            }
            $amt = $toInt($item['amount'] ?? 0);
            if ($amt <= 0) {
                continue;
            }
            $st = strtolower(trim((string) ($item['status'] ?? 'pending')));
            $installments[] = [
                'period_no' => isset($item['period_no']) && (int) $item['period_no'] > 0 ? (int) $item['period_no'] : $idx,
                'due_date' => $toDate($item['due_date'] ?? '', $purchaseDate),
                'amount' => $amt,
                'status' => $st === 'paid' ? 'paid' : 'pending',
            ];
            $idx++;
        }

        $totalAmount = $toInt($raw['total_amount'] ?? 0);
        $sumInst = 0;
        foreach ($installments as $inst) {
            $sumInst += $inst['amount'];
        }
        if ($totalAmount <= 0 && $sumInst > 0) {
            $totalAmount = $sumInst;
        }
        if (count($installments) === 0 && $totalAmount > 0) {
            $nextMonthDue = date('Y-m-d', strtotime($purchaseDate . ' +30 days') ?: time());
            $installments[] = [
                'period_no' => 1,
                'due_date' => $nextMonthDue,
                'amount' => $totalAmount,
                'status' => 'pending',
            ];
        }

        return [
            'provider' => $provider,
            'title' => $title,
            'total_amount' => $totalAmount,
            'fee_amount' => $feeAmount,
            'purchase_date' => $purchaseDate,
            'installments' => $installments,
            'confidence' => $confidence,
            'notes' => $notes,
        ];
    }

    /**
     * Suggest reasons & categories for a batch of unannotated transactions (strict JSON).
     *
     * @param array<int, array<string, mixed>> $transactions
     * @param array<int, string> $allowedCategories
     * @return array<int, array{id: int, reason: string, category: string}>
     */
    public function suggestTransactionAnnotations(array $transactions, array $allowedCategories): array
    {
        if (count($transactions) === 0) {
            return [];
        }
        $compact = [];
        foreach (array_slice($transactions, 0, 20) as $tx) {
            $compact[] = [
                'id' => (int) $tx['id'],
                'type' => (string) $tx['transfer_type'],
                'amount' => (int) $tx['amount'],
                'content' => mb_substr((string) ($tx['transaction_content'] ?? ''), 0, 120, 'UTF-8'),
            ];
        }

        $systemPrompt = implode("\n", [
            'Bạn là trợ lý phân loại chi tiêu cá nhân tại Việt Nam.',
            'CHỈ TRẢ VỀ 1 JSON OBJECT DUY NHẤT theo format: {"suggestions": [{"id": 123, "reason": "Lý do ngắn gọn tiếng Việt", "category": "Tên danh mục"}]}',
            'Danh mục hợp lệ: ' . implode(', ', $allowedCategories),
            'Không giải thích, không markdown.',
        ]);

        $res = $this->chat([
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => json_encode($compact, JSON_UNESCAPED_UNICODE)],
        ], 0.2, 1200);

        $obj = self::parseStrictJsonObject($res['content']);
        $list = is_array($obj['suggestions'] ?? null) ? $obj['suggestions'] : [];
        $validMap = array_flip($allowedCategories);
        $out = [];
        foreach ($list as $s) {
            if (!is_array($s) || empty($s['id'])) {
                continue;
            }
            $cat = trim((string) ($s['category'] ?? 'Khác'));
            if (!isset($validMap[$cat])) {
                $cat = 'Khác';
            }
            $reason = mb_substr(trim((string) ($s['reason'] ?? '')), 0, 200, 'UTF-8');
            if ($reason === '') {
                continue;
            }
            $out[] = [
                'id' => (int) $s['id'],
                'reason' => $reason,
                'category' => $cat,
            ];
        }
        return $out;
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
        array $openDebts,
        array $extra = []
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

        // Extra Phase 2/3/4 context: TPBank Savings, PayLater, Monthly Budgets & Net Worth
        if (!empty($extra['savings']) && is_array($extra['savings'])) {
            $sav = $extra['savings'];
            $lines[] = '=== QUỸ TIẾT KIỆM TPBANK ===';
            $lines[] = '- Số dư TPBank hiện tại: ' . $fmt((int) ($sav['bank_balance'] ?? 0));
            $lines[] = '- Đã chia vào các hũ: ' . $fmt((int) ($sav['allocated_total'] ?? 0))
                . ' / Mục tiêu: ' . $fmt((int) ($sav['target_total'] ?? 0))
                . ' (' . (float) ($sav['overall_percent'] ?? 0) . '%)';
            foreach (array_slice((array) ($sav['goals'] ?? []), 0, 8) as $g) {
                $lines[] = sprintf(
                    '  * Hũ %s: %s / %s (%s%%)',
                    (string) ($g['name'] ?? ''),
                    $fmt((int) ($g['current_amount'] ?? 0)),
                    $fmt((int) ($g['target_amount'] ?? 0)),
                    (float) ($g['percent'] ?? 0)
                );
            }
        }

        if (!empty($extra['paylater']) && is_array($extra['paylater'])) {
            $plSum = $extra['paylater']['summary'] ?? [];
            $lines[] = '=== QUẢN LÝ TRẢ SAU (BNPL) ===';
            $lines[] = '- Tổng dư nợ trả sau còn lại: ' . $fmt((int) ($plSum['total_remaining'] ?? 0))
                . ' (' . (int) ($plSum['open_plans'] ?? 0) . ' khoản)';
            $lines[] = '- Phải trả trong tháng này: ' . $fmt((int) ($plSum['due_this_month'] ?? 0))
                . ' · Quá hạn: ' . (int) ($plSum['overdue_count'] ?? 0)
                . ' kỳ · Sắp hạn 3 ngày: ' . (int) ($plSum['due_soon_count'] ?? 0) . ' kỳ';
        }

        if (!empty($extra['budgets']) && is_array($extra['budgets'])) {
            $lines[] = "=== NGÂN SÁCH THÁNG {$yearMonth} ===";
            foreach (array_slice($extra['budgets'], 0, 12) as $b) {
                $lines[] = sprintf(
                    '- %s: đã chi %s / hạn mức %s (%s%% — %s)',
                    (string) ($b['category'] ?? ''),
                    $fmt((int) ($b['spent_amount'] ?? 0)),
                    $fmt((int) ($b['limit_amount'] ?? 0)),
                    (float) ($b['percent'] ?? 0),
                    (string) ($b['status'] ?? 'ok')
                );
            }
        }

        if (!empty($extra['networth']) && is_array($extra['networth'])) {
            $nw = $extra['networth'];
            $lines[] = '=== TỔNG TÀI SẢN RÒNG (NET WORTH) ===';
            $lines[] = '- Tài sản ròng ước tính: ' . $fmt((int) ($nw['net_worth'] ?? 0))
                . ' (Tổng tài sản: ' . $fmt((int) ($nw['total_assets'] ?? 0))
                . ' − Tổng nợ/trả sau: ' . $fmt((int) ($nw['total_liabilities'] ?? 0)) . ')';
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
