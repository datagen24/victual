<?php

// @alters products, mqtt_product_entities, victual_auth.role_binding
// ADR-0071. A row lock needs UPDATE on one column of each table. The
// catalog owner's cleanup function never writes either timestamp.

use Victual\Services\Database\Schema\RoleBinding;
use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\DatabaseService;

$roles = RoleNames::FromConfiguration();
$catalog = $roles->Quoted('catalog_owner');
$pdo = DatabaseService::GetInstance()->GetDbConnectionRaw();
// A batched release may stop before the final role transfer. Move this
// owner's existing rights and record its name with the new DELETE grant.
RoleBinding::MovePrivileges($pdo, $roles, 'catalog_owner');
$pdo->prepare("INSERT INTO victual_auth.role_binding AS b (purpose, role_name) VALUES ('catalog_owner', ?)
	ON CONFLICT (purpose) DO UPDATE SET role_name = EXCLUDED.role_name, bound_at = CURRENT_TIMESTAMP
	WHERE b.role_name <> EXCLUDED.role_name")->execute([$roles->Get('catalog_owner')]);

$pdo->exec('GRANT SELECT (id, active), UPDATE (row_created_timestamp) ON public.products TO ' . $catalog);
$pdo->exec('GRANT SELECT (product_id), UPDATE (row_created_timestamp), DELETE ON public.mqtt_product_entities TO ' . $catalog);
