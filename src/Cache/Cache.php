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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class Cache
{
    public const string DOMINANT_COLOR_HEADER = 'X-Dominant-Color';
    /** Types for which a dominant color is computed (not SVG nor ICO) */
    private const array RASTER_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];
    private const string SVG_CONTENT_SECURITY_POLICY = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:";

    public function __construct(
        private readonly Storage $storage,
        private readonly int $ttl,
        private readonly ?string $corsAllowOrigin = '*',
        private readonly ?ImageProcessor $imageProcessor = null,
    ) {
    }

    public function createResponse(
        string $path,
        bool $supportAvif,
        bool $supportWebp,
        Request $request,
        bool $varyAccept = true,
    ): Response {
        $metadata = $this->storage->metadata($path);
        $lastModified = new \DateTimeImmutable()->setTimestamp($metadata['lastModified']);

        $contentType = $metadata['mimeType'];
        if (true === $supportAvif) {
            $contentType = 'image/avif';
        } elseif (true === $supportWebp) {
            $contentType = 'image/webp';
        }

        $response = new StreamedResponse();
        $response->headers->set('Content-Type', $contentType);
        $response->headers->set('Content-Length', (string) $metadata['fileSize']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        if ('image/svg+xml' === $contentType) {
            // An SVG opened directly on the CDN domain must not run scripts or load external resources
            $response->headers->set('Content-Security-Policy', self::SVG_CONTENT_SECURITY_POLICY);
        }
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
            $this->setDominantColor($response, $path);
        }
        $response->setMaxAge($this->ttl);
        $response->setExpires(new \DateTimeImmutable()->modify("+$this->ttl seconds"));
        $response->setLastModified($lastModified);
        $response->setEtag(
            md5($path . ':' . $metadata['fileSize'] . ':' . $lastModified->getTimestamp()),
        );
        $response->isNotModified($request);

        $response->setCallback(
            function () use ($path): void {
                // @codeCoverageIgnoreStart
                $stream = $this->storage->readStream($path);
                try {
                    if (0 !== ftell($stream)) {
                        rewind($stream);
                    }
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
                // @codeCoverageIgnoreEnd
            },
        );

        return $response;
    }

    private function setDominantColor(Response $response, string $path): void
    {
        $color = $this->readDominantColor($path);
        if (null !== $color) {
            $response->headers->set(self::DOMINANT_COLOR_HEADER, $color);
        }
    }

    private function readDominantColor(string $path): ?string
    {
        $colorPath = $path . '.color';

        try {
            return trim($this->storage->read($colorPath));
        } catch (\Throwable) {
            // Image cached before colors were stored: compute the color once from the cached image
        }

        if (null === $this->imageProcessor) {
            return null;
        }

        try {
            $color = $this->imageProcessor->extractDominantColor($this->storage->read($path));
            if (null !== $color) {
                $this->storage->save($colorPath, $color);
            }

            return $color;
        } catch (\Throwable) {
            return null;
        }
    }
}
