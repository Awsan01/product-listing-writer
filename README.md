# Product listing writer

**Live demo: [listing.awsankhaled.com](https://listing.awsankhaled.com)**

Upload up to 10 product photos and get ready-to-paste store listings in Arabic, English and Turkish:
a title, a short and a full description, feature points, SEO keywords, a meta description, an Instagram
caption and hashtags. Pick the tone, length and sections, edit any field in place, copy it with one click,
or export everything as CSV for Excel or Google Sheets. The interface works in Arabic (right to left),
English and Turkish, on desktop and on phones.

![Desktop: upload area and settings](docs/screenshots/desktop.png)

<p>
  <img src="docs/screenshots/listing.png" alt="A finished listing with language tabs and copy buttons" width="64%">
  <img src="docs/screenshots/phone.png" alt="The same listing on a phone" width="31%">
</p>

<sub>The screenshots are taken by <code>tests/browser-test.js</code> against the mock API, so the listing text is sample text. Product photo: House of Morais "Blue Spirit" Eau de Parfum.</sub>

## How it works

1. The page shrinks each photo to at most 1568 px on the long side and converts it to JPEG in the browser.
2. For each product it sends one request per selected language to `api/generate.php`, in parallel, with at most
   3 requests at a time on the page. Each language tab fills in as its result arrives; a language that fails shows
   its error and a retry button on its own tab. **Generate all** still goes product by product.
3. `api/generate.php` checks the Origin header, the rate limits, every form value and the photo itself,
   then builds the prompt on the server. The browser never sends prompt text or a model name.
4. The server calls the AI provider chosen in the config (Google Gemini by default, or Claude) with the photo,
   the prompt and a JSON schema (structured output), so the reply is always valid JSON: `{seen: {product, items[]}, listing: {title, short, description, ...}}`.
   Only the sections you picked are in the schema.
5. The reply is trimmed, capped and cleaned (hashtags always start with `#`), then sent to the browser as
   `{seen, listing}`, or as `{error: code}` with a friendly Arabic, English or Turkish message on the page.

`api/health.php` tells the page whether the demo is ready (the status dot in the header) and which provider it uses,
without calling the AI. When the provider is Gemini, the page shows a free-plan notice with a contact link under the
upload area and under the "busy" and "limit reached" errors.

## Project structure

```
index.html              The whole front end: inline CSS and JS, Arabic/English/Turkish interface
favicon.svg, apple-touch-icon.png, og-image.png
api/
  generate.php          POST multipart/form-data -> {seen, listing} or {error}
  health.php            GET -> {ok: true, provider} when the config is found and the provider has a key
  lib/                  Server-only code, blocked from the web
    config.php          Finds and loads the private config, prepares the storage folder
    limits.php          Rate limits and the usage log (files + flock)
    listing.php         Form validation, the prompt, the JSON schema and the output sanitizer
    gemini.php          The Gemini API call (REST generateContent) over cURL, retries and error mapping
    anthropic.php       The Claude API call over cURL, retries and error mapping
    http.php            JSON responses, Origin check, anonymous visitor key, the shared cURL POST
config.example.php      Template for the private config file
.htaccess               LiteSpeed/Apache rules: blocks private files, sets security headers
tests/
  smoke.sh              API checks with php -S and a mock, then the browser test
  browser-test.js       Headless Chromium checks and the README screenshots
  mock-gemini.php       A fake Gemini API for tests (no key, no cost)
  mock-anthropic.php    A fake Claude API for tests (no key, no cost)
  mock-listing.php      The sample listing both mocks return
  check-deploy.sh       Checks a live site: blocked paths, health check, headers
docs/screenshots/       README images
```

Plain PHP 8.1+ with cURL: no SDK, no Composer and no build step.

## Deploying on Hostinger

Hostinger's Git deployment copies the files from `main` as they are into the site folder.
The API key lives in a private file one level above `public_html`, where the web server can't serve it.

1. **Create the subdomain.** In hPanel, open **Domains → Subdomains** and create `listing` for `awsankhaled.com`.
   Note its folder, usually `public_html/listing`. If hPanel put a default page in it, delete it in
   **File Manager**: Git deployment needs an empty folder.
2. **Pick PHP 8.1 or newer.** In **Advanced → PHP Configuration**, choose PHP 8.1+ (8.3 recommended).
   The `curl` extension is on by default.
3. **Connect the repository.** In **Advanced → Git**:
   - Repository: `https://github.com/Awsan01/product-listing-writer.git`. For a private repository, use the SSH
     address (`git@github.com:Awsan01/product-listing-writer.git`) and add the SSH key hPanel shows there as a
     read-only **Deploy key** in GitHub (repository **Settings → Deploy keys**).
   - Branch: `main`
   - Directory: `listing` (the subdomain folder, relative to `public_html`)

   Click **Create**, then **Deploy**. To redeploy on every push, turn on **Auto deployment**, copy the webhook URL
   and add it in GitHub under **Settings → Webhooks** (push events only).
4. **Create the private config.** In **File Manager**, go to `domains/awsankhaled.com/`, the folder that contains
   `public_html`. Create a folder named `private` and, inside it, a file named `listing-config.php`. Paste the
   contents of [`config.example.php`](config.example.php) and put your Gemini API key in `gemini_api_key`
   (see [Choosing the AI provider](#choosing-the-ai-provider) for a free key). To use Claude instead, set
   `'provider' => 'claude'` and put your Claude key in `anthropic_api_key`
   (create one at [platform.claude.com/settings/keys](https://platform.claude.com/settings/keys)).
   Set the folder's permissions to `700` and the file's to `600`.

   ```
   domains/awsankhaled.com/
   ├── private/
   │   ├── listing-config.php      <- your key (create this)
   │   └── listing-storage/        <- created by the app: rate limits and usage logs
   └── public_html/
       └── listing/                <- deployed from GitHub
   ```

   The app looks for `private/listing-config.php` in each folder above itself (up to 6 levels), skipping
   `public_html` and everything inside it. If hPanel gave the subdomain its own folder
   (`domains/listing.awsankhaled.com/public_html`), put the file in `domains/listing.awsankhaled.com/private/`.
   You can also point the `LISTING_CONFIG` environment variable at any path.
5. **Turn on SSL** for the subdomain in **Security → SSL** and force HTTPS.
6. **Check it.** Open [listing.awsankhaled.com](https://listing.awsankhaled.com): the dot next to the language button
   should be green ("Assistant ready"). From your computer, run:

   ```bash
   tests/check-deploy.sh https://listing.awsankhaled.com
   ```

   It checks that `.git`, the config files, `api/lib/` and `tests/` are blocked, that the health check works and that the
   security headers are set. It never sends a photo, so it costs nothing.

### Pausing the demo

Set `'enabled' => false` in `private/listing-config.php` and save. Every API call then returns 503 and the page shows
"The demo is paused" with an orange status dot. Set it back to `true` to resume. Both take effect on the next request.
For an emergency stop, you can also delete the key in Google AI Studio (or disable it in the Claude Console when the
provider is Claude).

### Usage and limits

Each request (one language of one product) adds a line to `private/listing-storage/usage-YYYY-MM.csv`:
time, model, language, input and output tokens, status and provider (`gemini` or `claude`). No photos, notes or IP
addresses are written. The provider column is the last one, so a month file that was started before it existed keeps
its old six-column header and still lines up. Status `ok_cut` means a reply hit `max_tokens` and only its finished
fields were kept; if you see it often, raise `max_tokens`. A `blocked_...` status means Gemini blocked the photo or
the reply for safety (the page says the photo couldn't be read). Lines for requests rejected before the AI was called
stop once the month's file passes 5 MB, so junk traffic can't fill the disk; AI calls are always logged.

The default limits in the config are 30 requests per hour and 60 per day for each visitor IP, and 600 per day for the
whole site (midnight UTC). A product in three languages counts as three requests. **Stop** cancels the wait in the
browser, but a request that has already reached the server still finishes, and counts toward the limits and the bill.

## Local development

You need PHP 8.1+ with the curl extension.

```bash
cp config.example.php config.local.php
```

Put your key in `config.local.php` (it is gitignored, and only PHP's built-in server reads it), then start the server
from the repository root:

```bash
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8000
```

Open http://127.0.0.1:8000. `PHP_CLI_SERVER_WORKERS` lets the built-in server handle the parallel language requests.

To work without a key or any cost, run a mock API in a second terminal. For Gemini:

```bash
php -S 127.0.0.1:8793 tests/mock-gemini.php
```

and set `'gemini_api_key' => 'test'` and `'gemini_base_url' => 'http://127.0.0.1:8793'` in `config.local.php`.
For Claude:

```bash
php -S 127.0.0.1:8792 tests/mock-anthropic.php
```

and set `'provider' => 'claude'`, `'anthropic_api_key' => 'test'` and `'anthropic_base_url' => 'http://127.0.0.1:8792'`.
The mocks return a sample listing; notes such as `mock:overloaded`, `mock:quota`, `mock:credit` or `mock:slow` trigger
error cases (see the top of [`tests/mock-gemini.php`](tests/mock-gemini.php) and
[`tests/mock-anthropic.php`](tests/mock-anthropic.php)).

### Tests

```bash
tests/smoke.sh
```

This runs the whole suite twice, once with each provider (`--provider claude` or `--provider gemini` runs one).
It starts the app and the matching mock with `php -S` and checks valid photos, rejected files (not an image, over 5 MB,
over 4000 px), unknown settings, wrong or missing Origin, retries, the provider's errors (for Gemini also quota errors
with Google's retry delay, safety blocks, the thinking setting by model name and the retry without it, and that the
key never goes in a URL), rate limits, the paused demo, the provider switch, missing config and the usage log, and
runs `php -l` on every PHP file. When Node.js with Playwright is installed it also runs
`tests/browser-test.js`, which uses the page in headless Chromium: uploads a photo, writes it in three languages,
checks the 1568 px resize, edits a field, downloads the CSV, switches the interface language, tests Stop (including
during Generate all and after a double-click), a failed language with retry and every error message, checks the
free-plan notice and its link, and checks the phone layout. Use `--no-browser` to skip it, `--shots docs/screenshots` to refresh the README screenshots, and
`KEEP_WORK=1` to keep the test config, storage and server logs.

## Changing tones, fields and languages

The server whitelists and the prompt are in [`api/lib/listing.php`](api/lib/listing.php); the interface texts are in
the `T` object in [`index.html`](index.html). Change both sides together.

- **Tones and lengths:** add an entry to `TONES` or `LENGTHS` in `listing.php` (key and the words the prompt uses),
  and the same key with its label to `tones` or `lengths` in `T.ar`, `T.en` and `T.tr`.
- **Fields:** add a rule line in `build_prompt()`, the field to `listing_fields()` and a cap to `FIELD_CAPS`.
  In `index.html`, add it to `KEYS`, give it a label in `fields` (Arabic, English and Turkish), and add it to `LIMIT` if it
  should show a character counter.
- **Listing languages:** add the language to `LANG_NAMES` in `listing.php` and, if it needs a style note, to the
  "Write each language natively" rule. In `index.html`, add its code to `LANGS` and its name to `lname`
  (in every `T` block); right-to-left languages also need the `dir` check in `fieldsHTML()`.
- **Interface languages:** add a block to `T` (with its `locale` for times), a button to the `#uiLang` switch in the
  header, and the code to `UI_LANGS` in `listing.php` (the language must also be in `LANG_NAMES`).

## Choosing the AI provider

`provider` in the private config picks the AI that writes the listings:

```php
'provider' => 'gemini',   // Google Gemini API (the default)
'provider' => 'claude',   // Claude API
```

Only the selected provider needs a key, and the change takes effect on the next request. Keep both providers'
settings in the file, so switching back is a one-word change. A config without `provider` uses Gemini, so an
older config that only has `anthropic_api_key` shows "The demo is paused" until you add `gemini_api_key` or set
`'provider' => 'claude'`. When `ip_salt` is empty, the visitor hash comes from the selected provider's key, so switching
providers starts the per-visitor rate-limit counters afresh.

### A free Gemini API key

1. Open [Google AI Studio](https://aistudio.google.com/apikey) and sign in with a Google account.
2. Click **Create API key** and pick (or create) a Google Cloud project for it.
3. Paste the key into `gemini_api_key` in `private/listing-config.php`. Never put it in the repository.

A key whose project has no billing turned on uses the free tier. AI Studio shows the project's current
free-tier limits (requests per minute and per day for each model) and its usage. When a limit is reached, Google
answers 429 and the page shows "The service is busy right now", with Google's retry time when it gives one, so the
demo never starts costing money by itself. Each product makes one request per language (up to 3 at once), so
compare the per-minute and per-day limits in AI Studio with the `limits` in the config.

### Privacy

On the free tier, Google may use what is sent to the Gemini API, photos included, to improve its products
([Google's pricing page](https://ai.google.dev/gemini-api/docs/pricing) states this for each model). Content sent on
the paid tier is not used that way. The page doesn't show a privacy note about this.

## Models and costs

The browser only says "best" or "fast"; the config maps them to each provider's models:

| Quality | Gemini (`gemini_models`, default) | Claude (`models`) |
|---|---|---|
| best | `gemini-3.8-flash` | `claude-sonnet-5-5` |
| fast | `gemini-3.1-flash-lite` | `claude-haiku-5-5` |

Both Gemini models are stable and listed as free of charge on the free tier in
[Google's models](https://ai.google.dev/gemini-api/docs/models) and [pricing](https://ai.google.dev/gemini-api/docs/pricing)
pages. `gemini-3.8-flash` is the newest free Flash model there.

Each request sends one photo (at most 1568 px on the long side) and a short prompt and allows up to `max_tokens`
output tokens (Gemini: `maxOutputTokens`). Writing one product in three languages makes three requests, and the photo
is sent with each. Gemini returns the JSON through structured output (`responseMimeType: application/json` with the
listing schema in `responseJsonSchema`); Claude through structured outputs (`output_config.format`) rather than a forced
tool call, because `claude-sonnet-5-5` rejects a forced `tool_choice`.

Thinking tokens count toward `max_tokens` with both providers, and a long Arabic listing with every section is close
to 1,500 tokens on its own, so thinking is kept as low as each model allows:

- **Gemini** ([`api/lib/gemini.php`](api/lib/gemini.php), chosen by model name): Gemini 3 and newer use `thinkingLevel`,
  `LOW` for `gemini-3.8-flash` (it doesn't accept `MINIMAL`) and `MINIMAL` for `gemini-3.1-flash-lite` and the other
  models in `GEMINI_LOWEST_LEVEL`; other Flash-Lite models get `MINIMAL` and other Gemini 3+ models `LOW`. Gemini 2.5
  uses `thinkingBudget`: `0` (off) for Flash and Flash-Lite, `128` for Pro. Other models get no thinking setting.
  If the API rejects the setting, the request is sent once more without it.
- **Claude** ([`api/lib/anthropic.php`](api/lib/anthropic.php)): the two default models run with thinking off
  (`between_tools` for `claude-sonnet-5-5`, `disabled` for `claude-haiku-5-5`, at low effort); other models keep
  adaptive thinking at low effort. The settings are in `THINKING_OFF`.

If a reply is still cut off, the fields that were finished are returned and the half-written one is dropped.

**Gemini on the free tier costs nothing.** The free tier is limited by requests per minute and per day instead (see
AI Studio), and content may be used to improve Google's products (see [Privacy](#privacy)). If you turn on billing for
the key's project, the paid tier applies: cost per request = input tokens × the model's input price + output tokens
(thinking included) × its output price, with prices on [Google's pricing page](https://ai.google.dev/gemini-api/docs/pricing).
Google can change free-tier models, limits and prices, so check that page before relying on them. On the paid tier,
set a budget alert on the Google Cloud project.

**Claude** has no free tier: cost per request = input tokens (photo and prompt) × the model's input price + output
tokens × its output price. Prices are on [Anthropic's pricing page](https://platform.claude.com/docs/en/about-claude/pricing),
and how photos are counted in tokens is in the [vision docs](https://platform.claude.com/docs/en/build-with-claude/vision).
For extra safety, create the key in its own workspace in the Claude Console and give that workspace a monthly spend
limit. If the credit runs out or a spend limit is hit, the page shows "The demo is paused" instead of an error.

With either provider, the usage log records the real token counts of every request, so you can work out what the demo
actually uses. The site-wide daily limit caps the worst case: at most `site_per_day` requests, each with at most
`max_tokens` output tokens.

## Security notes

- **The keys stay on the server.** They are only in `private/listing-config.php`, outside the web root and outside git
  (`.gitignore` covers `config.local.php`, `listing-config.php`, `private/` and `.env`). They are never sent to the
  browser or written to logs. The Gemini key goes in the `x-goog-api-key` header, never in the URL.
- **Nothing is trusted from the browser.** Every form value is whitelisted, the prompt and the model are chosen on the
  server, and notes are limited to 600 characters. Photos are checked by their content (`getimagesizefromstring`):
  JPEG, PNG or WebP, at most 5 MB and 4000 px per side.
- **Photos are not stored.** They are kept in memory for the length of the request and sent only to the selected
  provider's API (Gemini or Claude).
- **Other sites can't use the API.** POST requests need an Origin header that matches the host.
- **Rate limits** per visitor IP and for the whole site are kept in small files with `flock`. IPs are hashed with a
  secret salt (`ip_salt`, or one derived from the selected provider's key) and never stored; an IPv6 /64 counts as one
  visitor. With Claude, the same anonymous hash is sent to Anthropic as `metadata.user_id` to help detect abuse;
  nothing about the visitor is sent to Google.
- **Clean errors.** The browser gets only a short error code. Raw API errors, stack traces and file paths go to the
  PHP error log (with Anthropic's request id for Claude). Error display is switched off before any API code loads,
  and in `.htaccess` for mod_php and LiteSpeed. The AI call times out after 90 seconds and is retried
  once on overload (Claude 529, Gemini 503) or another 5xx error.
- **Web server rules.** `.htaccess` turns off folder listings and blocks dotfiles (including `.git`), `*.md`,
  `config*.php`, `api/lib/`, `tests/` and storage folders, with fallbacks for hosts without `mod_rewrite`. It also sends
  `X-Frame-Options`, `X-Content-Type-Options` and `Referrer-Policy`, and the page has a Content-Security-Policy that
  only allows its own scripts and connections plus Google Fonts.
- **Model output is data, not HTML.** Everything shown on the page is escaped, and the listing is limited to the
  schema's fields. A visitor who writes instructions into the notes can only change their own result.
- If you put a CDN or proxy in front of the site, make sure `REMOTE_ADDR` is still the visitor's IP; otherwise all
  visitors share one limit.

---

Built by Awsan Khaled.
