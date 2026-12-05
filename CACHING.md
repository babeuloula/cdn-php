# Adding a Caching Layer

This document explains how to add a caching layer in front of your CDN Lambda to avoid invoking it on every request. Once an image has been resized and cached, subsequent requests are served directly from the cache without triggering the Lambda.

## How it works

```
User → Cache Layer → API Gateway → Lambda (resize) → S3
              ↓
        Cache HIT → Serve directly ✅ (Lambda not invoked)
        Cache MISS → Forward to Lambda → Cache the response
```

The cache key is based on the full URL including query parameters (e.g. `?w=300&h=200`), so each unique combination of image and dimensions is cached separately.

## Prerequisites

Your Lambda **must** return a `Cache-Control` header in every response, otherwise the cache layer will not store the response:

```
Cache-Control: immutable, max-age=31536000, public
```

CDN PHP sends it with `CACHE_TTL` as `max-age` (`31536000` = 1 year by default). `immutable` tells browsers that a URL never changes (a new version gets a new `v` parameter), so they do not revalidate it on reload.

---

## Cloudflare (free)

Cloudflare is the simplest and most cost-effective solution. It acts as a reverse proxy in front of your API Gateway and caches responses at the edge.

### Requirements

- Your domain must be managed by Cloudflare (nameservers pointed to Cloudflare)
- Your DNS record for your CDN subdomain must be **Proxied** (orange cloud) in Cloudflare

### Step 1 — Add your domain to Cloudflare

