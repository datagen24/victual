<?php

use Victual\Controllers\ExceptionController;
use Victual\Helpers\CachePaths;
use Victual\Helpers\SlimBladeView;
use Victual\Helpers\UrlManager;
use Victual\Helpers\StderrLogger;
use Victual\Middleware\CorsMiddleware;
use Victual\Middleware\JsonMiddleware;
use Victual\Middleware\LocaleMiddleware;
use Victual\Middleware\RequestIdMiddleware;
use Victual\Middleware\ResourceMetadataMiddleware;
use Victual\Middleware\SchemaVersionMiddleware;
use Victual\Middleware\TraceMiddleware;
use Psr\Container\ContainerInterface as Container;
use Slim\Factory\AppFactory;

// Load composer dependencies
require_once __DIR__ . '/packages/autoload.php';

// Load config files
//
// config.php is optional. Every setting it can carry is also reachable as a VICTUAL_*
// environment variable or a settingoverrides file, both of which Setting() prefers over
// the defaults anyway (helpers/extensions.php), so an installation configured entirely
// from the environment has nothing to put in the file. Requiring it unconditionally is
// what made a container need a writable data directory for a file with no content in it
// — see docs/adr/0013-nix-built-container-images.md and issue #49. The CLI tools under
// bin/ have always read it this way; this is the web application catching up.
if (file_exists(VICTUAL_DATAPATH . '/config.php'))
{
	require_once VICTUAL_DATAPATH . '/config.php';
}

require_once __DIR__ . '/config-dist.php'; // For not in own config defined values we use the default ones

// Error reporting definitions
if (VICTUAL_MODE === 'dev')
{
	error_reporting(E_ALL);
}
else
{
	error_reporting(E_ALL ^ (E_NOTICE | E_WARNING | E_DEPRECATED));
}

// Definitions for dev/demo/prerelease mode
if ((VICTUAL_MODE === 'dev' || VICTUAL_MODE === 'demo' || VICTUAL_MODE === 'prerelease') && !defined('VICTUAL_USER_ID'))
{
	define('VICTUAL_USER_ID', 1);
}

// Definitions for disabled authentication mode
if (VICTUAL_DISABLE_AUTH === true)
{
	if (!defined('VICTUAL_USER_ID'))
	{
		define('VICTUAL_USER_ID', 1);
	}
}

// The prerequisites which depend on the configured database engine. public/index.php
// checks everything else before this file is even loaded; the driver is only known here,
// once the configuration has been read.
try
{
	(new Victual\Helpers\PrerequisiteChecker())->checkDatabaseRequirements(VICTUAL_DB_DRIVER);
}
catch (\Victual\Helpers\ERequirementNotMet $ex)
{
	exit('Unable to run Victual: ' . $ex->getMessage());
}

// Check if any invalid entries in config.php have been made
try
{
	(new Victual\Helpers\ConfigurationValidator())->validateConfig();
}
catch (\Victual\Helpers\EInvalidConfig $ex)
{
	exit('Invalid setting in config.php: ' . $ex->getMessage());
}

// Create the view cache folder if it doesn't exist. A baked, read-only cache directory
// already exists and is not writable, so a failure here is not one: whatever is missing
// surfaces where it is used, with a message about that file rather than about mkdir.
if (!file_exists(VICTUAL_VIEWCACHE_PATH))
{
	@mkdir(VICTUAL_VIEWCACHE_PATH, 0755, true);
}

// Setup base application
AppFactory::setContainer(new DI\Container());
$app = AppFactory::create();

$container = $app->getContainer();
$container->set('view', function (Container $container)
{
	return new SlimBladeView(__DIR__ . '/views', VICTUAL_VIEWCACHE_PATH);
});

$container->set('UrlManager', function (Container $container)
{
	return new UrlManager(VICTUAL_BASE_URL);
});

$container->set('ApiKeyHeaderName', function (Container $container)
{
	return 'VICTUAL-API-KEY';
});

// Load routes from separate file
require_once __DIR__ . '/routes.php';

// Set base path if defined
if (!empty(VICTUAL_BASE_PATH))
{
	$app->setBasePath(VICTUAL_BASE_PATH);
}

$app->add(new LocaleMiddleware($container, $app->getResponseFactory()));
// Inside authentication: only an administrator's header counts (ADR-0062 decision 4)
$app->add(new TraceMiddleware($container, $app->getResponseFactory()));
$authMiddlewareClass = VICTUAL_AUTH_CLASS;
$app->add(new $authMiddlewareClass($container, $app->getResponseFactory()));

// Add default middleware
$app->addBodyParsingMiddleware();
$app->addRoutingMiddleware();
// Outside routing and authentication on purpose: a database whose schema does not match
// this code cannot be trusted to resolve a route or identify a user, and the answer is
// the same for every route anyway
$app->add(new SchemaVersionMiddleware($container, $app->getResponseFactory()));
// Error details (including stack traces) are only displayed in dev mode, and are always
// recorded: before this, a 500 in production left no trace anywhere, because gating the
// display on dev mode was not accompanied by anything taking over the operator's copy.
// (arguments are displayErrorDetails, logErrors, logErrorDetails)
//
// The logger is handed to the handler rather than to the middleware. Slim's error
// middleware only passes its logger to its own ErrorHandler, and this application replaces
// that with ExceptionController. Plan 11.
$errorLogger = new StderrLogger();
$errorMiddleware = $app->addErrorMiddleware(VICTUAL_MODE === 'dev', true, true);
$errorMiddleware->setDefaultErrorHandler(new ExceptionController($container, $app->getResponseFactory(), $errorLogger));

// Outermost of everything, which is what these two have to be and what registering them on
// the API route group could never make them (Slim's add() is LIFO - outermost last).
// Inside the group they ran after authentication and after routing, so an unauthenticated
// API call was answered with a bodyless, untyped 401 carrying no CORS headers, and an
// OPTIONS preflight - which matches no registered route - was refused by routing before
// CorsMiddleware could answer it. A catch-all `$app->any('/api/{routes:.+}', ...)` existed
// in routes.php to work around exactly that; it is deleted with this move.
//
// Out here they also wrap the error middleware, so a 404, a 405 and a 500 are typed and
// get their CORS headers like any other response. Both decide by path whether a request is
// theirs, so the rendered pages are unaffected. Plan 11.
$app->add(new JsonMiddleware($container, $app->getResponseFactory()));
$app->add(new ResourceMetadataMiddleware($container, $app->getResponseFactory()));
$app->add(new CorsMiddleware($container, $app->getResponseFactory()));
// Outside even those: a preflight needs the X-Request-Id header too (ADR-0062 decision 1)
$app->add(new RequestIdMiddleware($container, $app->getResponseFactory()));

$app->getRouteCollector()->setCacheFile(CachePaths::RouteCacheFile());

ob_clean(); // No response output before here
$app->run();
