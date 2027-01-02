<?php

// Measure worker time from the first shutdown callback through the callbacks registered
// by the application. Leave auto_prepend_file available to the suite's coverage collector.
register_shutdown_function(static function ()
{
	$start = hrtime(true);
	register_shutdown_function(static function () use ($start)
	{
		$elapsed = hrtime(true) - $start;
		$cache = function_exists('apcu_enabled') && apcu_enabled() ? 'enabled' : 'unavailable';
		file_put_contents(getenv('MQTT_TEST_TIMINGS'), "$elapsed $cache\n", FILE_APPEND | LOCK_EX);
	});
});

require dirname(__DIR__, 2) . '/public/index.php';
