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

namespace BaBeuloula\CdnPhp\Processor;

use Intervention\Image\Interfaces\EncodedImageInterface;
use Intervention\Image\Interfaces\ImageInterface;
use League\Glide\Api\Encoder;

/**
 * Glide encoder that works on the processed image while it is still decoded:
 * - its dominant color is computed there (decoding the encoded AVIF/WebP again costs much more);
 * - the AVIF encoder speed is set (libheif's default is several times slower for a similar file).
 */
final class GlideEncoder extends Encoder
{
    private ?string $dominantColor = null;

    /**
     * @param int $avifSpeed libheif encoder speed, 0 (slowest, smallest) to 9 (fastest)
     */
    public function __construct(private readonly int $avifSpeed = 8)
    {
        parent::__construct();
    }

    public function run(ImageInterface $image): EncodedImageInterface
    {
        $this->dominantColor = null;
        $native = $image->core()->native();

        if ($native instanceof \Imagick) {
            $this->dominantColor = ImageProcessor::dominantColorOf($native);

            if ('avif' === $this->getFormat($image)) {
                // Kept by the clone the AVIF encoder makes
                $native->setOption('heic:speed', (string) max(0, min(9, $this->avifSpeed)));
            }
        }

        return parent::run($image);
    }

    public function dominantColor(): ?string
    {
        return $this->dominantColor;
    }
}
