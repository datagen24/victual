<?php

namespace Victual\Services\OAuth;

/**
 * No key set has ever been read from the issuer, so no token can be judged. It is a fault of the
 * installation or the issuer and not of the token, which is why it is not an
 * InvalidAccessTokenException.
 */
class SigningKeysUnavailableException extends \Exception
{
}