1. Create a free account at [cloudflare.com](https://cloudflare.com)
2. Click **Add a site** → **Connect a domain** → enter your domain
3. Cloudflare will scan and import your existing DNS records
4. Verify all records are correctly imported
5. Update your nameservers at your registrar to the ones provided by Cloudflare
6. Wait for propagation (usually 1–2 hours)

### Step 2 — Configure your DNS record

In **Cloudflare → DNS**, make sure your CDN subdomain CNAME record is set to **Proxied** (orange cloud icon):

```
cdn.yourdomain.com  CNAME  your-api-gateway-custom-domain.execute-api.region.amazonaws.com  [Proxied 🟠]
```

> ⚠️ Do **not** configure a custom domain in API Gateway for this subdomain. Cloudflare handles the domain — API Gateway should only be reachable via its native URL.

### Step 3 — Create a Cache Rule

Go to **Cloudflare → Caching → Cache Rules → Create rule**:

| Field                        | Value                                                                |
|------------------------------|----------------------------------------------------------------------|
| Rule name                    | `Cache CDN images`                                                   |
| When incoming requests match | `URI Full` `wildcard` `https://cdn.yourdomain.com/*`                 |
| Cache eligibility            | `Eligible for cache`                                                 |
| Edge TTL                     | `Ignore cache-control header and use this TTL` → `2592000` (30 days) |

Click **Deploy**.

### Step 4 — Enable Smart Tiered Cache

**Caching** → **Tiered Cache** → enable **Tiered Cache** and pick **Smart Tiered Cache Topology** (free on every plan). Without it, every Cloudflare data center that does not have an image asks the Lambda for it; with it, they ask an upper-tier Cloudflare data center first, so far fewer requests reach the Lambda.

### Step 5 — Verify

```bash
# First request — Cache MISS (Lambda is invoked)
curl -I "https://cdn.yourdomain.com/path/to/image.jpg?w=700&h=400"
# cf-cache-status: MISS

# Second request — Cache HIT (Lambda is NOT invoked) ✅
curl -I "https://cdn.yourdomain.com/path/to/image.jpg?w=700&h=400"
# cf-cache-status: HIT
```

### Bypass cache for a specific request

To get a fresh image (e.g. the source image changed), add the `v` (version) query parameter with a new value:

```
https://cdn.yourdomain.com/path/to/image.jpg?w=700&h=400&v=abc123
```

`v` changes the Cloudflare cache key **and** the CDN storage key: the CDN downloads the source again and generates a new variant. Any other unknown parameter would only change the Cloudflare cache key and the CDN would still serve its stored copy.

### Purge the cache

To manually purge cached images, go to **Cloudflare → Caching → Cache Purge**:

- **Purge everything** — clears the entire cache
- **Custom purge** — enter specific URLs to purge (supports wildcards on paid plans)

---

## Image formats and `Vary: Accept`

By default the CDN picks the image format from the `Accept` request header (AVIF, then WebP, then the base format: PNG for PNG sources, JPEG otherwise) and answers with `Vary: Accept`.
The URL is the same for every format, so a cache in front of the CDN must keep one entry **per format**.

> ⚠️ **Cloudflare ignores `Vary: Accept`** (except with the paid "Vary for Images" feature). It caches the first format it receives and serves it to every client: a browser that supports AVIF can get a JPEG, and a client without WebP support can get a WebP.

Use one of the two options below. Both work with the free Cloudflare plan and without any other tool in front of the CDN.

### Option 1 — One URL per format (recommended)

Choose the format in the URL with the `fm` parameter (`avif`, `webp` or `jpg`) and let the browser pick with `<picture>`:

```html
<picture>
    <source type="image/avif" srcset="https://cdn.yourdomain.com/_alias_/images/hero.jpg?w=800&fm=avif">
    <source type="image/webp" srcset="https://cdn.yourdomain.com/_alias_/images/hero.jpg?w=800&fm=webp">
    <img src="https://cdn.yourdomain.com/_alias_/images/hero.jpg?w=800&fm=jpg" width="800" alt="">
</picture>
```

- `fm` overrides the `Accept` header and the response has no `Vary` header.
- `fm=jpg` (or `jpeg`, `png`) returns the base format: PNG for PNG sources, JPEG otherwise.
- `fm=avif` falls back to WebP, then to the base format, when AVIF is disabled (`AVIF_ENABLED=false`) or not possible (animated GIF). `fm=webp` falls back to the base format when WebP is disabled.
- WebP sources are always served as WebP.

### Option 2 — Keep a single URL and add the format at the edge

If you cannot change the HTML (`<img src="…?w=800">`), let Cloudflare add `fm` from the `Accept` header **before** the cache lookup. The rewritten query string is part of the cache key, so each format gets its own cache entry.

Go to **Cloudflare → Rules → Transform Rules → Rewrite URL → Create rule** and create two rules (expression editor):

| Rule          | Filter expression                                                                                                                   | Query → Rewrite to (Dynamic)               |
|---------------|-------------------------------------------------------------------------------------------------------------------------------------|--------------------------------------------|
| `Format AVIF` | `(http.host eq "cdn.yourdomain.com" and any(http.request.headers["accept"][*] contains "image/avif"))`                               | `concat(http.request.uri.query, "&fm=avif")` |
| `Format WebP` | `(http.host eq "cdn.yourdomain.com" and any(http.request.headers["accept"][*] contains "image/webp") and not any(http.request.headers["accept"][*] contains "image/avif"))` | `concat(http.request.uri.query, "&fm=webp")` |

- The second rule excludes AVIF-capable browsers: both rules read the original request, so without it the WebP rule would overwrite the AVIF one.
- When the URL has no query string, the result starts with `&` (`?&fm=avif`): the CDN accepts it.
- Requests that match neither rule keep the base format.
- Transform Rules are available on the free plan (10 active rules, no regex): see [Cloudflare Transform Rules](https://developers.cloudflare.com/rules/transform/).
- Static assets (CSS, JS, fonts…) ignore `fm`.

Verify with two different `Accept` headers:

```bash
curl -s -o /dev/null -D - -H 'Accept: image/avif,image/webp,*/*' "https://cdn.yourdomain.com/_alias_/images/hero.jpg?w=800" | grep -iE 'content-type|cf-cache-status'
curl -s -o /dev/null -D - -H 'Accept: image/jpeg,*/*' "https://cdn.yourdomain.com/_alias_/images/hero.jpg?w=800" | grep -iE 'content-type|cf-cache-status'
# content-type: image/avif, then content-type: image/jpeg, even on a cache HIT
```

### Other caches

Caches that honour `Vary` (browsers, Varnish, nginx `proxy_cache` with `Vary`) work without `fm`. For Amazon CloudFront, add the `Accept` header to the cache key of the cache policy, or use `fm` URLs.
