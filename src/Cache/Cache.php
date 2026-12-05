<?php

/**
 * @author      BaBeuloula <info@babeuloula.fr>
 * @copyright   Copyright (c) BaBeuloula
 * @license     MIT
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace BaBeuloula\CdnPhp\Cache;

use BaBeuloula\CdnPhp\Processor\ImageProcessor;
use BaBeuloula\CdnPhp\Storage\Storage;
use BaBeuloula\CdnPhp\Storage\StoredFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class Cache
{
    public const string DOMINANT_COLOR_HEADER = 'X-Dominant-Color';
    /** Types for which a dominant color is computed (not SVG nor ICO) */
    private const array RASTER_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];
    private const string SVG_CONTENT_SECURITY_POLICY = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:";
    /** Files that are never meant to be rendered as a document: no script, no resource, unique origin */
    private const string SANDBOX_CONTENT_SECURITY_POLICY = "default-src 'none'; sandbox";

    /**
     * The type comes from the extension of the stored file, never from its content: a `.txt` or `.json` holding HTML
     * must not be served as `text/html` on the CDN domain.
     *
     * @var array<string, string>
     */
    private const array CONTENT_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'css' => 'text/css',
        'js' => 'text/javascript',
        'json' => 'application/json',
        'webmanifest' => 'application/manifest+json',
        'map' => 'application/json',
        'xml' => 'application/xml',
        'txt' => 'text/plain; charset=UTF-8',
        'wasm' => 'application/wasm',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'eot' => 'application/vnd.ms-fontobject',
    ];

    /** Files worth compressing (text); smaller ones are sent as they are */
    private const array COMPRESSIBLE_EXTENSIONS = ['css', 'js', 'json', 'webmanifest', 'map', 'xml', 'txt', 'svg'];
    private const int MIN_COMPRESSED_SIZE = 1024;

    /** @var string[] */
    private const array SANDBOXED_EXTENSIONS = ['ico', 'json', 'webmanifest', 'map', 'xml', 'txt', 'wasm'];

    public function __construct(
        private readonly Storage $storage,
        private readonly int $ttl,
        private readonly ?string $corsAllowOrigin = '*',
        private readonly ?ImageProcessor $imageProcessor = null,
    ) {
    }

    public function createResponse(
        string $path,
        StoredFile $file,
        bool $supportAvif,
        bool $supportWebp,
        Request $request,
        bool $varyAccept = true,
    ): Response {
        $lastModified = new \DateTimeImmutable()->setTimestamp($file->lastModified);

        $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));
        $contentType = $this->resolveContentType($extension, $supportAvif, $supportWebp);

        // The content is already in memory (read in the same storage request as its size and date)
        $response = new Response($file->content);
        $response->headers->set('Content-Type', $contentType);
        $response->headers->set('Content-Length', (string) $file->size);
        $this->setSecurityHeaders($response, $extension);
        $response->setPublic();

        if (true === \is_string($this->corsAllowOrigin)) {
            $response->headers->set('Access-Control-Allow-Origin', $this->corsAllowOrigin);
            // Without it, scripts on another origin cannot read the dominant color
            $response->headers->set('Access-Control-Expose-Headers', self::DOMINANT_COLOR_HEADER);
        }

        if (true === $varyAccept) {
            $response->headers->set('Vary', 'Accept');
        }

        // Every image has its color, whatever the format was chosen with (`fm` or Accept)
        if (true === \in_array($contentType, self::RASTER_IMAGE_TYPES, true)) {
            $this->setDominantColor($response, $path, $file);
        }
        $response->setMaxAge($this->ttl);
        // A URL always serves the same bytes (a new version gets a new `v`): browsers can skip revalidation on reload
        $response->headers->addCacheControlDirective('immutable');
        $response->setExpires(new \DateTimeImmutable()->modify("+$this->ttl seconds"));
        $response->setLastModified($lastModified);
        $etag = md5($path . ':' . $file->size . ':' . $lastModified->getTimestamp());
        $response->setEtag($etag);
        $this->compress($response, $extension, $request, $etag);
        $response->isNotModified($request);

        return $response;
    }

    /**
     * Text files are gzipped here, images never: they are already compressed, and gzipping them (as API Gateway does
     * for every response above minimumCompressionSize) only costs time.
     */
    private function compress(Response $response, string $extension, Request $request, string $etag): void
    {
        if (false === \in_array($extension, self::COMPRESSIBLE_EXTENSIONS, true)) {
            return;
        }

        // The answer depends on Accept-Encoding even when it is not compressed
        $response->setVary('Accept-Encoding', false);
        $content = (string) $response->getContent();

        if (\strlen($content) < self::MIN_COMPRESSED_SIZE
            || false === str_contains((string) $request->headers->get('Accept-Encoding'), 'gzip')
        ) {
            return;
        }

        $compressed = (string) gzencode($content, 6);
        $response->setContent($compressed);
        $response->headers->set('Content-Encoding', 'gzip');
        $response->headers->set('Content-Length', (string) \strlen($compressed));
        // Another representation of the same file: its own validator
        $response->setEtag($etag . '-gzip');
    }

    private function resolveContentType(string $extension, bool $supportAvif, bool $supportWebp): string
    {
        return match (true) {
            $supportAvif => 'image/avif',
            $supportWebp => 'image/webp',
            default => self::CONTENT_TYPES[$extension] ?? 'application/octet-stream',
        };
    }

    private function setSecurityHeaders(Response $response, string $extension): void
    {
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        if ('svg' === $extension) {
            // An SVG opened directly on the CDN domain must not run scripts or load external resources
            $response->headers->set('Content-Security-Policy', self::SVG_CONTENT_SECURITY_POLICY);
        } elseif (true === \in_array($extension, self::SANDBOXED_EXTENSIONS, true)) {
            $response->headers->set('Content-Security-Policy', self::SANDBOX_CONTENT_SECURITY_POLICY);
        }
    }

    private function setDominantColor(Response $response, string $path, StoredFile $file): void
    {
        $color = $file->dominantColor ?? $this->computeDominantColor($path, $file);
        if (null !== $color) {
            $response->headers->set(self::DOMINANT_COLOR_HEADER, $color);
        }
    }

    /**
     * Images cached before colors were stored: computed once from the cached image, then stored with it.
     */
    private function computeDominantColor(string $path, StoredFile $file): ?string
    {
        $color = $this->imageProcessor?->extractDominantColor($file->content);
        if (null === $color) {
            return null;
        }

        try {
            $this->storage->saveDominantColor($path, $color);
        } catch (\Throwable) {
            // Not stored: it will be computed again next time
        }

        return $color;
    }
}
