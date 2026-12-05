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

abstract class CdnException extends \RuntimeException
{
    /**
     * Message sent to the client: it never contains the request input, which is only logged (getMessage()).
     */
    public function getPublicMessage(): string
    {
        return $this->getMessage();
    }
}
