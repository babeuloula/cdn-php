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

namespace BaBeuloula\CdnPhp\Exception;

use Symfony\Component\HttpFoundation\Response;

class UnsupportedImageException extends CdnException
{
    public function __construct(string $path)
    {
        parent::__construct(
            "The content of {$path} is not a JPEG, PNG, GIF, WebP, AVIF or HEIC image.",
            code: Response::HTTP_UNSUPPORTED_MEDIA_TYPE,
        );
    }

    public function getPublicMessage(): string
    {
        return 'Unsupported image format.';
    }
}
