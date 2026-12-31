<?php

use Victual\Services\DatabaseService;
use Victual\Services\OAuth\WorkloadDisabler;

if (PHP_SAPI !== 'cli')
{
	exit('This is a command line script');
}

define('VICTUAL_DATAPATH', getenv('VICTUAL_DATAPATH') ?: __DIR__ . '/../data');
require_once __DIR__ . '/../packages/autoload.php';

if (file_exists(VICTUAL_DATAPATH . '/config.php'))
{
	require_once VICTUAL_DATAPATH . '/config.php';
}
require_once __DIR__ . '/../config-dist.php';

try
{
	(new Victual\Helpers\ConfigurationValidator())->validateConfig();
	$targets = json_decode(getenv('VICTUAL_WORKLOAD_TARGETS') ?: '', true, flags: JSON_THROW_ON_ERROR);
	$worker = new WorkloadDisabler(DatabaseService::GetInstance()->GetDbConnectionRaw());
	$worker->Reconcile($targets);
}
catch (Throwable)
{
	// Never print a provider response, credentials or an exception trace in a Job log.
	fwrite(STDERR, "Workload disablement failed. Check targets, database access and Keycloak permissions. Retry this job.\n");
	exit(1);
}
