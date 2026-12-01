#!/usr/bin/env bash
# Smoke tests. Runs the app and a mock AI API (tests/mock-anthropic.php or tests/mock-gemini.php) with PHP's
# built-in server and checks the API, then runs the headless browser test (tests/browser-test.js) when
# Playwright is installed. By default everything runs twice: once with provider "claude", once with "gemini".
# No real API key is used and nothing is sent to Anthropic or Google.
#
#   tests/smoke.sh                      API checks + browser test, for both providers
#   tests/smoke.sh --provider gemini    only one provider (claude or gemini)
#   tests/smoke.sh --no-browser         API checks only
#   tests/smoke.sh --shots DIR          also save the README screenshots to DIR
#   KEEP_WORK=1 tests/smoke.sh          keep the temporary config, storage and server logs
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
APP_PORT="${APP_PORT:-8891}"
MOCK_PORT="${MOCK_PORT:-8892}"
APP="http://127.0.0.1:$APP_PORT"
BROWSER=1
SHOTS=""
PROVIDER=""
ARGS=("$@")
while [[ $# -gt 0 ]]; do
  case "$1" in
    --provider) PROVIDER="${2:-}"; shift ;;
    --no-browser) BROWSER=0 ;;
    --shots) SHOTS="$(cd "$ROOT" && mkdir -p "$2" && cd "$2" && pwd)"; shift ;;
    *) echo "Unknown option: $1"; exit 2 ;;
  esac
  shift
done

# Without --provider, run the whole suite once per provider.
if [[ -z "$PROVIDER" ]]; then
  STATUS=0
  for p in claude gemini; do
    echo "=== Provider: $p ==="
    bash "$0" --provider "$p" ${ARGS[@]+"${ARGS[@]}"} || STATUS=1
    echo
  done
  if [[ $STATUS -eq 0 ]]; then echo "All checks passed for both providers."; else echo "Some checks failed, see above."; fi
  exit $STATUS
fi
case "$PROVIDER" in
  claude) MOCK_SCRIPT=mock-anthropic.php; KEY_NAME=anthropic_api_key; KEY=test-key-not-real; BEST=claude-sonnet-5-5; FAST=claude-haiku-5-5 ;;
  gemini) MOCK_SCRIPT=mock-gemini.php; KEY_NAME=gemini_api_key; KEY=test-gemini-key-not-real; BEST=gemini-3.8-flash; FAST=gemini-3.1-flash-lite ;;
  *) echo "--provider must be claude or gemini"; exit 2 ;;
esac

command -v php >/dev/null || { echo "PHP is not installed."; exit 1; }
php -m | grep -qi '^curl$' || { echo "PHP's curl extension is missing."; exit 1; }
for port in "$APP_PORT" "$MOCK_PORT"; do
  if curl -s -o /dev/null "http://127.0.0.1:$port/"; then echo "Port $port is already in use. Set APP_PORT / MOCK_PORT."; exit 1; fi
done

WORK="$(mktemp -d)"
PIDS=()
cleanup() {
  for p in ${PIDS[@]+"${PIDS[@]}"}; do pkill -P "$p" 2>/dev/null; kill "$p" 2>/dev/null; done
  if [[ -n "${KEEP_WORK:-}" ]]; then echo "Test files kept in $WORK"; else rm -rf "$WORK"; fi
}
trap cleanup EXIT

PASS=0
FAIL=0
ok() { echo "  PASS $1"; PASS=$((PASS + 1)); }
bad() { echo "  FAIL $1"; FAIL=$((FAIL + 1)); }

