<?php
/**
 * GET: {ok: true, provider} when the config is found, the selected provider ("gemini" or "claude") has a key
 * and the demo is enabled. Never calls the AI. The page uses it for the status dot and the privacy note.
 */
declare(strict_types=1);

if (function_exists('ini_set')) {
    ini_set('display_errors', '0'); // before loading anything, so a broken deploy can't print file paths
}
define('LISTING_APP', true);
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/config.php';

api_init();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    send_json(405, ['ok' => false, 'error' => 'method'], ['Allow: GET, HEAD']);
}

$app = load_app();
$provider = $app !== null ? ['provider' => $app['cfg']['provider']] : [];
if (!app_ready($app) || storage_dir($app) === null) {
    send_json(503, ['ok' => false, 'error' => 'paused'] + $provider);
}
send_json(200, ['ok' => true] + $provider);
