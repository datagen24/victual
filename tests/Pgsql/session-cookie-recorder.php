<?php

// Records the cookies SessionCookie sets, for the request helpers that print a response.
//
// The CLI SAPI keeps no response headers, so setcookie() there succeeds and leaves nothing
// behind: headers_list() is empty and a test cannot learn the session key a login issued.
// Tests used to read it out of the sessions table instead. That only works while the table
// holds the key itself, which issue #1209 ends: the table now holds a SHA-256 of it.
//
// SessionCookie calls setcookie() unqualified from namespace Victual\Middleware\Auth, and
// PHP resolves an unqualified function call in the caller's namespace before the global
// one. Defining the function here, before the application runs, therefore intercepts those
// calls and nothing else. password-rotation-subprocess-helper.php already shadows setcookie()
// the same way. This one still calls the real setcookie(), so production behaviour in
// the helper process is unchanged. This file is never loaded outside tests/.

namespace Victual\Middleware\Auth;

/**
 * Stands in for \setcookie() inside Victual\Middleware\Auth: records the name, value and
 * options in $GLOBALS['victualRecordedCookies'], then calls the real function.
 */
function setcookie(string $name, string $value = '', array|int $expiresOrOptions = 0, ...$rest): bool
{
	$GLOBALS['victualRecordedCookies'][] = [
		'name' => $name,
		'value' => $value,
		'options' => is_array($expiresOrOptions) ? $expiresOrOptions : ['expires' => $expiresOrOptions]
	];

	return \setcookie($name, $value, $expiresOrOptions, ...$rest);
}
