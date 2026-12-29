<?php

namespace Victual\Services\OAuth;

/**
 * An access token, or an ID token, this installation does not accept. An access token's message
 * reaches the caller in the WWW-Authenticate header, so it is plain ASCII, has no quotes and
 * repeats nothing from the token.
 */
class InvalidAccessTokenException extends \Exception
{
}
