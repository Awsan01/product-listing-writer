<?php
/**
 * Mock of the Gemini API (REST generateContent) for local tests. Run it with PHP's built-in server:
 *
 *   MOCK_STATE_DIR=/tmp/mock php -S 127.0.0.1:8793 tests/mock-gemini.php
 *
 * and set 'gemini_base_url' => 'http://127.0.0.1:8793' in the test config.
 * It checks the request shape, saves a summary of it to MOCK_STATE_DIR/last-request.json (the same keys
 * tests/mock-anthropic.php writes, plus a few Gemini ones) and answers with the canned listing from
 * tests/mock-listing.php in the requested language, as structured-output JSON text.
 *
 * Markers in the seller's notes trigger error cases:
 *   mock:overloaded-once  first call 503, the retry succeeds      mock:overloaded  always 503
 *   mock:quota            429 RESOURCE_EXHAUSTED, retryDelay 42s  mock:quota-plain 429 without a retry delay
 *   mock:badkey           400 API_KEY_INVALID                     mock:image       400 image error
 *   mock:blocked          the prompt is blocked (promptFeedback)  mock:safety      the reply stops with SAFETY
 *   mock:badjson          text that isn't JSON                    mock:slow        waits 3 seconds
 *   mock:fail-tr          503 for Turkish, normal for the others  mock:refusal     same as mock:safety
 *   mock:thinking-reject  400 for any thinkingConfig (the client must retry without it)
 *   mock:slow-but-ar      Arabic answers at once, the others wait 5 seconds
 *   mock:maxtokens        the reply is cut off in the caption (finishReason MAX_TOKENS)
 */
declare(strict_types=1);

function reply(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Google API error body: {error: {code, message, status, details}}. */
function api_error(int $status, string $code, string $message, array $details = []): never
{
    $e = ['code' => $status, 'message' => $message, 'status' => $code];
    if ($details) {
        $e['details'] = $details;
    }
    reply($status, ['error' => $e]);
}

$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!preg_match('#^/v1beta/models/([A-Za-z0-9._@%-]+):generateContent$#', $path, $pm) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    api_error(404, 'NOT_FOUND', 'Not found');
}
$model = rawurldecode($pm[1]);

// The key belongs in the x-goog-api-key header; this app must never put it in the URL.
if (isset($_GET['key']) || str_contains((string)($_SERVER['QUERY_STRING'] ?? ''), 'key')) {
    api_error(400, 'INVALID_ARGUMENT', 'Test mock: the API key must not be sent in the URL.');
}
$key = (string)($_SERVER['HTTP_X_GOOG_API_KEY'] ?? '');
if ($key === '') {
    api_error(403, 'PERMISSION_DENIED', 'Method doesn\'t allow unregistered callers. Please use an API key.');
}
$req = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($req)) {
    api_error(400, 'INVALID_ARGUMENT', 'Invalid JSON payload received.');
}
foreach (['model', 'messages', 'max_tokens', 'tools', 'toolConfig', 'safetySettings'] as $banned) {
    if (array_key_exists($banned, $req)) {
        api_error(400, 'INVALID_ARGUMENT', "Invalid JSON payload received. Unknown or unexpected name \"$banned\".");
    }
}
$gen = is_array($req['generationConfig'] ?? null) ? $req['generationConfig'] : [];
$thinking = $gen['thinkingConfig'] ?? null;
$parts = $req['contents'][0]['parts'] ?? null;
if (count($req['contents'] ?? []) !== 1 || ($req['contents'][0]['role'] ?? '') !== 'user' || !is_array($parts) || count($parts) !== 2) {
    api_error(400, 'INVALID_ARGUMENT', 'Expected one user content with an image part and a text part');
}
[$imagePart, $textPart] = $parts;
$imageData = base64_decode((string)($imagePart['inlineData']['data'] ?? ''), true);
$size = is_string($imageData) ? @getimagesizefromstring($imageData) : false;
if (!is_array($size) || $size['mime'] !== ($imagePart['inlineData']['mimeType'] ?? '')) {
    api_error(400, 'INVALID_ARGUMENT', 'Unable to process input image. Please retry or report in https://developers.generativeai.google/guide/troubleshooting');
}
$prompt = (string)($textPart['text'] ?? '');
$schema = $gen['responseJsonSchema'] ?? null;
if ($prompt === '' || ($gen['responseMimeType'] ?? '') !== 'application/json' || !is_array($schema) || !is_int($gen['maxOutputTokens'] ?? null)) {
    api_error(400, 'INVALID_ARGUMENT', 'Expected a text part, responseMimeType application/json, responseJsonSchema and maxOutputTokens');
}

