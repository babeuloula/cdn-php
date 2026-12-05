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

namespace BaBeuloula\CdnPhp\Security;

/**
 * Recognises the raster formats served by the CDN from their first bytes.
 *
 * ImageMagick picks its decoder from the content, not from the extension: a `.jpg` file holding SVG, MVG or PostScript
 * would be decoded as such. Checking the signature first keeps every other format away from ImageMagick.
 */
final class ImageSignature
{
    /** ISO BMFF brands of AVIF and HEIC/HEIF files */
    private const array HEIF_BRANDS = ['avif', 'avis', 'heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1', 'msf1'];

    public static function isSupported(string $content): bool
    {
        return true === str_starts_with($content, "\xFF\xD8\xFF") // JPEG
            || true === str_starts_with($content, "\x89PNG\r\n\x1A\n") // PNG
            || true === str_starts_with($content, 'GIF87a')
            || true === str_starts_with($content, 'GIF89a')
            || ('RIFF' === substr($content, 0, 4) && 'WEBP' === substr($content, 8, 4))
            || ('ftyp' === substr($content, 4, 4) && true === \in_array(substr($content, 8, 4), self::HEIF_BRANDS, true));
    }
}
