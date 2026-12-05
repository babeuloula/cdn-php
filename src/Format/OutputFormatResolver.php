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

namespace BaBeuloula\CdnPhp\Format;

use BaBeuloula\CdnPhp\Dto\QueryParams;
use Symfony\Component\HttpFoundation\Request;

/**
 * Chooses the output format of an image from the `fm` parameter, or from the Accept header when `fm` is absent.
 */
final class OutputFormatResolver
{
    public function __construct(
        private readonly bool $avifEnabled = true,
        private readonly bool $webpEnabled = true,
    ) {
    }

    /**
     * @return array{bool, bool} [output AVIF, output WebP]
     */
    public function resolve(Request $request, string $extension, bool $isImage, ?string $format): array
    {
        // WebP sources are always served as WebP: the stored variant keeps its own extension
        if (false === $isImage || 'webp' === $extension) {
            return [false, false];
        }

        // An explicit `fm` wins over the Accept header; `fm=avif` falls back to WebP when AVIF is not possible
        $wantsAvif = null !== $format ? QueryParams::FORMAT_AVIF === $format : $this->accepts($request, 'image/avif');
        $wantsWebp = null !== $format
            ? \in_array($format, [QueryParams::FORMAT_AVIF, QueryParams::FORMAT_WEBP], true)
            : $this->accepts($request, 'image/webp');

        // Animated GIFs can only be served as GIF or animated WebP, never AVIF
        $outputAvif = 'gif' !== $extension && true === $this->avifEnabled && $wantsAvif;
        $outputWebp = true === $this->webpEnabled && $wantsWebp;

        return match (true) {
            $outputAvif => [true, false],
            $outputWebp => [false, true],
            default => [false, false],
        };
    }

    /**
     * Whether the response depends on the Accept header, i.e. needs `Vary: Accept`.
     */
    public function variesOnAccept(string $extension, bool $isImage, ?string $format): bool
    {
        if (null !== $format || false === $isImage || 'webp' === $extension) {
            return false;
        }

        if ('gif' === $extension) {
            return $this->webpEnabled;
        }

        return $this->avifEnabled || $this->webpEnabled;
    }

    private function accepts(Request $request, string $mimeType): bool
    {
        return true === str_contains((string) $request->headers->get('Accept'), $mimeType);
    }
}
