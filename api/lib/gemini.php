<?php
/**
 * Google Gemini API (REST generateContent) over plain cURL: builds the request, sends it, and turns the reply
 * into a clean listing or a short error code, the same way anthropic.php does for Claude.
 * The key goes in the x-goog-api-key header, never in the URL. The key, raw API errors and stack traces
 * never reach the browser.
 */
declare(strict_types=1);

if (!defined('LISTING_APP')) {
    http_response_code(404);
    exit;
}

/** Total time for the Gemini call, including retries. */
const GEMINI_TIMEOUT = 90;

/**
 * The lowest thinking level each known Gemini 3 model accepts (from Google's thinking docs).
 * Other models are matched by name in gemini_thinking().
 */
const GEMINI_LOWEST_LEVEL = [
    'gemini-3.8-flash' => 'LOW',          // "minimal" is not supported on this model
    'gemini-3.6-flash' => 'MINIMAL',
    'gemini-3.5-flash-lite' => 'MINIMAL',
    'gemini-3.1-flash-lite' => 'MINIMAL',
    'gemini-3-flash-preview' => 'MINIMAL',
];

/** Candidate finish reasons and prompt block reasons that mean Gemini blocked the photo or the reply. */
const GEMINI_BLOCKED = ['SAFETY', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'IMAGE_SAFETY', 'IMAGE_PROHIBITED_CONTENT'];

/**
 * Thinking kept as low as the model allows, so max_tokens goes to the listing (thinking tokens count toward it).
 * Gemini 3 and newer use thinkingLevel; Gemini 2.5 uses thinkingBudget. Returns null for other models.
 */
function gemini_thinking(string $model): ?array
{
    $m = strtolower($model);
    if (isset(GEMINI_LOWEST_LEVEL[$m])) {
        return ['thinkingLevel' => GEMINI_LOWEST_LEVEL[$m]];
    }
    if (preg_match('/^gemini-2\.5-/', $m)) {
        // 2.5 Flash and Flash-Lite can switch thinking off; 2.5 Pro can't and its smallest budget is 128.
        return ['thinkingBudget' => str_contains($m, 'pro') ? 128 : 0];
    }
    if (preg_match('/^gemini-([3-9]|[1-9]\d)(\.|-)/', $m)) {
        // Flash-Lite models go down to "minimal"; "low" is the lowest level the other models share.
        return ['thinkingLevel' => str_contains($m, 'flash-lite') ? 'MINIMAL' : 'LOW'];
    }
    return null;
}

/** One photo and one language. JSON comes back through structured output (responseJsonSchema). */
function gemini_payload(array $cfg, array $o, array $img): array
{
    $model = $cfg['gemini_models'][$o['quality']];
    $generation = [
        'responseMimeType' => 'application/json',
        'responseJsonSchema' => listing_schema($o),
        'maxOutputTokens' => $cfg['max_tokens'],
    ];
    $thinking = gemini_thinking($model);
    if ($thinking !== null) {
        $generation['thinkingConfig'] = $thinking;
    }
    return [
        'contents' => [[
            'role' => 'user',
            'parts' => [
                ['inlineData' => ['mimeType' => $img['mime'], 'data' => base64_encode($img['data'])]],
                ['text' => build_prompt($o)],
            ],
        ]],
        'generationConfig' => $generation,
    ];
}

/**
 * Sends the request. If the API rejects the thinking setting, retries once without it.
 * Retries once on a 5xx (overloaded or unavailable) while enough time is left.
 */