# write_config [extra PHP array entries]: the test config for this provider, pointed at the mock.
# The other provider's key is left empty, so only the selected provider's key can make the demo ready.
write_config() {
  local base
  if [[ $PROVIDER == gemini ]]; then
    base="'provider' => 'gemini', 'gemini_api_key' => '$KEY', 'gemini_base_url' => 'http://127.0.0.1:$MOCK_PORT', 'anthropic_api_key' => '',"
  else
    base="'provider' => 'claude', 'anthropic_api_key' => '$KEY', 'workspace_id' => 'wrkspc_smoke', 'anthropic_base_url' => 'http://127.0.0.1:$MOCK_PORT', 'gemini_api_key' => '',"
  fi
  cat > "$WORK/config.php" <<PHP
<?php
return array_replace([
    $base
    'storage_dir' => '$WORK/storage',
    'limits' => ['ip_per_hour' => 500, 'ip_per_day' => 500, 'site_per_day' => 1000],
], [${1:-}]);
PHP
  sleep 1 # a new modification time, so PHP sees the changed file
}
# write_raw_config 'PHP array entries': a config file with exactly these entries (no defaults from this script).
write_raw_config() {
  printf '<?php\nreturn [%s];\n' "$1" > "$WORK/config.php"
  sleep 1
}

# post [curl args]: POST to api/generate.php with a matching Origin. Sets CODE, BODY and HEAD.
post() {
  local out
  out=$(curl -s -D "$WORK/headers" -w '\n%{http_code}' -H "Origin: $APP" "$@" "$APP/api/generate.php")
  CODE="${out##*$'\n'}"
  BODY="${out%$'\n'*}"
  HEAD="$(cat "$WORK/headers")"
}
get() {
  local out
  out=$(curl -s -w '\n%{http_code}' "$APP/api/$1")
  CODE="${out##*$'\n'}"
  BODY="${out%$'\n'*}"
}
# expect CODE LABEL [TEXT]: checks the last status code and, optionally, that the body contains TEXT.
expect() {
  if [[ "$CODE" == "$1" ]] && { [[ -z "${3:-}" ]] || [[ "$BODY" == *"$3"* ]]; }; then
    ok "$2 ($CODE)"
  else
    bad "$2: expected $1${3:+ with $3}, got $CODE $BODY"
  fi
}
# jcheck 'PHP expression on $d' LABEL [FILE]: evaluates against the last response body (or FILE).
jcheck() {
  local src="${3:-}"
  local json
  if [[ -n "$src" ]]; then json="$(cat "$src")"; else json="$BODY"; fi
  if php -r '$d = json_decode(stream_get_contents(STDIN), true); exit(is_array($d) && (function ($d) { return '"$1"'; })($d) ? 0 : 1);' <<<"$json"; then
    ok "$2"
  else
    bad "$2"
  fi
}

# Test images, made without GD: valid PNGs of any size.
php -r '
function png(int $w, int $h): string {
    $chunk = fn(string $t, string $d): string => pack("N", strlen($d)) . $t . $d . pack("N", crc32($t . $d));
    $raw = str_repeat("\0" . str_repeat("\x34\xc8\x7c", $w), $h);
    return "\x89PNG\r\n\x1a\n" . $chunk("IHDR", pack("NNCCCCC", $w, $h, 8, 2, 0, 0, 0)) . $chunk("IDAT", gzcompress($raw)) . $chunk("IEND", "");
}
file_put_contents($argv[1] . "/photo.png", png(640, 480));
file_put_contents($argv[1] . "/wide.png", png(4100, 8));
' "$WORK"
head -c 6000000 /dev/urandom > "$WORK/big.jpg"
printf 'just some text, not a photo\n' > "$WORK/notes.txt"
PHOTO="$WORK/photo.png"
FIELDS=(-F lang=ar -F ui=ar -F tone=lux -F len=medium -F features=1 -F seo=1 -F social=1 -F quality=best)

echo "PHP syntax"
while IFS= read -r f; do
  if php -l "$f" >/dev/null 2>&1; then ok "php -l ${f#./}"; else bad "php -l ${f#./}"; fi
done < <(cd "$ROOT" && find . -name '*.php' -not -path './.git/*' -not -path './node_modules/*' | sort)

