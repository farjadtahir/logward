<?php

declare(strict_types=1);

namespace Logward\Destinations\Aws;

use Logward\Exceptions\DestinationException;

/**
 * Where a destination gets its AWS credentials from.
 */
interface CredentialSource
{
    /**
     * @param  bool  $refresh  Fetch new credentials even if the current ones look valid,
     *                         after AWS reported them expired.
     *
     * @throws DestinationException When no credentials can be obtained right now.
     */
    public function credentials(bool $refresh = false): AwsCredentials;
}
