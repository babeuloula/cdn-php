# CDN PHP (a lightweight CDN)

## Overview

This project is a lightweight CDN built with PHP.
It supports fetching, optimizing, caching, and serving images and static assets dynamically while ensuring high flexibility and efficiency.

**Fast:** on AWS Lambda with Amazon S3, an image that was already processed is served in **28 ms** of Lambda time (median), and a new size or format of an image is processed in **126 to 246 ms** (JPEG, WebP or AVIF). Behind Cloudflare, cached images never reach the Lambda. See [Performance](#performance) for the method and the full figures.

| Median Lambda time | Image already processed | New variant (JPEG / WebP / AVIF, ~400–1200 px) |
|---|---|---|
| CDN PHP on Amazon S3 | **28 ms** | **126–246 ms** |

## Features

- **Domain Restriction:** Only sources listed in `SOURCES` can be fetched; aliases hide the origin domain and path (see [Sources](#sources-allowed-domains-and-aliases)).
- **On-the-Fly Image Processing:** Fetches images from a URL, compresses them, and caches them.
- **WebP & AVIF Support:** Converts images to WebP or AVIF format based on the client's `Accept` header (AVIF takes priority). Clients without WebP/AVIF get a PNG for PNG sources (transparency is kept) and a JPEG for every other format.
- **Animated GIF Support:** Preserves all frames of animated GIFs through resize operations; converts to animated WebP on demand.
- **EXIF Stripping:** Automatically removes EXIF metadata (GPS, device model…) from processed images to protect user privacy.
- **Dominant Color Header:** Returns an `X-Dominant-Color: #rrggbb` header on every raster image response (whatever the format, with or without `fm`) for use as a placeholder while the image loads. It is listed in `Access-Control-Expose-Headers`, so scripts on another origin can read it. Images cached before this header existed get their color computed on their first request.
- **Static Asset Support:** Fetches, optimizes, and serves static files with proper cache headers:
  - **CSS & JS minification:** Automatically minifies `.css` and `.js` files.
  - **JSON minification:** Minifies `.json` and `.webmanifest` files.
  - **Font passthrough:** Serves `.woff`, `.woff2`, `.ttf`, `.eot`, `.otf` with long-term caching.
  - **SVG & ICO passthrough:** Serves `.svg` and `.ico` with long-term caching. SVG responses carry a restrictive `Content-Security-Policy` so an SVG opened directly on the CDN domain cannot run scripts.
  - **Other passthroughs:** Serves `.xml`, `.txt`, `.map`, `.wasm` as-is with long-term caching. Their `Content-Type` comes from the extension, never from the content, and files that are not meant to be rendered as a page (`.xml`, `.json`, `.webmanifest`, `.txt`, `.map`, `.wasm`, `.ico`) carry `Content-Security-Policy: default-src 'none'; sandbox`.
- **Signed URLs:** Optional HMAC-SHA256 URL signing with expiration (`SIGNATURE_SECRET`). When enabled, requests must carry `?expires=<timestamp>&sig=<hmac>`, and the signature covers the source URL and every transformation parameter.
- **ImageMagick Hardening:** Only JPEG, PNG, GIF, WebP, AVIF and HEIC contents reach ImageMagick (checked on the first bytes, a disguised SVG or PostScript file gets `415 Unsupported Media Type`). `config/imagemagick/policy.xml`, loaded through `MAGICK_CONFIGURE_PATH` (set in `serverless.yml` and the Docker setup), refuses every other coder, the delegates and `@file` paths, and caps memory, dimensions (16K px), frames and processing time. Set `MAGICK_CONFIGURE_PATH` to that folder on any other hosting.
- **SSRF Protection:** On top of domain allowlisting, every source host is resolved (A and AAAA) and refused if any address is private or reserved (loopback, link-local, RFC 1918, carrier-grade NAT, documentation, multicast, IPv6 unique local / link-local, NAT64, IPv4-mapped…). The request then connects to the checked address (no second DNS lookup, so no DNS rebinding) while TLS still verifies the host name. Only HTTPS on the default port is fetched (`https://example.com:8443/…` gets `400`).
- **Fetch Hardening:** Configurable timeout, maximum file size, and redirect policy to prevent slow-loris, image-bomb, and SSRF-via-redirect attacks. With `FETCH_ALLOW_REDIRECTS=1`, redirects are followed by hand (5 at most): each target must be HTTPS, on an allowed source (`www.` ignored) and pass the same address checks.
- **Force Re-fetch Protection:** the `X-Cdn-Force-Token: <FORCE_TOKEN>` header bypasses the cache (`?force=true&token=` still works but is deprecated); disabled when `FORCE_TOKEN` is empty.
- **Configurable Storage:** Supports both local filesystem and S3-compatible storage.
- **Dynamic Image Resizing:** Resize images via query parameters:
  - `w` (width)
  - `h` (height)
  - `wu` (watermark URL)
  - `wp` (watermark position, default: center)
  - `ws` (watermark size percentage, default: 75%)
  - `wo` (watermark opacity percentage, default: 50%)
- **Explicit Output Format:** Add `?fm=avif`, `?fm=webp` or `?fm=jpg` to choose the format instead of negotiating it on the `Accept` header. `fm=jpg` (or `jpeg`, `png`) returns the base format: PNG for PNG sources, JPEG otherwise. `fm=avif` falls back to WebP, then to the base format, when AVIF is disabled or not possible (animated GIF). With `fm`, the response has no `Vary: Accept`, so every format has its own URL and its own cache entry. See [Image formats and caches](CACHING.md#image-formats-and-vary-accept).
- **Cache Versioning:** Add `?v=<value>` to any URL (image or static asset) to generate a new cache key without changing the source URL. The version is folded into the MD5 hash of both the processed file and the stored original, so a new version also downloads the source again — no extra folder is created.
- **Smart Storage Structure:** Images are stored under `{domain}/{params}/{hash}.{ext}`; static assets under `{domain}/static/{hash}.{ext}`. Resize parameters are ignored for static assets.
- **Serverless Compatible:** Optimized to run in a serverless environment.

## Serverless

### With serverless framework and bref.sh

```bash
# dev
make deploy
make remove

# prod
make deploy-prod
make remove-prod
```

### Upload your own ZIP

You can download the release ZIP file and upload it directly to your serverless function.
Or you can create your own release ZIP with:

```bash
make build
```

The build is available in: `build/latest.zip`.

## Performance

Measured on 2026-12-06 with `cdn-test.babeuloula.fr` (dev stage, HTTP API, Cloudflare in front with the same rules as production) and compared with the production as it was (0.14.0). Source image: a 2000×550 JPEG (166 KB) for the dev stage, a PNG for production. **Lambda** times come from the `REPORT` lines of CloudWatch (time spent in the function); **client** times are the time to first byte measured from France, so they include the network and API Gateway. Medians, p90 in parentheses.

**Lambda duration**

| Request | 0.14.0: PHP-FPM, Scaleway, 2048 MB | Persistent runtime, 3008 MB, Scaleway | Persistent runtime, 3008 MB, Amazon S3 (same region) |
|---|---|---|---|
| Variant already stored | 81 ms (137) | 70 ms (117) | **28 ms (32)** |
| First processing, JPEG ~400 px | | 484 ms (759) | 126 ms (131) |
| First processing, JPEG ~1200 px | | 375 ms (555) | 154 ms (164) |
| First processing, WebP ~400 px | | 155 ms (331) | 140 ms (145) |
| First processing, WebP ~1200 px | | 216 ms (346) | 210 ms (222) |
| First processing, AVIF ~400 px | | 175 ms (458) | 141 ms (143) |
| First processing, AVIF ~1200 px | | 232 ms (250) | 246 ms (253) |

"First processing" means the original is already stored and the variant is not: the image is read from storage, processed, encoded and stored. The first request of an image also downloads the original from its source.

**Seen from a browser**

| Request | 0.14.0 (REST API) | Persistent runtime, Amazon S3 (HTTP API) |
|---|---|---|
| Cloudflare cache hit | ~115 ms | ~115 ms |
| Cloudflare miss, variant already stored | 272 ms (341) | 195 ms (210) |

**What makes the difference**

- Amazon S3 in the Lambda region instead of an S3-compatible storage reached over the Internet: each storage request takes a few milliseconds instead of tens.
- One storage request per stored variant (content, size, date and dominant color together) instead of four.
- The Bref function runtime keeps the process, the S3 client and its connection between invocations (`BREF_LOOP_MAX`): one cold start (~580 ms) per 250 invocations instead of a new PHP request each time; memory stays flat (~150 MB).
- More CPU (3008 MB), a faster AVIF encoder (`AVIF_SPEED`), the dominant color computed before encoding.
- The HTTP API adds less latency than the REST API, and Cloudflare's Smart Tiered Cache sends fewer requests to the Lambda.

## Caching Layer

To avoid invoking the Lambda on every request, you can add an external caching layer (e.g. Cloudflare) in front of your CDN.

> ⚠️ Without `fm`, the image format is negotiated on the `Accept` header and the response carries `Vary: Accept`. Cloudflare (free plan) ignores `Vary` and caches a single format per URL: use `fm` or the rewrite rules described in CACHING.md.

See [CACHING.md](CACHING.md) for setup instructions.

## Installation

### 1. Clone the repository

```bash
git clone https://github.com/babeuloula/cdn-php.git
cd cdn-php
```

### 2. Install the project

```bash
composer install
```

### 3. Set up environment variables

Copy `.env` to `.env.local` and configure your settings:

```bash
cp .env .env.local
```

Edit .env.local to match your setup:

```
APP_DEBUG=0

# Allowed sources: "alias=domain[/path]" or "domain", separated by commas (see "Sources" below)
SOURCES=another=another-site.com/secret-images, mysite.com

STORAGE_DRIVER=local # "local" or "s3"

# Local storage configuration
STORAGE_PATH=/var/task/.cache/driver/local

# S3 storage configuration (if STORAGE_DRIVER=s3)
S3_BUCKET=my-bucket
S3_REGION=eu-west-3
# S3-compatible storage (Scaleway, MinIO…): endpoint and keys. On Amazon S3, leave them empty: the SDK finds the
# endpoint from the region and uses the credentials of the Lambda role (see serverless.yml, provider.iam).
S3_ENDPOINT=https://s3.fr-par.scw.cloud
S3_ACCESS_KEY=your-access-key
S3_SECRET_KEY=your-secret-key
# 1 for path-style URLs (S3-compatible storages), 0 on Amazon S3
S3_PATH_STYLE_ENDPOINT=1

# Cache (in seconds)
CACHE_TTL=31536000

# Logging
LOG_STREAM=php://stderr
LOG_LEVEL=info

# Compression (quality 1-100)
JPEG_COMPRESSION=75
# WebP is capped at 95: ImageMagick switches to lossless WebP at 100, which is several times heavier than JPEG
WEBP_COMPRESSION=75
AVIF_COMPRESSION=85
# AVIF encoder speed, 0 (slowest) to 9 (fastest); default 8
AVIF_SPEED=8
# Serve AVIF / WebP to browsers that announce them in the Accept header
AVIF_ENABLED=true
WEBP_ENABLED=true

# HTTP fetch (timeout in seconds, max size in bytes)
FETCH_TIMEOUT=10
FETCH_MAX_SIZE=52428800
# Set to 1 only if your image origins serve via redirects (SSRF risk - see security notes)
FETCH_ALLOW_REDIRECTS=0

# Force re-fetch token (empty = force disabled; send it in the X-Cdn-Force-Token header)
FORCE_TOKEN=

# URL signing secret (empty = disabled; when set, all requests must carry ?expires=<ts>&sig=<hmac>)
SIGNATURE_SECRET=
# Also accept signatures that only cover the source URL (transition only)
SIGNATURE_ACCEPT_LEGACY=0
```

## Running with Docker

Ensure you have Docker and Docker Compose installed.

```bash
make install
```

After answering the questions (with default options), the service will be available at:

```
https://cdn-php.loc
```

## Usage

### Images

You can fetch an optimized image by calling:

```
https://cdn-php.loc/https://www.mysite.com/image.png?w=200&h=200
```

Add `?v=<value>` to bust the cache without changing the source URL:

```
https://cdn-php.loc/https://www.mysite.com/image.png?w=200&h=200&v=2
```

The CDN will:
- Fetch the image from www.mysite.com
- Strip EXIF metadata
- Optimize and compress it
- Convert it to AVIF or WebP if the client supports it
- Store it based on parameters
- Serve it with proper caching headers (`Cache-Control`, `ETag`, `Vary: Accept`)
- Add `X-Dominant-Color: #rrggbb` for use as a CSS placeholder

### Sources (allowed domains and aliases)

`SOURCES` is the single list of what the CDN may fetch. Entries are separated by commas:

| Entry                    | Meaning                                                                         |
|--------------------------|---------------------------------------------------------------------------------|
| `mysite.com`             | `mysite.com` is allowed: `https://cdn-php.loc/mysite.com/image.png`             |
| `img=another-site.com/secret-images` | `/_img_/photo.jpg` fetches `https://another-site.com/secret-images/photo.jpg`; `another-site.com` is allowed automatically |

```
SOURCES=img=another-site.com/secret-images, mysite.com, assets.example.org
```

- An alias contains only letters, digits, `-` and `_`; a domain must contain a dot. `https://` and `www.` are removed from domains.
- Watermark URLs (`wu`) must also come from an allowed domain.
- **An alias path is a shortcut, not an access control.** `img=another-site.com/secret-images` allows the whole `another-site.com` domain: `https://cdn-php.loc/another-site.com/anything.png` works too. To keep files private, do not host them on an allowed domain (or enable [signed URLs](#signed-urls)). `.` and `..` path segments (even percent-encoded) are refused with `400`, so `/_img_/../` cannot climb out of the alias path.
- Check a value before deploying it: `make check-sources SOURCES='img=another-site.com/secret-images, mysite.com'`.

**Migrating from `ALLOWED_DOMAINS` / `DOMAINS_ALIASES`** (still supported, used only when `SOURCES` is empty): put every entry of both variables in `SOURCES`. The former alias order `domain/path=alias` is accepted too, so `DOMAINS_ALIASES` entries can be copied as they are; aliased domains no longer need to be repeated.

**On AWS (serverless.yml):** store the list in one SSM parameter, e.g. `/cdn-php/prod/sources`, then either:

- resolve it at deploy time (a change needs a redeploy):
  ```yaml
  SOURCES: ${ssm:/cdn-php/${sls:stage}/sources}
  ```
- or read it when the Lambda starts, so a change only needs the next cold start: `composer require bref/secrets-loader`, then
  ```yaml
  provider:
      iam:
          role:
              statements:
                  - Effect: Allow
                    Action: ssm:GetParameters
                    Resource: 'arn:aws:ssm:${aws:region}:${aws:accountId}:parameter/cdn-php/${sls:stage}/*'
  functions:
      main:
          environment:
              SOURCES: bref-ssm:/cdn-php/${sls:stage}/sources
  ```

Then remove `ALLOWED_DOMAINS` / `DOMAINS_ALIASES` from `serverless.yml` and delete their SSM parameters.

### Static Assets

You can also use the CDN to serve and optimize your static assets:

```
# CSS (automatically minified)
https://cdn-php.loc/https://www.mysite.com/style.css

# With cache versioning
https://cdn-php.loc/https://www.mysite.com/style.css?v=2

# JavaScript (automatically minified)
https://cdn-php.loc/https://www.mysite.com/app.js

# JSON / Web App Manifest (automatically minified)
https://cdn-php.loc/https://www.mysite.com/manifest.json
https://cdn-php.loc/https://www.mysite.com/app.webmanifest

# Fonts (served as-is with long-term caching)
https://cdn-php.loc/https://www.mysite.com/font.woff2

# SVG / ICO (served as-is with long-term caching)
https://cdn-php.loc/https://www.mysite.com/logo.svg

# Other passthroughs
https://cdn-php.loc/https://www.mysite.com/robots.txt
https://cdn-php.loc/https://www.mysite.com/app.js.map
https://cdn-php.loc/https://www.mysite.com/module.wasm
```

Supported extensions: `css`, `js`, `woff`, `woff2`, `ttf`, `eot`, `otf`, `svg`, `ico`, `xml`, `json`, `webmanifest`, `txt`, `map`, `wasm`

### Signed URLs

When `SIGNATURE_SECRET` is set, every CDN request must carry a valid HMAC-SHA256 signature. This prevents anyone from constructing arbitrary CDN URLs directly – only your backend can generate valid ones.

**How it works:**

1. Your backend generates a signed URL and injects it into the HTML.
2. The browser fetches the CDN URL (with the signature).
3. The CDN verifies the signature before serving the asset.

**What gets signed:**

The signature covers the **source URL** (the image/asset origin), the **query parameters** (`w`, `h`, `fm`, `v`, `wu`…) and the expiry timestamp:

```
HMAC-SHA256( "<source_url>:<expires>", SIGNATURE_SECRET )                 # without parameters
HMAC-SHA256( "<source_url>?<parameters>:<expires>", SIGNATURE_SECRET )    # with parameters
```

`<source_url>` is the URL **as the CDN resolves it** from the request path: always `https://`, without a leading `www.`, with an alias replaced by its target (`/_img_/photo.jpg` with `SOURCES=img=example.com/media` → `https://example.com/media/photo.jpg`) and with the path exactly as sent (percent-encoded).

`<parameters>` are all the query parameters except `sig`, `expires`, `force` and `token`, sorted by name and encoded as RFC 3986 (PHP: `ksort()` then `http_build_query($params, '', '&', PHP_QUERY_RFC3986)`). A signed URL therefore cannot be reused with another width, format or version: every variant has to be signed by your backend.

> **Upgrading:** signatures used to cover the source URL only. URLs without parameters keep the same signature. For URLs with parameters, set `SIGNATURE_ACCEPT_LEGACY=1` to also accept the former signature while your clients are updated, then remove it: in legacy mode a signed URL can be reused with any parameters.

Tip: round `expires` to a fixed window (e.g. the end of the next hour) instead of `time() + $ttl`, so the signed URL stays the same for a while and caches in front of the CDN can serve it. The Symfony bundle does this.

**PHP helper (in your application backend):**

```php
function cdnUrl(
    string $cdnBase,
    string $sourceUrl,
    int    $ttl = 3600,
    array  $params = [],
): string {
    // Same normalisation as the CDN: https://, no leading "www."
    $sourceUrl = 'https://' . preg_replace(['#^https?://#i', '#^www\.#i'], '', $sourceUrl);
    $expires   = (intdiv(time(), $ttl) + 2) * $ttl; // stable for a whole $ttl window, valid for at least $ttl

    ksort($params);
    $query   = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    $payload = $sourceUrl . ('' !== $query ? '?' . $query : '') . ':' . $expires;
    $sig     = hash_hmac('sha256', $payload, $_ENV['SIGNATURE_SECRET']);

    return $cdnBase . '/' . $sourceUrl . '?' . http_build_query(
        array_merge($params, ['expires' => $expires, 'sig' => $sig]),
        '', '&', PHP_QUERY_RFC3986,
    );
}
```

**Usage in a Twig template (for example):**

```php
// In your controller
$imageUrl = cdnUrl(
    cdnBase:   'https://cdn.mysite.com',
    sourceUrl: 'https://www.mysite.com/uploads/photo.jpg',
    ttl:       3600,           // link valid for 1 hour
    params:    ['w' => 800, 'h' => 600],
);
```

```html
<!-- In your template -->
<img src="{{ imageUrl }}" alt="Photo">
```

This produces a URL like:

```
https://cdn.mysite.com/https://www.mysite.com/uploads/photo.jpg
    ?w=800&h=600&expires=1714000000&sig=a3f2c1...
```

**Error responses:**

| Situation                          | HTTP status     |
|------------------------------------|-----------------|
| `sig` missing or incorrect         | `403 Forbidden` |
| `expires` timestamp is in the past | `410 Gone`      |

> **Important:** `SIGNATURE_SECRET` must be kept server-side only. Never expose it in front-end code or public repositories.

**On AWS (serverless.yml):** `SIGNATURE_SECRET` is read from the SSM parameter `/cdn-php/<stage>/signature-secret`, with an empty fallback: signing stays disabled while the parameter does not exist, and is enabled at the next deployment once it does. Create it as a SecureString:

```bash
aws ssm put-parameter --type SecureString --name /cdn-php/prod/signature-secret --value "$(openssl rand -hex 32)"
```

Before creating it, make sure every client of the CDN signs its URLs (e.g. the Symfony bundle with `cdn_secret_key` set to the same value): once signing is enabled, unsigned requests get `403 Forbidden`.

To read the secret when the Lambda starts instead of at deploy time, use `bref-ssm:/cdn-php/${sls:stage}/signature-secret` (see [Sources](#sources-allowed-domains-and-aliases) for the `bref/secrets-loader` and IAM setup); the parameter must then exist, or the cold start fails.

### Switching to the HTTP API

`serverless.yml` declares both the REST API (`http` events) and the HTTP API (`httpApi`): the HTTP API adds less latency and costs about 70% less. Both serve the same function; the custom domain decides which one receives the traffic. To switch without downtime:

1. Deploy: the HTTP API is created next to the REST API. Note its id (`aws apigatewayv2 get-apis --query "Items[?Name=='prod-cdn-php'].ApiId"`).
2. Check it directly: `curl -I "https://<api-id>.execute-api.eu-west-3.amazonaws.com/<source>/<image>?w=300"`.
3. Move the custom domain (a few seconds; a cache in front keeps serving its hits meanwhile):
   ```bash
   aws apigateway delete-base-path-mapping --domain-name cdn.example.com --base-path '(none)'
   aws apigatewayv2 create-api-mapping --domain-name cdn.example.com --api-id <api-id> --stage '$default'
   ```
4. Remove the `http` events and the `provider.apiGateway` block from `serverless.yml`, then deploy again: the REST API is deleted.

To roll back before step 4: delete the API mapping (`aws apigatewayv2 delete-api-mapping`) and create the base path mapping again (`aws apigateway create-base-path-mapping --domain-name cdn.example.com --rest-api-id <rest-api-id> --stage prod`).

### Concurrency and rate limiting

`serverless.yml` reserves `reserved_concurrency` (default 200) executions for the function: a flood of uncached variants cannot scale beyond it (requests above it get `503`/`429`), which caps the bill and leaves the rest of the account's concurrency to other functions. Raise it with the `reserved_concurrency` param if legitimate peaks get close to it (check the `ConcurrentExecutions` metric).

API Gateway (REST) has no per-client rate limit by default. To add one, put a CDN or a WAF in front (CloudFront + AWS WAF rate-based rule, or Cloudflare rate limiting): it also serves cached images without invoking the Lambda at all.

### Compression (GZIP)

CDN PHP gzips text files itself (CSS, JS, JSON, web manifests, source maps, XML, TXT and SVG larger than 1 KB) when the client sends `Accept-Encoding: gzip`, and adds `Vary: Accept-Encoding`. Images are never gzipped: AVIF, WebP, JPEG, PNG and GIF are already compressed, so gzipping them only costs time. That is why `serverless.yml` does not set API Gateway's `minimumCompressionSize`, which compresses every response type.

**Without serverless (Docker, Nginx, Apache…):** CDN PHP compresses text the same way. A web server or reverse proxy in front can still add brotli; responses that already have a `Content-Encoding` are left as they are:

- **Nginx:** `gzip on; gzip_types text/css application/javascript font/woff2 image/svg+xml;`
- **Apache:** enable `mod_deflate` with the equivalent `AddOutputFilterByType` directive
- **Caddy:** compression is enabled by default

### Force re-fetch

To bypass the cache, download the source image again and regenerate the variant, set `FORCE_TOKEN` and send it in the `X-Cdn-Force-Token` header:

```bash
curl -H "X-Cdn-Force-Token: <your-token>" "https://cdn-php.loc/https://www.mysite.com/image.png?w=300"
```

The former `?force=true&token=<your-token>` query string still works but is deprecated (a notice is logged): a token in the URL ends up in access logs, caches in front of the CDN and browser history. When the header is present, the query string is ignored.

When `FORCE_TOKEN` is empty, forcing is disabled: otherwise anyone could make the CDN download and process images on every request. To refresh an image without a token, change the `v` parameter instead.

## Running Tests

```bash
# Execute PHP-CS-Fixer
make fix-cs

# Check code style with PHP-CS-Fixer
make test-cs

# Execute PHPStan
make test-phpstan

# Execute PHP Mess Detector
make test-phpmd

# Execute PHPUnit
make test-phpunit

# Check CVE for vendor dependencies
make test-security

# Execute tests suite
make test
```

### Smoke test

`make smoke-test` sends real HTTP requests to a running CDN (local, dev or prod) and checks every feature: resize, crop, WebP/AVIF negotiation, watermark, cache headers, CORS, ETag/304, CSS/JS minification, static passthrough and error codes. Each run uses a unique `v` param, so images are really processed instead of served from the cache.

```bash
BASE_URL=https://cdn.example.com \
IMAGE_URL=example.com/image.jpg \
WATERMARK_URL=example.com/watermark.png \
CSS_URL=example.com/style.css \
JS_URL=example.com/app.js \
SVG_URL=example.com/logo.svg \
FONT_URL=example.com/font.woff2 \
make smoke-test
```

Source URLs must belong to an allowed domain (`SOURCES`). `BASE_URL` and `IMAGE_URL` are required, the other cases are skipped when their variable is empty. Set `AVIF_ENABLED=false` when AVIF is disabled on the target.

The script exits with a non-zero code on failure and writes a report to `build/smoke-<date>.txt`. Run it before and after a deployment and `diff` both reports to spot regressions.

## License

This project is open-source and available under the MIT License.