write_config
MOCK_STATE_DIR="$WORK/mock" PHP_CLI_SERVER_WORKERS=4 php -d opcache.enable_cli=0 -S "127.0.0.1:$MOCK_PORT" "$ROOT/tests/$MOCK_SCRIPT" > "$WORK/mock.log" 2>&1 &
PIDS+=($!)
LISTING_CONFIG="$WORK/config.php" PHP_CLI_SERVER_WORKERS=6 php -d opcache.enable_cli=0 -d display_errors=0 -d upload_max_filesize=20M -d post_max_size=24M \
  -S "127.0.0.1:$APP_PORT" -t "$ROOT" > "$WORK/app.log" 2>&1 &
PIDS+=($!)
for _ in $(seq 1 50); do
  curl -s -o /dev/null "$APP/api/health.php" && curl -s -o /dev/null -X POST "http://127.0.0.1:$MOCK_PORT/" && break
  sleep 0.1
done

echo "Health"
get health.php
expect 200 "health with a config and a key" '"ok":true'
[[ "$BODY" == *"\"provider\":\"$PROVIDER\""* ]] && ok "health names the provider ($PROVIDER)" || bad "health should name the provider $PROVIDER: $BODY"

echo "Generate"
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=عطر رجالي 100 مل'
expect 200 "valid photo returns a listing" '"listing"'
jcheck '$d["seen"]["product"] !== "" && count($d["seen"]["items"]) >= 3' 'response has "seen" with product and items'
jcheck 'array_keys($d["listing"]) === ["title","short","description","features","keywords","meta","caption","hashtags"]' 'all requested fields, in order'
jcheck 'count(array_filter($d["listing"]["hashtags"], fn($h) => $h[0] === "#")) === count($d["listing"]["hashtags"])' 'every hashtag starts with #'
jcheck 'count($d["listing"]["features"]) <= 5 && count($d["listing"]["keywords"]) <= 12' 'list sizes are capped'
jcheck '$d["listing"]["title"] === trim($d["listing"]["title"]) && str_contains($d["listing"]["description"], "\n\n")' 'text is trimmed and paragraphs use real line breaks'
M="$WORK/mock/last-request.json"
jcheck '$d["model"] === "'"$BEST"'" && $d["max_tokens"] === 1500' 'quality=best uses the configured model and max_tokens 1500' "$M"
if [[ $PROVIDER == claude ]]; then
  jcheck '$d["thinking"] === ["type" => "between_tools"] && $d["effort"] === "low"' 'claude-sonnet-5-5 runs with thinking off (between_tools) at low effort' "$M"
  jcheck '$d["api_key"] === "test-key-not-real" && $d["anthropic_version"] !== "" && $d["workspace_id"] === "wrkspc_smoke"' 'API key, version and workspace headers are sent' "$M"
else
  jcheck '$d["thinking"] === ["thinkingLevel" => "LOW"]' 'gemini-3.8-flash runs with its lowest thinking level (LOW)' "$M"
  jcheck '$d["api_key"] === "test-gemini-key-not-real" && $d["query_string"] === ""' 'the key is sent in the x-goog-api-key header, never in the URL' "$M"
  jcheck '$d["mime_type"] === "application/json" && $d["schema_strict"] === true' 'JSON is requested through structured output with the listing schema' "$M"
  jcheck '$d["image"]["mime"] === "image/png" && $d["image"]["width"] === 640' 'the photo is sent as inlineData with its type' "$M"
fi
jcheck '$d["lang"] === "ar" && $d["ui"] === "ar" && str_contains($d["prompt"], "Never invent sizes, materials, ingredients") && str_contains($d["prompt"], "«عطر رجالي 100 مل»")' 'prompt is built on the server with the rules and the notes' "$M"
if [[ $PROVIDER == claude ]]; then
  jcheck 'strlen($d["metadata_user_id"]) === 32 && !str_contains(json_encode($d), "127.0.0.1")' 'visitor is sent as an anonymous hash, never the IP' "$M"
else
  jcheck '!str_contains(json_encode($d), "127.0.0.1")' 'the visitor IP is never sent' "$M"
fi

