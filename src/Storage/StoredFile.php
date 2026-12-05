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

namespace BaBeuloula\CdnPhp\Storage;

/**
 * A stored file and what is needed to answer with it, read in a single storage request.
 */
final class StoredFile
{
    public readonly int $size;

    public function __construct(
        public readonly string $content,
        public readonly int $lastModified,
        public readonly ?string $dominantColor = null,
    ) {
        $this->size = \strlen($content);
    }
}
