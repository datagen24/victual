<?php

namespace Victual\Services\OAuth;

/**
 * The key a token names is not cached and the issuer could not be asked for it, so the token
 * cannot be judged. It is a fault of the installation or the issuer and not of the token, which is
 * why it is not an InvalidAccessTokenException.
 */
class SigningKeysUnavailableException extends \Exception
{
}