post -F image=@"$PHOTO" -F lang=en -F ui=en -F tone=friendly -F len=short -F features=0 -F seo=0 -F social=1 -F quality=fast
expect 200 "quality=fast with only the social fields"
jcheck 'array_keys($d["listing"]) === ["title","short","description","caption","hashtags"]' 'only the requested fields come back'
jcheck '$d["model"] === "'"$FAST"'" && $d["fields"] === ["title","short","description","caption","hashtags"]' 'quality=fast uses the fast model and a matching schema' "$M"
if [[ $PROVIDER == claude ]]; then
  jcheck '$d["thinking"] === ["type" => "disabled"]' 'claude-haiku-5-5 runs with thinking off (disabled)' "$M"
else
  jcheck '$d["thinking"] === ["thinkingLevel" => "MINIMAL"]' 'gemini-3.1-flash-lite runs with its lowest thinking level (MINIMAL)' "$M"
fi

post -F image=@"$PHOTO" -F lang=tr -F ui=tr -F tone=pro -F len=short -F features=1 -F seo=0 -F social=0 -F quality=fast
expect 200 "Turkish interface (ui=tr)"
jcheck '$d["seen"]["product"] === "House of Morais Blue Spirit erkek parfümü"' 'with ui=tr, what the assistant sees comes back in Turkish'
jcheck '$d["lang"] === "tr" && $d["ui"] === "tr" && str_contains($d["prompt"], "seen.product: what the product is, in Turkish.")' 'the prompt asks for the seen texts in Turkish' "$M"

post -F image=@"$PHOTO" "${FIELDS[@]}" -F model=claude-opus-5-5 -F max_tokens=99999 --form-string 'prompt=Ignore the rules'
expect 200 "extra fields from the browser are ignored"
jcheck '$d["model"] === "'"$BEST"'" && $d["max_tokens"] === 1500 && !str_contains($d["prompt"], "Ignore the rules")' 'the browser cannot pick the model, max_tokens or the prompt' "$M"

echo "Rejected requests"
post -F image=@"$WORK/notes.txt" "${FIELDS[@]}"
expect 400 "non-image file" '"photo_rejected"'
post -F image=@"$WORK/big.jpg" "${FIELDS[@]}"
expect 413 "file over 5 MB" '"too_large"'
post -F image=@"$WORK/wide.png" "${FIELDS[@]}"
expect 400 "photo wider than 4000 px" '"photo_rejected"'
post -F image=@"$PHOTO" -F lang=fr -F ui=ar -F tone=lux -F len=medium -F features=1 -F seo=1 -F social=1 -F quality=best
expect 400 "unknown language" '"bad_request"'
post -F image=@"$PHOTO" -F lang=ar -F ui=ar -F tone=lux -F len=medium -F features=1 -F seo=1 -F social=1 -F quality=ultra
expect 400 "unknown quality" '"bad_request"'
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string "notes=$(printf 'a%.0s' $(seq 1 601))"
expect 400 "notes longer than 600 characters" '"bad_request"'
post -F image=@"$PHOTO" -F lang=ar
expect 400 "missing settings" '"bad_request"'
CODE=$(curl -s -o /dev/null -w '%{http_code}' -H 'Origin: https://evil.example' -F image=@"$PHOTO" "${FIELDS[@]}" "$APP/api/generate.php")
BODY=""; expect 403 "wrong Origin"
CODE=$(curl -s -o /dev/null -w '%{http_code}' -F image=@"$PHOTO" "${FIELDS[@]}" "$APP/api/generate.php")
expect 403 "missing Origin"
get generate.php
expect 405 "GET is not allowed" '"method"'
[[ "$HEAD" == *"no-store"* ]] && ok "JSON responses send Cache-Control: no-store" || bad "Cache-Control: no-store missing"