// Thinking settings, roughly as the real API checks them.
if (is_array($thinking)) {
    if (str_contains($prompt, 'mock:thinking-reject')) {
        api_error(400, 'INVALID_ARGUMENT', 'Thinking is not supported for this model.');
    }
    $level = $thinking['thinkingLevel'] ?? null;
    $budget = $thinking['thinkingBudget'] ?? null;
    if ($level !== null && $budget !== null) {
        api_error(400, 'INVALID_ARGUMENT', 'Only one of thinkingLevel and thinkingBudget can be set.');
    }
    if ($level !== null && str_starts_with($model, 'gemini-2.5-')) {
        api_error(400, 'INVALID_ARGUMENT', 'thinkingLevel is not supported for this model; use thinkingBudget.');
    }
    if ($level === 'MINIMAL' && $model === 'gemini-3.8-flash') {
        api_error(400, 'INVALID_ARGUMENT', 'Thinking level MINIMAL is not supported for this model.');
    }
    if ($level !== null && !in_array($level, ['MINIMAL', 'LOW', 'MEDIUM', 'HIGH'], true)) {
        api_error(400, 'INVALID_ARGUMENT', 'Invalid value at generation_config.thinking_config.thinking_level');
    }
}

$lang = preg_match('/Write the listing in: (Arabic|English|Turkish)\./', $prompt, $m) ? ['Arabic' => 'ar', 'English' => 'en', 'Turkish' => 'tr'][$m[1]] : 'en';
$ui = preg_match('/seen\.product: what the product is, in (Arabic|English|Turkish)\./', $prompt, $m) ? ['Arabic' => 'ar', 'English' => 'en', 'Turkish' => 'tr'][$m[1]] : 'en';
$fields = $schema['properties']['listing']['required'] ?? [];

