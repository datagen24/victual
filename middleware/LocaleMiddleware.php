<?php

namespace Victual\Middleware;

use Victual\Services\UsersService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

/**
 * Determines the locale for the current request and defines it as the
 * VICTUAL_LOCALE constant before the request is handled further.
 */
class LocaleMiddleware extends BaseMiddleware
{
	public function __invoke(Request $request, RequestHandler $handler): Response
	{
		define('VICTUAL_LOCALE', $this->GetLocale($request));

		return $handler->handle($request);
	}

	/**
	 * Resolves the locale to use, in order of precedence: fixed default locale
	 * (demo/prerelease mode), the authenticated user's "locale" setting, the
	 * browser's Accept-Language header (best q-weighted match against the
	 * available locales, also trying 5 and 2 character prefixes), otherwise
	 * VICTUAL_DEFAULT_LOCALE.
	 *
	 * @return string A locale folder name existing in /localization
	 */
	private function GetLocale(Request $request)
	{
		// Demo and Prerelease modes are fixed to the default locale
		if (VICTUAL_MODE === 'demo' || VICTUAL_MODE === 'prerelease')
		{
			return VICTUAL_DEFAULT_LOCALE;
		}

		// Prefer user setting
		if (defined('VICTUAL_AUTHENTICATED') && VICTUAL_AUTHENTICATED && defined('VICTUAL_USER_ID'))
		{
			$locale = UsersService::GetInstance()->GetUserSetting(VICTUAL_USER_ID, 'locale');
			if (isset($locale) && !empty($locale))
			{
				if (in_array($locale, scandir(__DIR__ . '/../localization')))
				{
					return $locale;
				}
			}
		}

		// Otherwise use Browser prefered locale
		$browserPreferedLocales = array_reduce(
			explode(',', implode(',', $request->getHeader('Accept-Language'))),
			function ($res, $el)
			{
				list($l, $q) = array_merge(explode(';q=', $el), [1]);
				$res[$l] = (float)$q;
				return $res;
			},
			[]
		);
		arsort($browserPreferedLocales);

		$availableLocales = scandir(__DIR__ . '/../localization');
		foreach ($browserPreferedLocales as $locale => $q)
		{
			if (in_array($locale, $availableLocales))
			{
				return $locale;
			}

			// e.g. en_GB
			if (in_array(substr($locale, 0, 5), $availableLocales))
			{
				return substr($locale, 0, 5);
			}

			// e.g. cs
			if (in_array(substr($locale, 0, 2), $availableLocales))
			{
				return substr($locale, 0, 2);
			}
		}

		// Falback to default locale
		return VICTUAL_DEFAULT_LOCALE;
	}
}