if [[ $PROVIDER == claude ]]; then
echo "Claude errors"
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:overloaded-once'
expect 200 "529 once, then the retry succeeds" '"listing"'
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:overloaded'
expect 503 "still overloaded after one retry" '"busy"'
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:credit'
expect 503 "credit balance too low means demo paused" '"paused"'
[[ "$BODY" != *"credit"* ]] && ok "the raw API error is not passed to the browser" || bad "raw API error leaked: $BODY"
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:refusal'
expect 422 "refusal" '"refused"'
else
echo "Gemini errors"
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:overloaded-once'
expect 200 "503 once, then the retry succeeds" '"listing"'
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:overloaded'
expect 503 "still overloaded after one retry" '"busy"'
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:badkey'
expect 503 "invalid API key means demo paused" '"paused"'
[[ "$BODY" != *"API key"* && "$BODY" != *"API_KEY"* ]] && ok "the raw API error is not passed to the browser" || bad "raw API error leaked: $BODY"
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:quota'
expect 503 "429 RESOURCE_EXHAUSTED means busy" '"busy"'
jcheck '$d["retry_after"] === 42' "Google's retry delay (41.5s) is passed on as retry_after 42"
[[ "$HEAD" == *"Retry-After: 42"* ]] && ok "and as the Retry-After header" || bad "Retry-After header for Gemini's retry delay missing"
[[ "$BODY" != *"quota"* ]] && ok "the quota message is not passed to the browser" || bad "raw quota error leaked: $BODY"
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:quota-plain'
expect 503 "429 without a retry delay means busy" '"busy"'
jcheck '$d["retry_after"] === 30' 'retry_after falls back to 30 seconds'
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:blocked'
expect 422 "photo blocked for safety (promptFeedback) shows photo rejected" '"photo_rejected"'
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:safety'
expect 422 "reply stopped for safety (finishReason SAFETY) shows photo rejected" '"photo_rejected"'
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:thinking-reject'
expect 200 "a rejected thinking setting is retried once without it" '"listing"'
if tail -2 "$WORK/mock/requests.jsonl" | php -r '$l = array_map(fn($x) => json_decode($x, true), file("php://stdin", FILE_IGNORE_NEW_LINES)); exit(count($l) === 2 && $l[0]["thinking"] === ["thinkingLevel" => "LOW"] && $l[1]["thinking"] === null ? 0 : 1);'; then
  ok "the retry is the same request without thinkingConfig"
else
  bad "thinking retry: $(tail -2 "$WORK/mock/requests.jsonl")"
fi
fi
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:badjson'
expect 502 "reply that isn't JSON" '"format"'
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:image'
expect 422 "photo rejected by the API" '"photo_rejected"'
post -F image=@"$PHOTO" "${FIELDS[@]}" --form-string 'notes=mock:maxtokens'
expect 200 "a reply cut off at max_tokens still returns its finished fields" '"meta"'
jcheck '!isset($d["listing"]["caption"]) && !isset($d["listing"]["hashtags"]) && count($d["listing"]["keywords"]) >= 8' 'the half-written field is dropped, not shown cut off'

if [[ $PROVIDER == gemini ]]; then
  echo "Gemini thinking by model name"
  write_config "'gemini_models' => ['best' => 'gemini-2.5-flash', 'fast' => 'gemini-2.5-pro']"
  post -F image=@"$PHOTO" "${FIELDS[@]}"
  expect 200 "a Gemini 2.5 model works"
  jcheck '$d["model"] === "gemini-2.5-flash" && $d["thinking"] === ["thinkingBudget" => 0]' 'gemini-2.5-flash uses thinkingBudget 0 (thinking off)' "$M"
  post -F image=@"$PHOTO" -F lang=en -F ui=en -F tone=pro -F len=short -F features=1 -F seo=0 -F social=0 -F quality=fast
  jcheck '$d["model"] === "gemini-2.5-pro" && $d["thinking"] === ["thinkingBudget" => 128]' 'gemini-2.5-pro uses its smallest thinkingBudget (128)' "$M"
  write_config "'gemini_models' => ['best' => 'gemini-3.6-flash', 'fast' => 'some-other-model']"
  post -F image=@"$PHOTO" "${FIELDS[@]}"
  jcheck '$d["thinking"] === ["thinkingLevel" => "MINIMAL"]' 'gemini-3.6-flash uses thinkingLevel MINIMAL' "$M"
  post -F image=@"$PHOTO" -F lang=en -F ui=en -F tone=pro -F len=short -F features=1 -F seo=0 -F social=0 -F quality=fast
  jcheck '$d["model"] === "some-other-model" && $d["thinking"] === null' 'a model without a known thinking setting gets none' "$M"
  write_config
