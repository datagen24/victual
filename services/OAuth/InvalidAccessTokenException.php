<?php

namespace Victual\Services\OAuth;

/**
 * An access token this installation does not accept. The message reaches the caller in the
 * WWW-Authenticate header, so it is plain ASCII, has no quotes and repeats nothing from the token.
 */
class InvalidAccessTokenException extends \Exception
{
}
