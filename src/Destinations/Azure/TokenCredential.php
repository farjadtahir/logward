<?php

declare(strict_types=1);

namespace Logward\Destinations\Azure;

use Logward\Exceptions\DestinationException;

/**
 * Something that can get a new access token from Microsoft Entra ID.
 */
interface TokenCredential
{
    /**
     * @throws DestinationException
     */
    public function fetch(): AccessToken;
}