$state = getenv('MOCK_STATE_DIR') ?: '';
if ($state !== '') {
    @mkdir($state, 0700, true);
    $summary = [
        'provider' => 'gemini',
        'model' => $model,
        'max_tokens' => $gen['maxOutputTokens'],
        'thinking' => $thinking,
        'mime_type' => $gen['responseMimeType'],
        'schema_strict' => ($schema['additionalProperties'] ?? null) === false && ($schema['properties']['listing']['additionalProperties'] ?? null) === false,
        'api_key' => $key,
        'query_string' => (string)($_SERVER['QUERY_STRING'] ?? ''),
        'image' => ['mime' => $size['mime'], 'width' => $size[0], 'height' => $size[1], 'bytes' => strlen($imageData)],
        'lang' => $lang,
        'ui' => $ui,
        'fields' => $fields,
        'prompt' => $prompt,
    ];
    file_put_contents("$state/last-request.json", json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    file_put_contents("$state/requests.jsonl", json_encode(['model' => $model, 'lang' => $lang, 'thinking' => $thinking]) . "\n", FILE_APPEND | LOCK_EX);
}

// Error cases, chosen by markers in the seller's notes.
if (str_contains($prompt, 'mock:overloaded-once')) {
    $flag = ($state !== '' ? $state : sys_get_temp_dir()) . '/gemini-overloaded-' . md5($prompt);
    if (!is_file($flag)) {
        touch($flag);
        api_error(503, 'UNAVAILABLE', 'The model is overloaded. Please try again later.');
    }
} elseif (str_contains($prompt, 'mock:overloaded') || (str_contains($prompt, 'mock:fail-tr') && $lang === 'tr')) {
    api_error(503, 'UNAVAILABLE', 'The model is overloaded. Please try again later.');
}
if (str_contains($prompt, 'mock:quota-plain')) {
    api_error(429, 'RESOURCE_EXHAUSTED', 'Resource has been exhausted (e.g. check quota).');
}
if (str_contains($prompt, 'mock:quota')) {
    api_error(429, 'RESOURCE_EXHAUSTED', 'You exceeded your current quota, please check your plan and billing details.', [
        ['@type' => 'type.googleapis.com/google.rpc.QuotaFailure', 'violations' => [['quotaMetric' => 'generativelanguage.googleapis.com/generate_content_free_tier_requests', 'quotaId' => 'GenerateRequestsPerMinutePerProjectPerModel-FreeTier']]],
        ['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '41.5s'],
    ]);
}
if (str_contains($prompt, 'mock:badkey')) {
    api_error(400, 'INVALID_ARGUMENT', 'API key not valid. Please pass a valid API key.', [
        ['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'API_KEY_INVALID', 'domain' => 'googleapis.com'],
    ]);
}
if (str_contains($prompt, 'mock:image')) {
    api_error(400, 'INVALID_ARGUMENT', 'Unable to process input image. Please retry or report in https://developers.generativeai.google/guide/troubleshooting');
}
if (str_contains($prompt, 'mock:slow-but-ar')) {
    if ($lang !== 'ar') {
        sleep(5);
    }
} elseif (str_contains($prompt, 'mock:slow')) {
    sleep(3);
}
$usage = ['promptTokenCount' => 1290 + strlen($prompt) % 97, 'candidatesTokenCount' => 370 + count($fields) * 23, 'thoughtsTokenCount' => is_array($thinking) ? 24 : 310];
$usage['totalTokenCount'] = array_sum($usage);
if (str_contains($prompt, 'mock:blocked')) {
    reply(200, ['promptFeedback' => ['blockReason' => 'SAFETY'], 'usageMetadata' => ['promptTokenCount' => $usage['promptTokenCount'], 'totalTokenCount' => $usage['promptTokenCount']], 'modelVersion' => $model]);
}
if (str_contains($prompt, 'mock:safety') || str_contains($prompt, 'mock:refusal')) {
    reply(200, ['candidates' => [['finishReason' => 'SAFETY', 'index' => 0, 'safetyRatings' => [['category' => 'HARM_CATEGORY_DANGEROUS_CONTENT', 'probability' => 'HIGH', 'blocked' => true]]]],
        'usageMetadata' => $usage, 'modelVersion' => $model]);
}

[$seen, $listings] = require __DIR__ . '/mock-listing.php';
$listing = [];
foreach ($fields as $f) {
    $listing[$f] = $listings[$lang][$f] ?? '';
}
$text = (string)json_encode(['seen' => $seen[$ui], 'listing' => $listing], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if (str_contains($prompt, 'mock:badjson')) {
    $text = 'Here is your listing: ' . substr($text, 0, 40);
}
$finish = 'STOP';
if (str_contains($prompt, 'mock:maxtokens') && ($at = strpos($text, '"caption":"')) !== false) {
    $text = mb_strcut($text, 0, $at + 24, 'UTF-8');
    $finish = 'MAX_TOKENS';
}
// A thought-summary part comes first, as with includeThoughts; the client must skip it.
// The JSON text is split over two parts to check that the client joins them.
$first = mb_strcut($text, 0, (int)(strlen($text) / 2), 'UTF-8');
reply(200, [
    'candidates' => [[
        'content' => ['role' => 'model', 'parts' => [
            ['text' => 'Looking at the bottle and the box.', 'thought' => true],
            ['text' => $first],
            ['text' => substr($text, strlen($first))],
        ]],
        'finishReason' => $finish,
        'index' => 0,
    ]],
    'usageMetadata' => $usage,
    'modelVersion' => $model,
    'responseId' => 'mock_' . bin2hex(random_bytes(6)),
]);
