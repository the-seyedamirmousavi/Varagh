<?php

namespace App\Services\Identity;

use RuntimeException;

/** The provider's discovery document or keys could not be fetched. */
class OidcProviderUnavailable extends RuntimeException
{
}
