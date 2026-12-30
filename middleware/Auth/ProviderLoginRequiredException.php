<?php

namespace Victual\Middleware\Auth;

/**
 * The password was right, and this account has to sign in through Keycloak (ADR-0067 decision 3).
 * Thrown only once the password has been verified: before that, it would say who is an administrator.
 */
class ProviderLoginRequiredException extends \Exception
{
}
