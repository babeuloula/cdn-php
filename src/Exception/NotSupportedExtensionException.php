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

class NotSupportedExtensionException extends CdnException
{
    public function __construct(string $extension)
    {
        parent::__construct("Extension .$extension not supported.", code: Response::HTTP_BAD_REQUEST);
    }

    public function getPublicMessage(): string
    {
        return 'Extension not supported.';
    }
}
