# Product listing writer

**Live demo: [listing.awsankhaled.com](https://listing.awsankhaled.com)**

Upload up to 10 product photos and get ready-to-paste store listings in Arabic, English and Turkish: title,
descriptions, feature points, SEO keywords, meta description, Instagram caption and hashtags. Pick tone, length and
sections, edit in place, copy with one click or export to CSV. The interface works in all three languages (Arabic is
right to left), on desktop and phones.

![Desktop: upload area and settings](docs/screenshots/desktop.png)

<p>
  <img src="docs/screenshots/listing.png" alt="A finished listing with language tabs and copy buttons" width="64%">
  <img src="docs/screenshots/phone.png" alt="The same listing on a phone" width="31%">
</p>

<sub>Screenshots are taken by <code>tests/browser-test.js</code> against the mock API (sample text). Product photo: House of Morais "Blue Spirit" Eau de Parfum.</sub>

## How it works

1. The browser resizes each photo (max 1568 px) to JPEG and sends one request per language to `api/generate.php`
   (up to 3 at a time). Each language tab fills in as it arrives, with its own retry on failure.
2. The server checks Origin, rate limits, form values and the photo, then builds the prompt itself. The browser never
   sends prompt text or a model name.
3. It calls the configured provider (**Google Gemini** by default, or **Claude**) with a JSON schema, so the reply is
   always valid JSON. The result is cleaned and returned as `{seen, listing}` or `{error: code}`.

`api/health.php` reports whether the demo is ready (the status dot in the header) without calling the AI.

Plain PHP 8.1+ with cURL: no SDK, Composer or build step. The front end is a single `index.html`; server code is in
`api/lib/` (config, limits, prompt/schema, provider clients). Tests and mocks are in `tests/`.

## Deploying (Hostinger)

1. Create the `listing` subdomain (empty folder) and select PHP 8.1+.
2. In **Advanced → Git**, connect this repository, branch `main`, directory `listing`. Optionally enable auto
   deployment with a GitHub webhook.
3. Create `private/listing-config.php` **one level above `public_html`** from
   [`config.example.php`](config.example.php), add your key, and set permissions to `700` (folder) / `600` (file):

   ```
   domains/awsankhaled.com/
   ├── private/
   │   ├── listing-config.php      <- your key
   │   └── listing-storage/        <- created by the app
   └── public_html/listing/        <- deployed from GitHub
   ```

   The app searches parent folders (up to 6 levels, skipping `public_html`) or uses the `LISTING_CONFIG` env variable.
4. Enable SSL, then check the site:

   ```bash
   tests/check-deploy.sh https://listing.awsankhaled.com
   ```

**Pause the demo** with `'enabled' => false` in the config (all API calls return 503).

**Usage and limits:** each request is logged to `private/listing-storage/usage-YYYY-MM.csv` (time, model, language,
tokens, status, provider; no photos or IPs). Default limits: 30/hour and 60/day per visitor, 600/day site-wide. One
product in three languages counts as three requests.

## Choosing the AI provider

```php
'provider' => 'gemini',   // default; free key at https://aistudio.google.com/apikey
'provider' => 'claude',   // key at https://platform.claude.com/settings/keys
```

Only the selected provider needs a key. The browser picks "best" or "fast"; the config maps them to models:

| Quality | Gemini | Claude |
|---|---|---|
| best | `gemini-3.8-flash` | `claude-sonnet-5-5` |
| fast | `gemini-3.1-flash-lite` | `claude-haiku-5-5` |

Thinking is kept as low as each model allows so it doesn't eat into `max_tokens`. If a reply is cut off, finished
fields are kept.

**Costs:** Gemini's free tier costs nothing (limited per minute/day; Google may use free-tier content to improve its
products). Claude is billed per token, so use a dedicated workspace with a spend limit. The site-wide daily limit caps
the worst case.

## Local development

```bash
cp config.example.php config.local.php
```

```bash
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8000
```

To work without a key, run a mock and point the config at it (`*_api_key => 'test'`, `*_base_url` to the mock):

```bash
php -S 127.0.0.1:8793 tests/mock-gemini.php
```

```bash
php -S 127.0.0.1:8792 tests/mock-anthropic.php
```

Notes like `mock:overloaded`, `mock:quota` or `mock:slow` trigger error cases.

### Tests

```bash
tests/smoke.sh
```

Runs API checks against both providers' mocks and, if Playwright is installed, a headless browser test. Options:
`--provider gemini|claude`, `--no-browser`, `--shots docs/screenshots` (refresh screenshots).

## Customizing

Tones, lengths, fields and languages are defined in [`api/lib/listing.php`](api/lib/listing.php) (whitelists, prompt,
schema) and the `T` object in [`index.html`](index.html) (labels in each interface language). Change both together.

## Security

- API keys live only in the private config, outside the web root and git; never sent to the browser or logs.
- Every form value is whitelisted; the prompt and model are chosen server-side. Photos are verified by content
  (JPEG/PNG/WebP, ≤ 5 MB, ≤ 4000 px) and never stored.
- POST requires a matching Origin. Rate limits use salted IP hashes (never stored raw).
- The browser only gets short error codes; details go to the PHP error log.
- `.htaccess` blocks dotfiles, config, `api/lib/`, `tests/` and storage, and sets security headers plus a CSP.
- Model output is escaped and limited to the schema's fields.
- Behind a CDN or proxy, make sure `REMOTE_ADDR` is the real visitor IP.

---

Built by Awsan Khaled.