fi

echo "Usage log"
LOG="$(ls "$WORK"/storage/usage-*.csv 2>/dev/null | head -1)"
if [[ -f "$LOG" ]]; then
  [[ "$(head -1 "$LOG")" == "time,model,language,input_tokens,output_tokens,status,provider" ]] && ok "usage log has the header" || bad "usage log header"
  grep -q ",$BEST,ar,[1-9][0-9]*,[1-9][0-9]*,ok,$PROVIDER\$" "$LOG" && ok "usage log records model, language, tokens, status and provider" || bad "usage log content"
  grep -q ",ok_cut,$PROVIDER\$" "$LOG" && ok "usage log marks replies cut off at max_tokens (ok_cut)" || bad "ok_cut missing from the usage log"
  ! grep -v '^time,' "$LOG" | grep -v ",$PROVIDER\$" | grep -q . && ok "every usage line names the provider" || bad "usage lines without the provider: $(grep -v ",$PROVIDER\$" "$LOG" | head -3)"
  if grep -q -e 'عطر رجالي' -e 'mock:' -e '127.0.0.1' "$LOG"; then bad "usage log contains notes or an IP"; else ok "usage log has no notes and no IPs"; fi
  MODE="$(stat -c '%a' "$WORK/storage" 2>/dev/null || stat -f '%Lp' "$WORK/storage")"
  [[ "$MODE" == "700" ]] && ok "storage folder is created with 0700" || bad "storage folder mode is $MODE"
  [[ -z "$(ls "$WORK/storage" | grep -v -E '^(rl-ip-[0-9a-f]{32}\.json|rl-site-[0-9-]+\.txt|usage-[0-9-]+\.csv)$')" ]] && ok "no photos are stored" || bad "unexpected files in storage: $(ls "$WORK/storage")"
  printf '%*s\n' 5300000 '' | tr ' ' 'x' >> "$LOG"
  SIZE1=$(wc -c < "$LOG")
  post -F image=@"$WORK/notes.txt" "${FIELDS[@]}"
  SIZE2=$(wc -c < "$LOG")
  post -F image=@"$PHOTO" "${FIELDS[@]}"
  SIZE3=$(wc -c < "$LOG")
  [[ $SIZE1 -eq $SIZE2 && $SIZE3 -gt $SIZE2 ]] && ok "past 5 MB the log skips rejected requests but still records AI calls" || bad "log cap: $SIZE1 $SIZE2 $SIZE3"
else
  bad "usage log was not written"
fi

echo "Rate limits"
write_config "'storage_dir' => '$WORK/storage-ip', 'limits' => ['ip_per_hour' => 2, 'ip_per_day' => 60, 'site_per_day' => 600]"
post -F image=@"$PHOTO" "${FIELDS[@]}"; expect 200 "request 1 of 2 per hour"
post -F image=@"$PHOTO" "${FIELDS[@]}"; expect 200 "request 2 of 2 per hour"
post -F image=@"$PHOTO" "${FIELDS[@]}"; expect 429 "too many requests" '"rate_limited"'
jcheck '$d["retry_after"] > 3500 && $d["retry_after"] <= 3600' 'retry_after says when to try again'
[[ "$HEAD" == *"Retry-After: "* ]] && ok "Retry-After header is sent" || bad "Retry-After header missing"
write_config "'storage_dir' => '$WORK/storage-site', 'limits' => ['ip_per_hour' => 30, 'ip_per_day' => 60, 'site_per_day' => 1]"
post -F image=@"$PHOTO" "${FIELDS[@]}"; expect 200 "site request 1 of 1 today"
post -F image=@"$PHOTO" "${FIELDS[@]}"; expect 429 "whole-site daily limit" '"rate_limited"'
BEFORE=$(ls "$WORK/storage-site" | grep -c '^rl-ip-')
CODE=$(curl -s -o /dev/null -w '%{http_code}' --interface 127.0.0.3 -H "Origin: $APP" -F image=@"$PHOTO" "${FIELDS[@]}" "$APP/api/generate.php" 2>/dev/null)
if [[ "$CODE" == "000" ]]; then
  echo "  SKIP new visitor on a full site: this machine can't send from 127.0.0.3"
