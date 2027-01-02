<?php

// @alters victual_auth.role_binding, mqtt_published_entities
// ADR-0071. Commit the publisher binding with its ledger grants so an interrupted
// batched release retains the identity of the login that received them.

use Victual\Services\Database\Schema\RoleBinding;
use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\DatabaseService;

RoleBinding::BindPublisherLedger(DatabaseService::GetInstance()->GetDbConnectionRaw(), RoleNames::FromConfiguration());