function gemini_send(array $cfg, array $payload, string $model): array
{
    $headers = [
        'content-type: application/json',
        'accept: application/json',
        'x-goog-api-key: ' . $cfg['gemini_api_key'],
    ];
    $url = $cfg['gemini_base_url'] . '/v1beta/models/' . rawurlencode($model) . ':generateContent';
    $start = microtime(true);
    $thinkingRetried = false;
    $serverRetried = false;
    while (true) {
        $left = GEMINI_TIMEOUT - (microtime(true) - $start);
        $body = (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $res = http_post($url, $body, $headers, max(5, (int)floor($left)));
        $timeLeft = GEMINI_TIMEOUT - (microtime(true) - $start);

        if (!$thinkingRetried && $res['status'] === 400 && isset($payload['generationConfig']['thinkingConfig'])
            && str_contains(strtolower(gemini_error($res['body'])['message']), 'thinking') && $timeLeft >= 15) {
            $thinkingRetried = true;
            error_log('listing-writer: Gemini rejected the thinking setting for ' . $model . ', retrying once without it');
            unset($payload['generationConfig']['thinkingConfig']);
            continue;
        }

        $retryable = $res['status'] >= 500 && $res['status'] <= 599;
        if ($serverRetried || !$retryable) {
            return $res;
        }
        $serverRetried = true;
        $pause = min(3, max(1, $res['retry_after']));
        if ($timeLeft - $pause < 15) {
            return $res;
        }
        sleep($pause);
    }
}

/**
 * Reads a Google API error body: {error: {code, message, status, details[]}}.
 * Returns ['status' => e.g. RESOURCE_EXHAUSTED, 'message', 'reasons' => ErrorInfo reasons, 'retry' => seconds or 0].
 */
function gemini_error($b): array
{
    $e = is_array($b) && is_array($b['error'] ?? null) ? $b['error'] : [];
    $status = is_string($e['status'] ?? null) ? $e['status'] : (is_string($e['code'] ?? null) ? $e['code'] : '');
    $out = ['status' => strtoupper($status), 'message' => is_string($e['message'] ?? null) ? $e['message'] : '', 'reasons' => [], 'retry' => 0];
    foreach (is_array($e['details'] ?? null) ? $e['details'] : [] as $d) {
        if (!is_array($d)) {
            continue;
        }
        if (is_string($d['reason'] ?? null)) {
            $out['reasons'][] = strtoupper($d['reason']);
        }
        // google.rpc.RetryInfo: {"retryDelay": "37s"}
        if (is_string($d['retryDelay'] ?? null) && preg_match('/^(\d+(?:\.\d+)?)s$/', $d['retryDelay'], $m)) {
            $out['retry'] = (int)ceil((float)$m[1]);
        }
    }
    return $out;
}

/**
 * Turns the API reply into the browser response.
 * Returns ['ok', 'http', 'body', 'retry_after', 'log', 'model', 'in', 'out'], like anthropic_outcome().
 */
function gemini_outcome(array $res, array $o): array
{
    $b = $res['body'] ?? null;
    $usage = is_array($b) && is_array($b['usageMetadata'] ?? null) ? $b['usageMetadata'] : [];
    $base = [
        'ok' => false,
        'retry_after' => 0,
        'model' => is_array($b) && is_string($b['modelVersion'] ?? null) ? $b['modelVersion'] : '',
        'in' => (int)($usage['promptTokenCount'] ?? 0) + (int)($usage['toolUsePromptTokenCount'] ?? 0),
        // Thinking tokens are billed as output.
        'out' => (int)($usage['candidatesTokenCount'] ?? 0) + (int)($usage['thoughtsTokenCount'] ?? 0),
    ];
    $err = gemini_error($b);
    $fail = static function (int $http, string $code, string $log, int $retry = 0) use ($base, $res, $err): array {
        if (!str_starts_with($log, 'blocked_')) {
            // Defensive: never log anything that looks like a Google API key.
            $msg = (string)preg_replace('/AIza[0-9A-Za-z_-]{20,}/', '[key]', substr($err['message'], 0, 300));
            error_log(sprintf('listing-writer: Gemini call failed: %s (HTTP %d %s %s)', $log, $res['status'], $err['status'], $msg));
        }
        return array_merge($base, ['http' => $http, 'body' => ['error' => $code], 'retry_after' => $retry, 'log' => $log]);
    };

    if ($res['net'] !== '') {
        return $fail(503, 'busy', 'busy_' . $res['net']);
    }
    $s = $res['status'];
    if ($s === 200 && is_array($b)) {
        $block = strtoupper((string)($b['promptFeedback']['blockReason'] ?? ''));
        if ($block !== '' && $block !== 'BLOCK_REASON_UNSPECIFIED') {
            return $fail(422, 'photo_rejected', 'blocked_' . strtolower($block));
        }
        $cand = is_array($b['candidates'][0] ?? null) ? $b['candidates'][0] : null;
        $finish = strtoupper((string)($cand['finishReason'] ?? ''));
        if (in_array($finish, GEMINI_BLOCKED, true)) {
            return $fail(422, 'photo_rejected', 'blocked_' . strtolower($finish));
        }
        $text = '';
        foreach (is_array($cand['content']['parts'] ?? null) ? $cand['content']['parts'] : [] as $part) {
            if (is_array($part) && empty($part['thought']) && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }
        $data = json_decode(trim($text), true);
        $cut = false;
        if (!is_array($data) && $finish === 'MAX_TOKENS') {
            // Cut off by maxOutputTokens: keep the fields that were finished.
            $data = json_salvage(trim($text));
            $cut = is_array($data);
        }
        $clean = is_array($data) ? sanitize_result($data, $o) : null;
        if ($clean === null) {
            return $fail(502, 'format', $finish === 'MAX_TOKENS' ? 'max_tokens' : 'bad_output');
        }
        return array_merge($base, ['ok' => true, 'http' => 200, 'body' => $clean, 'log' => $cut ? 'ok_cut' : 'ok']);
    }

    $msg = strtolower($err['message']);
    $badKey = in_array($s, [401, 403], true) || in_array($err['status'], ['UNAUTHENTICATED', 'PERMISSION_DENIED'], true)
        || (bool)array_intersect($err['reasons'], ['API_KEY_INVALID', 'API_KEY_EXPIRED', 'API_KEY_SERVICE_BLOCKED'])
        || ($s === 400 && str_contains($msg, 'api key'));
    if ($badKey) {
        return $fail(503, 'paused', 'paused_key');
    }
    if ($s === 404) {
        return $fail(503, 'paused', 'paused_404');
    }
    if ($err['status'] === 'FAILED_PRECONDITION') {
        // For example: the free tier is not available in the server's region.
        return $fail(503, 'paused', 'paused_precondition');
    }
    if ($s === 429 || $err['status'] === 'RESOURCE_EXHAUSTED') {
        $wait = $err['retry'] > 0 ? $err['retry'] : $res['retry_after'];
        return $fail(503, 'busy', 'busy_429', $wait > 0 ? min(3600, $wait) : 30);
    }
    if ($s === 413) {
        return $fail(413, 'too_large', 'too_large');
    }
    if ($s === 400 && str_contains($msg, 'image')) {
        return $fail(422, 'photo_rejected', 'photo_rejected');
    }
    if ($s >= 500 || $s === 0) {
        return $fail(503, 'busy', 'busy_' . $s);
    }
    return $fail(502, 'server', 'error_' . $s);
}