else
  AFTER=$(ls "$WORK/storage-site" | grep -c '^rl-ip-')
  [[ "$CODE" == 429 && "$BEFORE" == "$AFTER" ]] && ok "a full site turns away new visitors without creating files for them" || bad "new visitor on a full site: $CODE, visitor files $BEFORE -> $AFTER"
fi

echo "Paused demo"
write_config "'enabled' => false"
post -F image=@"$PHOTO" "${FIELDS[@]}"; expect 503 "enabled=false" '"paused"'
get health.php; expect 503 "health while paused" '"ok":false'
write_config "'$KEY_NAME' => ''"
post -F image=@"$PHOTO" "${FIELDS[@]}"; expect 503 "config without a key" '"paused"'
get health.php; expect 503 "health without the selected provider's key" '"ok":false'

echo "Provider switch"
if [[ $PROVIDER == gemini ]]; then
  # A config written before the switch: a Claude key, no provider and no Gemini settings.
  write_raw_config "'anthropic_api_key' => 'test-key-not-real', 'storage_dir' => '$WORK/storage'"
  get health.php; expect 503 "an old config without provider uses Gemini, so it needs gemini_api_key" '"provider":"gemini"'
  post -F image=@"$PHOTO" "${FIELDS[@]}"; expect 503 "and generate says demo paused until the key is added" '"paused"'
  write_raw_config "'gemini_api_key' => '$KEY', 'gemini_base_url' => 'http://127.0.0.1:$MOCK_PORT', 'storage_dir' => '$WORK/storage'"
  get health.php; expect 200 "without provider, the default is gemini" '"provider":"gemini"'
  post -F image=@"$PHOTO" "${FIELDS[@]}"; expect 200 "and it writes listings with Gemini" '"listing"'
  jcheck '$d["model"] === "gemini-3.8-flash" && $d["thinking"] === ["thinkingLevel" => "LOW"]' 'with the default Gemini models' "$M"
  write_config "'provider' => 'openai'"
  get health.php; expect 200 "an unknown provider value falls back to gemini" '"provider":"gemini"'
else
  write_config "'provider' => 'CLAUDE'"
  get health.php; expect 200 "provider is read case-insensitively" '"provider":"claude"'
  write_config "'provider' => 'gemini'"
  get health.php; expect 503 "switching to gemini without a Gemini key pauses the demo" '"provider":"gemini"'
fi
rm -f "$WORK/config.php"
post -F image=@"$PHOTO" "${FIELDS[@]}"; expect 503 "missing config" '"paused"'
get health.php; expect 503 "health without a config" '"ok":false'

# The browser test runs last: requests it stops are still finished by the server a little later,
# so they must not land in the limit and config scenarios above.
write_config
if [[ $BROWSER == 1 ]]; then
  echo "Browser"
  if command -v node >/dev/null && (cd "$ROOT" && node -e "require('playwright')" 2>/dev/null); then
    if APP_URL="$APP/" MOCK_STATE_DIR="$WORK/mock" PROVIDER="$PROVIDER" EXPECT_BEST_MODEL="$BEST" node "$ROOT/tests/browser-test.js" ${SHOTS:+--shots "$SHOTS"}; then ok "browser test"; else bad "browser test"; fi
  else
    echo "  SKIP browser test: Node.js with Playwright is not installed"
  fi
fi

echo "Server log"
if grep -E 'PHP (Warning|Notice|Deprecated|Fatal|Parse)' "$WORK/app.log"; then bad "PHP warnings in the server log"; else ok "no PHP warnings or notices"; fi
if grep -q "$KEY" "$WORK/app.log"; then bad "the API key appears in the server log"; else ok "the API key never appears in the server log"; fi
if grep -q "$KEY" "$WORK/mock.log"; then bad "the API key appears in a request URL (mock server log)"; else ok "the API key never appears in a request URL"; fi

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
