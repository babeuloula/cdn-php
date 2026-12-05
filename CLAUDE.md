# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

A lightweight PHP CDN for dynamic image processing and serving, deployed as AWS Lambda via the Bref framework. It fetches source images from remote URLs, applies transformations (resize, compress, WebP conversion, watermarking) using ImageMagick, caches results in local or S3 storage, and returns them with proper HTTP cache headers.

## Commands

All commands run inside Docker via `docker/exec`:

```bash
make install          # First-time setup
make start            # Start Docker containers
make stop             # Stop containers

make test             # Run all checks (php-cs-fixer, phpstan, phpmd, phpunit, security audit)
make test-cs          # Code style (PHP-CS-Fixer, @Symfony rules)
make fix-cs           # Auto-fix style violations
make test-phpstan     # Static analysis
make test-phpunit     # PHPUnit with coverage (95% threshold enforced)

# Run a single test file or method
docker/exec vendor/bin/phpunit tests/Cdn/CdnTest.php
docker/exec vendor/bin/phpunit --filter methodName tests/Cdn/CdnTest.php

make build            # Build production ZIP → build/latest.zip
make deploy           # Deploy to dev on AWS
make deploy-prod      # Deploy to production on AWS
```

## Architecture

**Entry points:** on Lambda, `lambda.php` (Bref function runtime) boots `Container` once per process and returns `Http\LambdaHandler`, reused for every invocation (`BREF_LOOP_MAX`); `public/index.php` (PHP-FPM, local Docker) boots it per request. Both call `Cdn::handleRequest()`

**Request flow:**
1. `Cdn` validates the request (GET only, domain allowed by `SOURCES`)
2. `UriDecoder` parses the source URL and query parameters into a `QueryParams` DTO
3. `PathProcessor` generates a deterministic cache path: images → `{domain}/{params}/{hash}.{ext}`, static assets → `{domain}/static/{hash}.{ext}` (resize params ignored). The `v` param is folded into the MD5 hash for both types
4. If the cached file doesn't exist, `Storage` fetches the original via `UrlFilesystemAdapter` (Flysystem adapter wrapping Symfony's HTTP client)
5. For **images**: `ImageProcessor` applies transformations (Imagick): resize, compression, WebP conversion, watermark
6. For **static assets** (CSS/JS/fonts/SVG/ICO): `StaticAssetProcessor` minifies CSS and JS; other types are served as-is
7. Result is saved to storage (local filesystem or S3 via Flysystem)
8. `Cache` returns a Symfony `Response` with `Cache-Control`, `ETag`, and `Last-Modified` headers

**Key classes:**
- `src/Cdn.php` - orchestrates the full request lifecycle; routes to image or static asset processing
- `src/Container.php` - custom DI container; wires all services from env vars
- `src/Storage/Storage.php` - Flysystem abstraction (local or S3)
- `src/Processor/ImageProcessor.php` - ImageMagick transformations
- `src/Processor/StaticAssetProcessor.php` - CSS/JS minification (matthiasmullie/minify); font/SVG/ICO passthrough
- `src/Processor/PathProcessor.php` - cache key generation
- `src/Source/SourceRegistry.php` - parses `SOURCES` (or the legacy `ALLOWED_DOMAINS`/`DOMAINS_ALIASES`) into allowed domains and aliases
- `src/Format/OutputFormatResolver.php` - picks AVIF/WebP/base output from `fm` or the `Accept` header, and whether `Vary: Accept` is needed
- `src/Decoder/UriDecoder.php` - URL and query param parsing
- `src/Cache/Cache.php` - HTTP response and cache headers
- `src/Dto/QueryParams.php` - immutable DTO for request parameters: image transformations (`w`, `h`, watermark) and cache versioning (`v`)

**Exception-driven validation:** Domain/URI/extension/file errors are thrown as typed exceptions (`NotAllowedDomain`, `InvalidUri`, `FileNotFound`, etc.) and caught in `Cdn` to return appropriate HTTP responses.

## Testing

Tests mirror `src/` structure under `tests/`. The base `TestCase` class provides:
- In-memory Flysystem filesystem (no disk I/O)
- Mocked `UrlFilesystemAdapter` for remote image fetching
- `getContainer()` / `getQueryParameters()` / `getTestImageContent()` helpers

`ContainerConfig.php` and `UrlFilesystemAdapter.php` are excluded from coverage requirements.

## Configuration

The app is configured entirely via environment variables (see `.env`):

| Variable                                                                  | Purpose                                                                        |
|---------------------------------------------------------------------------|--------------------------------------------------------------------------------|
| `SOURCES`                                                                 | Sources: `alias=domain[/path]` or `domain`, comma-separated; aliased domains are allowed (see `SourceRegistry`) |
| `ALLOWED_DOMAINS`, `DOMAINS_ALIASES`                                      | Deprecated, used only when `SOURCES` is empty                                  |
| `STORAGE_DRIVER`                                                          | `local` or `s3`                                                                |
| `S3_BUCKET`, `S3_ENDPOINT`, `S3_REGION`, `S3_ACCESS_KEY`, `S3_SECRET_KEY` | S3 config                                                                      |
| `AVIF_COMPRESSION`                                                        | AVIF quality (1–100), default 85                                               |
| `AVIF_SPEED`                                                              | AVIF encoder speed (0–9), default 8 (~3× faster than libheif's default)         |
| `JPEG_COMPRESSION`                                                        | JPEG quality (1–100), default 75                                               |
| `WEBP_COMPRESSION`                                                        | WebP quality (1–95), default 75; capped at 95 because 100 means lossless WebP  |
| `AVIF_ENABLED`                                                            | `true`/`false` — enable AVIF output when browser supports it (default: `true`) |
| `WEBP_ENABLED`                                                            | `true`/`false` — enable WebP output when browser supports it (default: `true`) |
| `CACHE_TTL`                                                               | HTTP cache TTL in seconds (default: 1 year)                                    |
| `LOG_LEVEL`                                                               | PSR-3 log level                                                                |

**Query parameters (per request):**

| Parameter | Purpose                                                                 |
|-----------|-------------------------------------------------------------------------|
| `w`       | Target width (images only, max 5000)                                    |
| `h`       | Target height (images only, max 5000)                                   |
| `wu`      | Watermark URL (images only, must be an allowed domain)                  |
| `wp`      | Watermark position (default: `center`)                                  |
| `ws`      | Watermark size % (default: 75)                                          |
| `wo`      | Watermark opacity % (default: 50)                                       |
| `v`       | Cache version — changes the MD5 hash without altering the source URL   |
| `fm`      | Output format `avif`/`webp`/`jpg` (images only); overrides `Accept`, no `Vary` |

In production, secrets are pulled from AWS SSM Parameter Store (see `serverless.yml`). Local dev uses MinIO (S3-compatible) on port 9001.

## Deployment

Deployed to AWS Lambda (PHP 8.5, Bref function runtime with `BREF_LOOP_MAX`) with:
- 3008 MB memory (more CPU for ImageMagick), 28-second timeout
- Imagick Lambda layer
- Warm-up ping every 5 minutes via EventBridge
- Text files (CSS, JS, JSON, XML, SVG… > 1 KB) gzipped by `Cache`; no API Gateway `minimumCompressionSize` (it would gzip images too)
- CI/CD via GitHub Actions (`.github/workflows/`)
