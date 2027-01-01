<?php

use Victual\Controllers\Api\BatteriesApiController;
use Victual\Controllers\Api\CalendarApiController;
use Victual\Controllers\Api\ChoresApiController;
use Victual\Controllers\Api\ConnectedAppsApiController;
use Victual\Controllers\Api\ConsumptionEventsApiController;
use Victual\Controllers\Api\ConsumptionRecipesApiController;
use Victual\Controllers\Api\ConsumptionRefillsApiController;
use Victual\Controllers\Api\FilesApiController;
use Victual\Controllers\Api\GenericEntityApiController;
use Victual\Controllers\Api\IdentitiesApiController;
use Victual\Controllers\Api\LoginRequirementApiController;
use Victual\Controllers\Api\OpenApiController;
use Victual\Controllers\Api\PrintApiController;
use Victual\Controllers\Api\RecipesApiController;
use Victual\Controllers\Api\RolesApiController;
use Victual\Controllers\Api\GroupsApiController;
use Victual\Controllers\Api\ServiceAccountsApiController;
use Victual\Controllers\LabelTemplatesController;
use Victual\Controllers\Api\LabelsApiController;
use Victual\Controllers\Api\LabelTemplatesApiController;
use Victual\Controllers\Api\LabelRenderApiController;
use Victual\Controllers\Api\LabelWorkerApiController;
use Victual\Controllers\Api\LabelPrintersApiController;
use Victual\Controllers\LabelPrintJobsController;
use Victual\Controllers\Api\StockApiController;
use Victual\Controllers\Api\SystemApiController;
use Victual\Controllers\Api\TasksApiController;
use Victual\Controllers\Api\UsersApiController;
use Victual\Controllers\BatteriesController;
use Victual\Controllers\CalendarController;
use Victual\Controllers\ConnectedAppsController;
use Victual\Controllers\ConsumptionInboxController;
use Victual\Controllers\ConsumptionRecipesController;
use Victual\Controllers\ConsumptionRefillsController;
use Victual\Controllers\ChoresController;
use Victual\Controllers\EquipmentController;
use Victual\Controllers\GenericEntityController;
use Victual\Controllers\IdentitiesController;
use Victual\Controllers\LoginRequirementController;
use Victual\Controllers\LoginController;
use Victual\Controllers\RecipesController;
use Victual\Controllers\StockController;
use Victual\Controllers\StockReportsController;
use Victual\Controllers\SystemController;
use Victual\Controllers\TasksController;
use Victual\Controllers\UsersController;
use Victual\Middleware\PathParameterMiddleware;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

$app->group('', function (RouteCollectorProxy $group)
{
	// System routes
	$group->get('/', [SystemController::class, 'Root'])->setName('root');
	$group->get('/about', [SystemController::class, 'About']);
	$group->get('/manifest', [SystemController::class, 'Manifest']);
	$group->get('/barcodescannertesting', [SystemController::class, 'BarcodeScannerTesting']);

	// Login routes
	$group->get('/login', [LoginController::class, 'LoginPage'])->setName('login');
	$group->post('/login', [LoginController::class, 'ProcessLogin'])->setName('login');
	$group->post('/oauth/login', [LoginController::class, 'StartProviderLogin'])->setName('oauth-login');
	// POST rather than GET: logging out changes state, and a state-changing GET is
	// reachable by an <img> tag on any page the browser loads. Sweep finding S8.
	$group->post('/logout', [LoginController::class, 'Logout']);

	// Generic entity interaction
	$group->get('/userfields', [GenericEntityController::class, 'UserfieldsList']);
	$group->get('/userfield/{userfieldId}', [GenericEntityController::class, 'UserfieldEditForm']);
	$group->get('/userentities', [GenericEntityController::class, 'UserentitiesList']);
	$group->get('/userentity/{userentityId}', [GenericEntityController::class, 'UserentityEditForm']);
	$group->get('/userobjects/{userentityName}', [GenericEntityController::class, 'UserobjectsList']);
	$group->get('/userobject/{userentityName}/{userobjectId}', [GenericEntityController::class, 'UserobjectEditForm']);

	// User routes
	$group->get('/users', [UsersController::class, 'UsersList']);
	$group->get('/user/{userId}', [UsersController::class, 'UserEditForm']);
	$group->get('/permission-sources/{kind}/{id}', [UsersController::class, 'PermissionSources']);
	$group->get('/user/{userId}/permissions', [UsersController::class, 'PermissionList']);
	$group->get('/usersettings', [UsersController::class, 'UserSettings']);

	// Account links (404 while no OAuth issuer is configured)
	$group->get('/user/{userId}/identities', [IdentitiesController::class, 'IdentitiesPage']);
	$group->get('/oauth/callback', [IdentitiesController::class, 'Callback'])->setName('oauth-callback');

	// Whether everyone has to sign in through Keycloak (404 while no OAuth issuer is configured)
	$group->get('/signinsettings', [LoginRequirementController::class, 'SettingsPage']);

	// Connected apps and their registration (404 while they are not configured)
	$group->get('/connectedapps', [ConnectedAppsController::class, 'ConnectedAppsPage']);
	$group->post('/oauth/register', [ConnectedAppsController::class, 'Register'])->setName('oauth-register');

	$group->get('/services', [UsersController::class, 'Services']);
	$group->get('/groups', [UsersController::class, 'GroupsList']);
	$group->get('/group/{groupId}', [UsersController::class, 'GroupEditForm']);
	$group->get('/roles', [UsersController::class, 'RolesList']);
	$group->get('/role/{roleId}', [UsersController::class, 'RoleEditForm']);

	// Stock master data routes
	$group->get('/products', [StockController::class, 'ProductsList']);
	$group->get('/product/{productId}', [StockController::class, 'ProductEditForm']);
	$group->get('/quantityunits', [StockController::class, 'QuantityUnitsList']);
	$group->get('/quantityunit/{quantityunitId}', [StockController::class, 'QuantityUnitEditForm']);
	$group->get('/quantityunitconversion/{quConversionId}', [StockController::class, 'QuantityUnitConversionEditForm']);
	$group->get('/productgroups', [StockController::class, 'ProductGroupsList']);
	$group->get('/productgroup/{productGroupId}', [StockController::class, 'ProductGroupEditForm']);

	// Stock handling routes
	$group->get('/stockoverview', [StockController::class, 'Overview']);
	$group->get('/stockentries', [StockController::class, 'Stockentries']);
	$group->get('/purchase', [StockController::class, 'Purchase']);
	$group->get('/consume', [StockController::class, 'Consume']);
	$group->get('/transfer', [StockController::class, 'Transfer']);
	$group->get('/inventory', [StockController::class, 'Inventory']);
	$group->get('/stockentry/{entryId}', [StockController::class, 'StockEntryEditForm']);
	$group->get('/stocksettings', [StockController::class, 'StockSettings']);
	$group->get('/labelprinters', [LabelPrintJobsController::class, 'Printers']);
	$group->get('/labelprintjobs', [LabelPrintJobsController::class, 'Index']);
	$group->get('/locationlabels', [StockController::class, 'LocationLabels']);
	$group->get('/labeltemplates', [LabelTemplatesController::class, 'TemplatesList']);
	$group->get('/labeltemplate/{templateId}', [LabelTemplatesController::class, 'TemplateEditor']);
	$group->get('/locations', [StockController::class, 'LocationsList']);
	$group->get('/location/{locationId}', [StockController::class, 'LocationEditForm']);
	$group->get('/stockjournal', [StockController::class, 'Journal']);
	$group->get('/locationcontentsheet', [StockController::class, 'LocationContentSheet']);
	$group->get('/quantityunitpluraltesting', [StockController::class, 'QuantityUnitPluralFormTesting']);
	$group->get('/stockjournal/summary', [StockController::class, 'JournalSummary']);
	$group->get('/productbarcodes/{productBarcodeId}', [StockController::class, 'ProductBarcodesEditForm']);
	$group->get('/productsubstitutions/new', [StockController::class, 'ProductSubstitutionEditForm']);
	$group->get('/quantityunitconversionsresolved', [StockController::class, 'QuantityUnitConversionsResolved']);
	$group->get('/stockreports/spendings', [StockReportsController::class, 'Spendings']);

	// Stock price tracking
	$group->get('/shoppinglocations', [StockController::class, 'ShoppingLocationsList']);
	$group->get('/shoppinglocation/{shoppingLocationId}', [StockController::class, 'ShoppingLocationEditForm']);

	// Shopping list routes
	$group->get('/shoppinglist', [StockController::class, 'ShoppingList']);
	$group->get('/shoppinglistitem/{itemId}', [StockController::class, 'ShoppingListItemEditForm']);
	$group->get('/shoppinglist/{listId}', [StockController::class, 'ShoppingListEditForm']);
	$group->get('/shoppinglistsettings', [StockController::class, 'ShoppingListSettings']);

	// Recipe routes
	$group->get('/recipes', [RecipesController::class, 'Overview']);
	$group->get('/recipe/{recipeId}', [RecipesController::class, 'RecipeEditForm']);
	$group->get('/recipe/{recipeId}/pos/{recipePosId}', [RecipesController::class, 'RecipePosEditForm']);
	$group->get('/recipessettings', [RecipesController::class, 'RecipesSettings']);

	// Private consumption recipes (ADR-0040): a shell page; the data comes from /api/consumption
	$group->get('/consumptionrecipes', [ConsumptionRecipesController::class, 'Overview']);
	// External consumption events that need a decision (ADR-0041): a shell page over /api/consumption/events
	$group->get('/consumptioninbox', [ConsumptionInboxController::class, 'Overview']);
	// Refill dates, orders and notices of the private consumption recipes (ADR-0042): a shell page over /api/refills
	$group->get('/consumptionrefills', [ConsumptionRefillsController::class, 'Overview']);

	// Meal plan routes
	$group->get('/mealplan', [RecipesController::class, 'MealPlan']);
	$group->get('/mealplansections', [RecipesController::class, 'MealPlanSectionsList']);
	$group->get('/mealplansection/{sectionId}', [RecipesController::class, 'MealPlanSectionEditForm']);

	// Chore routes
	$group->get('/choresoverview', [ChoresController::class, 'Overview']);
	$group->get('/choretracking', [ChoresController::class, 'TrackChoreExecution']);
	$group->get('/choresjournal', [ChoresController::class, 'Journal']);
	$group->get('/chores', [ChoresController::class, 'ChoresList']);
	$group->get('/chore/{choreId}', [ChoresController::class, 'ChoreEditForm']);
	$group->get('/choressettings', [ChoresController::class, 'ChoresSettings']);

	// Battery routes
	$group->get('/batteriesoverview', [BatteriesController::class, 'Overview']);
	$group->get('/batterytracking', [BatteriesController::class, 'TrackChargeCycle']);
	$group->get('/batteriesjournal', [BatteriesController::class, 'Journal']);
	$group->get('/batteries', [BatteriesController::class, 'BatteriesList']);
	$group->get('/battery/{batteryId}', [BatteriesController::class, 'BatteryEditForm']);
	$group->get('/batteriessettings', [BatteriesController::class, 'BatteriesSettings']);

	// Task routes
	$group->get('/tasks', [TasksController::class, 'Overview']);
	$group->get('/task/{taskId}', [TasksController::class, 'TaskEditForm']);
	$group->get('/taskcategories', [TasksController::class, 'TaskCategoriesList']);
	$group->get('/taskcategory/{categoryId}', [TasksController::class, 'TaskCategoryEditForm']);
	$group->get('/taskssettings', [TasksController::class, 'TasksSettings']);

	// Equipment routes
	$group->get('/equipment', [EquipmentController::class, 'Overview']);
	$group->get('/equipment/{equipmentId}', [EquipmentController::class, 'EditForm']);

	// Calendar routes
	$group->get('/calendar', [CalendarController::class, 'Overview']);

	// OpenAPI routes
	$group->get('/api', [OpenApiController::class, 'DocumentationUi']);
	$group->get('/manageapikeys', [OpenApiController::class, 'ApiKeysList']);
	// POST rather than GET, and for a much better reason than tidiness: as a GET this
	// creates an API key with an attacker-chosen description on any page load. Sweep
	// finding S8.
	$group->post('/manageapikeys/new', [OpenApiController::class, 'CreateNewApiKey']);
	// Same reasoning as /manageapikeys/new - rotating a key is a state change (issue #130).
	// It only creates the successor; retiring the predecessor stays the existing DELETE
	// action on its own row, deliberately, so that never happens as a side effect of this.
	$group->post('/manageapikeys/{id}/rotate', [OpenApiController::class, 'RotateApiKey']);
	$group->post('/manageapikeys/{id}/replace', [OpenApiController::class, 'ReplaceApiKey']);
});

$app->group('/api', function (RouteCollectorProxy $group)
{
	// OpenAPI
	$group->get('/openapi/specification', [OpenApiController::class, 'DocumentationSpec']);

	// System
	$group->get('/system/info', [SystemApiController::class, 'GetSystemInfo']);
	$group->get('/system/time', [SystemApiController::class, 'GetSystemTime']);
	$group->get('/system/db-changed-time', [SystemApiController::class, 'GetDbChangedTime']);
	$group->get('/system/config', [SystemApiController::class, 'GetConfig']);
	$group->post('/system/log-missing-localization', [SystemApiController::class, 'LogMissingLocalization']);
	$group->get('/system/localization-strings', [SystemApiController::class, 'GetLocalizationStrings']);

	// Generic entity interaction
	$group->get('/objects/{entity}', [GenericEntityApiController::class, 'GetObjects']);
	$group->get('/objects/{entity}/{objectId}', [GenericEntityApiController::class, 'GetObject']);
	$group->post('/objects/{entity}', [GenericEntityApiController::class, 'AddObject']);
	$group->put('/objects/{entity}/{objectId}', [GenericEntityApiController::class, 'EditObject']);
	$group->delete('/objects/{entity}/{objectId}', [GenericEntityApiController::class, 'DeleteObject']);
	$group->get('/userfields/{entity}/{objectId}', [GenericEntityApiController::class, 'GetUserfields']);
	$group->put('/userfields/{entity}/{objectId}', [GenericEntityApiController::class, 'SetUserfields']);

	// Files
	$group->put('/files/{group}/{fileName}', [FilesApiController::class, 'UploadFile']);
	$group->get('/files/{group}/{fileName}', [FilesApiController::class, 'ServeFile']);
	$group->delete('/files/{group}/{fileName}', [FilesApiController::class, 'DeleteFile']);

	// Users
	$group->get('/users', [UsersApiController::class, 'GetUsers']);
	$group->post('/users', [UsersApiController::class, 'CreateUser']);
	$group->put('/users/{userId}', [UsersApiController::class, 'EditUser']);
	$group->delete('/users/{userId}', [UsersApiController::class, 'DeleteUser']);
	$group->post('/users/{userId}/disable', [UsersApiController::class, 'DisableUser']);
	$group->post('/users/{userId}/enable', [UsersApiController::class, 'EnableUser']);
	$group->get('/permission-sources/{kind}/{id}', [UsersApiController::class, 'PermissionSources']);
	$group->get('/users/{userId}/permissions', [UsersApiController::class, 'ListPermissions']);
	$group->post('/users/{userId}/permissions', [UsersApiController::class, 'AddPermission']);
	$group->put('/users/{userId}/permissions', [UsersApiController::class, 'SetPermissions']);
	$group->get('/auth-audit', [UsersApiController::class, 'ListAuthAudit']);

	// Account links (404 while no OAuth issuer is configured)
	$group->get('/users/{userId}/identities', [IdentitiesApiController::class, 'ListIdentities']);
	$group->post('/users/{userId}/identities', [IdentitiesApiController::class, 'LinkIdentity']);
	$group->post('/users/{userId}/identities/{identityId}/unlink', [IdentitiesApiController::class, 'UnlinkIdentity']);
	$group->post('/user/identities/start-link', [IdentitiesApiController::class, 'StartLink']);

	// Whether everyone has to sign in through Keycloak (404 while no OAuth issuer is configured)
	$group->get('/oauth/login-requirement', [LoginRequirementApiController::class, 'GetRequirement']);
	$group->put('/oauth/login-requirement', [LoginRequirementApiController::class, 'SetRequirement']);

	// Connected apps (404 while no OAuth issuer is configured)
	$group->get('/user/connected-apps', [ConnectedAppsApiController::class, 'ListConnectedApps']);
	$group->post('/user/connected-apps/{grantId}/revoke', [ConnectedAppsApiController::class, 'RevokeConnectedApp']);

	// Service accounts and versioned packages
	$group->get('/service-accounts', [ServiceAccountsApiController::class, 'Inventory']);
	$group->post('/service-accounts', [ServiceAccountsApiController::class, 'CreateAccount']);
	$group->post('/service-accounts/credentials', [ServiceAccountsApiController::class, 'IssueCredential']);
	$group->post('/service-accounts/packages', [ServiceAccountsApiController::class, 'CreateVersion']);
	$group->post('/service-accounts/credentials/move/preview', [ServiceAccountsApiController::class, 'PreviewMove']);
	$group->post('/service-accounts/credentials/move', [ServiceAccountsApiController::class, 'MoveCredential']);
	$group->post('/service-accounts/packages/narrow/preview', [ServiceAccountsApiController::class, 'PreviewReduction']);
	$group->post('/service-accounts/packages/narrow', [ServiceAccountsApiController::class, 'NarrowVersion']);
	$group->post('/service-accounts/credentials/revoke', [ServiceAccountsApiController::class, 'RevokeCredential']);
	$group->post('/service-accounts/revoke', [ServiceAccountsApiController::class, 'RevokeAccount']);
	$group->post('/service-accounts/packages/retire', [ServiceAccountsApiController::class, 'RetireVersion']);

	// Household groups
	$group->get('/groups', [GroupsApiController::class, 'ListGroups']);
	$group->get('/groups/{groupId}', [GroupsApiController::class, 'GetGroup']);

	// Role bundles
	$group->get('/roles', [RolesApiController::class, 'ListRoles']);
	$group->post('/labels/pair', [LabelWorkerApiController::class, 'Dispatch'])->setName('labels-pair');
	$group->post('/labels/credentials/rotate', [LabelWorkerApiController::class, 'Dispatch'])->setName('labels-rotate');
	$group->post('/labels/register', [LabelWorkerApiController::class, 'Dispatch'])->setName('labels-register');
	$group->post('/labels/jobs/claim', [LabelWorkerApiController::class, 'Dispatch'])->setName('labels-claim');
	$group->post('/labels/attempts/{attemptId}/heartbeat', [LabelWorkerApiController::class, 'Dispatch'])->setName('labels-heartbeat');
	$group->post('/labels/attempts/{attemptId}/sent', [LabelWorkerApiController::class, 'Dispatch'])->setName('labels-sent');
	$group->post('/labels/attempts/{attemptId}/result', [LabelWorkerApiController::class, 'Dispatch'])->setName('labels-result');
	$group->post('/labels/attempts/{attemptId}/evidence', [LabelWorkerApiController::class, 'Dispatch'])->setName('labels-evidence');
	$group->post('/labels/printers/{printerId}/status', [LabelWorkerApiController::class, 'Dispatch'])->setName('labels-status');
	$group->post('/labels/printers', [LabelPrintersApiController::class, 'Dispatch'])->setName('label-admin-printer-create');
	$group->put('/labels/printers/{printerId}', [LabelPrintersApiController::class, 'Dispatch'])->setName('label-admin-printer-update');
	$group->post('/labels/printers/{printerId}/schema-version', [LabelPrintersApiController::class, 'Dispatch'])->setName('label-admin-printer-move');
	$group->delete('/labels/printers/{printerId}', [LabelPrintersApiController::class, 'Dispatch'])->setName('label-admin-printer-delete');
	$group->post('/labels/workers', [LabelPrintersApiController::class, 'Dispatch'])->setName('label-admin-worker-create');
	$group->put('/labels/workers/{workerId}', [LabelPrintersApiController::class, 'Dispatch'])->setName('label-admin-worker-update');
	$group->post('/labels/workers/{workerId}/pairing-material', [LabelPrintersApiController::class, 'Dispatch'])->setName('label-admin-pairing');
	$group->post('/labels/workers/{workerId}/credentials', [LabelPrintersApiController::class, 'Dispatch'])->setName('label-admin-issue');
	$group->delete('/labels/workers/{workerId}/credentials', [LabelPrintersApiController::class, 'Dispatch'])->setName('label-admin-revoke');
	$group->get('/labels/jobs', [LabelPrintersApiController::class, 'Dispatch'])->setName('label-admin-jobs');
	$group->post('/labels/jobs/{jobId}/authorize-attempt', [LabelPrintersApiController::class, 'Dispatch'])->setName('label-admin-authorize');
	$group->get('/labels/drivers/{driverId}/schemas/{schemaVersion}', [LabelPrintersApiController::class, 'Dispatch'])->setName('label-admin-schema');
	// Plan 27's four print operations plus cancellation. MASTER_DATA_EDIT and the domain read.
	$group->post('/labels/locations/{locationId}/print', [LabelsApiController::class, 'Operate'])->setName('label-op-print');
	$group->post('/labels/locations/{locationId}/print-subtree', [LabelsApiController::class, 'Operate'])->setName('label-op-print-subtree');
	$group->post('/labels/locations/{locationId}/revised-print', [LabelsApiController::class, 'Operate'])->setName('label-op-revised-print');
	// Plan 32: the generic pair over all six kinds, including location - the two routes above
	// are not renamed, but the OpenAPI spec marks them as the same operation as these.
	$group->post('/labels/{kind:location|product|stock_entry|recipe|chore|battery}/{id:[0-9]+}/print', [LabelsApiController::class, 'Operate'])->setName('label-op-print-generic');
	$group->post('/labels/{kind:location|product|stock_entry|recipe|chore|battery}/{id:[0-9]+}/revised-print', [LabelsApiController::class, 'Operate'])->setName('label-op-revised-print-generic');
	$group->post('/labels/jobs/{jobId}/reprint', [LabelsApiController::class, 'Operate'])->setName('label-op-reprint');
	$group->post('/labels/jobs/{jobId}/cancel', [LabelsApiController::class, 'Operate'])->setName('label-op-cancel');
	$group->post('/labels/artifacts/{artifactId}/promote', [LabelsApiController::class, 'Operate'])->setName('label-op-promote');

	// Template and asset administration, and previews. ADMIN.
	$group->get('/labels/templates', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-templates-list');
	$group->post('/labels/templates', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-templates-create');
	$group->get('/labels/templates/{templateId}/draft', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-templates-draft');
	$group->put('/labels/templates/{templateId}/draft', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-templates-save-draft');
	$group->post('/labels/templates/{templateId}/publish', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-templates-publish');
	$group->get('/labels/templates/{templateId}/versions', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-templates-versions');
	$group->put('/labels/templates/{templateId}/default-version', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-templates-default');
	$group->post('/labels/templates/{templateId}/archive', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-templates-archive');
	$group->post('/labels/templates/{templateId}/preview', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-preview');
	$group->get('/labels/assets', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-assets-list');
	$group->post('/labels/assets', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-assets-create');
	$group->post('/labels/assets/starter-fonts', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-assets-starter-fonts');
	$group->get('/labels/renders/{requestId}', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-render-status');
	$group->get('/labels/artifacts/{artifactId}/image', [LabelTemplatesApiController::class, 'PreviewImage'])->setName('label-artifact-image');
	$group->post('/labels/workers/{workerId}/renderer-credentials', [LabelTemplatesApiController::class, 'Dispatch'])->setName('label-renderer-credential');

	// The renderer's own routes, and the two byte fetches. Typed credentials only; neither
	// group is in the OpenAPI FileGroups enum, so the generic files API refuses both.
	$group->post('/labels/render/claim', [LabelRenderApiController::class, 'Dispatch'])->setName('labels-render-claim');
	$group->post('/labels/render/{requestId}/result', [LabelRenderApiController::class, 'Dispatch'])->setName('labels-render-result');
	$group->post('/labels/render/{requestId}/invalid', [LabelRenderApiController::class, 'Dispatch'])->setName('labels-render-invalid');
	$group->post('/labels/render/{requestId}/failed', [LabelRenderApiController::class, 'Dispatch'])->setName('labels-render-failed');
	$group->get('/labels/assets/{assetId}/bytes', [LabelRenderApiController::class, 'Bytes'])->setName('labels-asset-bytes');
	$group->get('/labels/artifacts/{artifactId}/bytes', [LabelRenderApiController::class, 'Bytes'])->setName('labels-artifact-bytes');
	$group->get('/labels/resolve/{code}', [LabelsApiController::class, 'Resolve']);
	$group->get('/labels/locations/{locationId}/context', [LabelsApiController::class, 'LocationContext']);
	$group->get('/labels/{kind:product|stock_entry|recipe|chore|battery}/{id:[0-9]+}/context', [LabelsApiController::class, 'Context']);
	$group->post('/groups', [GroupsApiController::class, 'CreateGroup']);
	$group->put('/groups/{groupId}', [GroupsApiController::class, 'EditGroup']);
	$group->delete('/groups/{groupId}', [GroupsApiController::class, 'DeleteGroup']);
	$group->put('/groups/{groupId}/members', [GroupsApiController::class, 'SetMembers']);
	$group->put('/groups/{groupId}/roles', [GroupsApiController::class, 'SetRoles']);
	$group->post('/groups/{groupId}/members/preview', [GroupsApiController::class, 'PreviewMembers']);
	$group->post('/groups/{groupId}/roles/preview', [GroupsApiController::class, 'PreviewRoles']);
	$group->post('/groups/{groupId}/delete/preview', [GroupsApiController::class, 'PreviewDelete']);
	$group->post('/roles/{roleId}/delete/preview', [RolesApiController::class, 'PreviewDelete']);
	$group->post('/roles/{roleId}/permissions/preview', [RolesApiController::class, 'PreviewPermissions']);
	$group->post('/roles', [RolesApiController::class, 'CreateRole']);
	$group->put('/roles/{roleId}', [RolesApiController::class, 'EditRole']);
	$group->delete('/roles/{roleId}', [RolesApiController::class, 'DeleteRole']);
	$group->get('/roles/{roleId}/permissions', [RolesApiController::class, 'ListPermissions']);
	$group->put('/roles/{roleId}/permissions', [RolesApiController::class, 'SetPermissions']);
	$group->get('/users/{userId}/roles', [RolesApiController::class, 'ListUserRoles']);
	$group->put('/users/{userId}/roles', [RolesApiController::class, 'SetUserRoles']);

	// User
	$group->get('/user', [UsersApiController::class, 'CurrentUser']);
	$group->get('/user/capabilities', [UsersApiController::class, 'CurrentUserCapabilities']);
	$group->get('/user/settings', [UsersApiController::class, 'GetUserSettings']);
	$group->get('/user/settings/{settingKey}', [UsersApiController::class, 'GetUserSetting']);
	$group->put('/user/settings/{settingKey}', [UsersApiController::class, 'SetUserSetting']);
	$group->delete('/user/settings/{settingKey}', [UsersApiController::class, 'DeleteUserSetting']);

	// Stock
	$group->get('/stock', [StockApiController::class, 'CurrentStock']);
	$group->get('/stock/entry/{entryId}', [StockApiController::class, 'StockEntry']);
	$group->put('/stock/entry/{entryId}', [StockApiController::class, 'EditStockEntry']);
	$group->post('/stock/entry/{entryId}/measure', [StockApiController::class, 'MeasureStockEntry']);
	$group->get('/stock/volatile', [StockApiController::class, 'CurrentVolatileStock']);
	// FastRoute selects the first match before the middleware checks numeric ids.
	// Barcodes can be "entries", "locations", "price-history" or "merge".
	$group->get('/stock/products/by-barcode/{barcode}', [StockApiController::class, 'ProductDetailsByBarcode']);
	$group->post('/stock/products/by-barcode/{barcode}/add', [StockApiController::class, 'AddProductByBarcode']);
	$group->post('/stock/products/by-barcode/{barcode}/consume', [StockApiController::class, 'ConsumeProductByBarcode']);
	$group->post('/stock/products/by-barcode/{barcode}/transfer', [StockApiController::class, 'TransferProductByBarcode']);
	$group->post('/stock/products/by-barcode/{barcode}/inventory', [StockApiController::class, 'InventoryProductByBarcode']);
	$group->post('/stock/products/by-barcode/{barcode}/open', [StockApiController::class, 'OpenProductByBarcode']);
	$group->get('/stock/products/{productId}', [StockApiController::class, 'ProductDetails']);
	$group->get('/stock/products/{productId}/entries', [StockApiController::class, 'ProductStockEntries']);
	$group->get('/stock/products/{productId}/locations', [StockApiController::class, 'ProductStockLocations']);
	$group->get('/stock/products/{productId}/price-history', [StockApiController::class, 'ProductPriceHistory']);
	$group->post('/stock/products/{productId}/add', [StockApiController::class, 'AddProduct']);
	$group->post('/stock/products/{productId}/consume', [StockApiController::class, 'ConsumeProduct']);
	$group->post('/stock/products/{productId}/transfer', [StockApiController::class, 'TransferProduct']);
	$group->post('/stock/products/{productId}/inventory', [StockApiController::class, 'InventoryProduct']);
	$group->post('/stock/products/{productId}/open', [StockApiController::class, 'OpenProduct']);
	$group->post('/stock/products/{productIdToKeep}/merge/{productIdToRemove}', [StockApiController::class, 'MergeProducts']);
	$group->get('/stock/locations/{locationId}/entries', [StockApiController::class, 'LocationStockEntries']);
	$group->post('/stock/locations/{locationId}/weigh', [StockApiController::class, 'WeighLocation']);
	$group->post('/stock/locations/by-label/{code}/weigh', [StockApiController::class, 'WeighLocationByLabel']);
	$group->get('/stock/bookings/{bookingId}', [StockApiController::class, 'StockBooking']);
	$group->post('/stock/bookings/{bookingId}/undo', [StockApiController::class, 'UndoBooking']);
	$group->get('/stock/transactions/{transactionId}', [StockApiController::class, 'StockTransactions']);
	$group->post('/stock/transactions/{transactionId}/undo', [StockApiController::class, 'UndoTransaction']);
	$group->get('/stock/barcodes/external-lookup/{barcode}', [StockApiController::class, 'ExternalBarcodeLookup']);

	// Shopping list
	$group->post('/stock/shoppinglist/add-missing-products', [StockApiController::class, 'AddMissingProductsToShoppingList']);
	$group->post('/stock/shoppinglist/add-overdue-products', [StockApiController::class, 'AddOverdueProductsToShoppingList']);
	$group->post('/stock/shoppinglist/add-expired-products', [StockApiController::class, 'AddExpiredProductsToShoppingList']);
	$group->post('/stock/shoppinglist/clear', [StockApiController::class, 'ClearShoppingList']);
	$group->post('/stock/shoppinglist/add-product', [StockApiController::class, 'AddProductToShoppingList']);
	$group->post('/stock/shoppinglist/remove-product', [StockApiController::class, 'RemoveProductFromShoppingList']);

	// Recipes
	$group->post('/recipes/{recipeId}/add-not-fulfilled-products-to-shoppinglist', [RecipesApiController::class, 'AddNotFulfilledProductsToShoppingList']);
	$group->get('/recipes/{recipeId}/fulfillment', [RecipesApiController::class, 'GetRecipeFulfillment']);
	$group->post('/recipes/{recipeId}/consume', [RecipesApiController::class, 'ConsumeRecipe']);
	$group->get('/recipes/fulfillment', [RecipesApiController::class, 'GetRecipeFulfillment']);
	$group->Post('/recipes/{recipeId}/copy', [RecipesApiController::class, 'CopyRecipe']);

	// Private consumption recipes (ADR-0040, ADR-0041)
	$group->get('/consumption/recipes', [ConsumptionRecipesApiController::class, 'ListRecipes']);
	$group->post('/consumption/recipes', [ConsumptionRecipesApiController::class, 'CreateRecipe']);
	$group->get('/consumption/recipes/{recipeId}', [ConsumptionRecipesApiController::class, 'GetRecipe']);
	$group->put('/consumption/recipes/{recipeId}', [ConsumptionRecipesApiController::class, 'UpdateRecipe']);
	$group->delete('/consumption/recipes/{recipeId}', [ConsumptionRecipesApiController::class, 'DeleteRecipe']);
	$group->post('/consumption/recipes/{recipeId}/consume', [ConsumptionRecipesApiController::class, 'ConsumeRecipe']);
	$group->get('/consumption/recipes/{recipeId}/events', [ConsumptionRecipesApiController::class, 'ListEvents']);
	$group->post('/consumption/recipes/{recipeId}/events/{eventId}/undo', [ConsumptionRecipesApiController::class, 'UndoEvent']);
	$group->get('/consumption/recipes/{recipeId}/shares', [ConsumptionRecipesApiController::class, 'ListShares']);
	$group->post('/consumption/recipes/{recipeId}/shares', [ConsumptionRecipesApiController::class, 'AddShare']);
	$group->put('/consumption/recipes/{recipeId}/shares/{userId}', [ConsumptionRecipesApiController::class, 'SetShareRights']);
	$group->delete('/consumption/recipes/{recipeId}/shares/{userId}', [ConsumptionRecipesApiController::class, 'RemoveShare']);
	$group->post('/consumption/recipes/{recipeId}/transfer', [ConsumptionRecipesApiController::class, 'TransferOwnership']);

	// Refill history, reorder estimates, orders and notices of a private consumption recipe (ADR-0042)
	$group->get('/consumption/recipes/{recipeId}/refill', [ConsumptionRefillsApiController::class, 'GetRefill']);
	$group->put('/consumption/recipes/{recipeId}/refill', [ConsumptionRefillsApiController::class, 'SetSettings']);
	$group->post('/consumption/recipes/{recipeId}/refill/fills', [ConsumptionRefillsApiController::class, 'RecordFill']);
	$group->post('/consumption/recipes/{recipeId}/refill/fills/{fillId}/void', [ConsumptionRefillsApiController::class, 'VoidFill']);
	$group->post('/consumption/recipes/{recipeId}/refill/orders', [ConsumptionRefillsApiController::class, 'RecordOrder']);
	$group->post('/consumption/recipes/{recipeId}/refill/orders/{orderId}/receive', [ConsumptionRefillsApiController::class, 'ReceiveOrder']);
	$group->post('/consumption/recipes/{recipeId}/refill/orders/{orderId}/cancel', [ConsumptionRefillsApiController::class, 'CancelOrder']);
	$group->get('/refills', [ConsumptionRefillsApiController::class, 'ListRefills']);
	$group->get('/refills/notices', [ConsumptionRefillsApiController::class, 'ListNotices']);
	$group->post('/refills/notices/ack', [ConsumptionRefillsApiController::class, 'AcknowledgeNotice']);

	// External consumption events and their mappings (ADR-0041). The two fixed-segment POST routes are
	// declared before the identity routes so that `batch` and `resolve` are never read as a source system.
	$group->get('/consumption/capabilities', [ConsumptionEventsApiController::class, 'Capabilities']);
	$group->post('/consumption/events/batch', [ConsumptionEventsApiController::class, 'BatchEvents']);
	$group->post('/consumption/events/resolve', [ConsumptionEventsApiController::class, 'BulkResolve']);
	$group->get('/consumption/events', [ConsumptionEventsApiController::class, 'ListEvents']);
	$group->put('/consumption/events/{source_system}/{source_event_id}', [ConsumptionEventsApiController::class, 'PutEvent']);
	$group->get('/consumption/events/{source_system}/{source_event_id}', [ConsumptionEventsApiController::class, 'GetEvent']);
	$group->delete('/consumption/events/{source_system}/{source_event_id}', [ConsumptionEventsApiController::class, 'DeleteEvent']);
	$group->post('/consumption/events/{source_system}/{source_event_id}/resolve', [ConsumptionEventsApiController::class, 'ResolveEvent']);
	$group->get('/consumption/mappings', [ConsumptionEventsApiController::class, 'ListMappings']);
	$group->put('/consumption/mappings/{source_system}/{medication_ref}', [ConsumptionEventsApiController::class, 'PutMapping']);
	$group->get('/consumption/mappings/{source_system}/{medication_ref}', [ConsumptionEventsApiController::class, 'GetMapping']);
	$group->delete('/consumption/mappings/{source_system}/{medication_ref}', [ConsumptionEventsApiController::class, 'DeleteMapping']);


	// Chores
	$group->get('/chores', [ChoresApiController::class, 'Current']);
	$group->get('/chores/{choreId}', [ChoresApiController::class, 'ChoreDetails']);
	$group->post('/chores/{choreId}/execute', [ChoresApiController::class, 'TrackChoreExecution']);
	$group->post('/chores/executions/{executionId}/undo', [ChoresApiController::class, 'UndoChoreExecution']);
	$group->post('/chores/executions/calculate-next-assignments', [ChoresApiController::class, 'CalculateNextExecutionAssignments']);
	$group->post('/chores/{choreIdToKeep}/merge/{choreIdToRemove}', [ChoresApiController::class, 'MergeChores']);

	// Printing
	$group->get('/print/shoppinglist/thermal', [PrintApiController::class, 'PrintShoppingListThermal']);

	// Batteries
	$group->get('/batteries', [BatteriesApiController::class, 'Current']);
	$group->get('/batteries/{batteryId}', [BatteriesApiController::class, 'BatteryDetails']);
	$group->post('/batteries/{batteryId}/charge', [BatteriesApiController::class, 'TrackChargeCycle']);
	$group->post('/batteries/charge-cycles/{chargeCycleId}/undo', [BatteriesApiController::class, 'UndoChargeCycle']);

	// Tasks
	$group->get('/tasks', [TasksApiController::class, 'Current']);
	$group->post('/tasks/{taskId}/complete', [TasksApiController::class, 'MarkTaskAsCompleted']);
	$group->post('/tasks/{taskId}/undo', [TasksApiController::class, 'UndoTask']);

	// Calendar
	$group->get('/calendar/ical', [CalendarApiController::class, 'Ical'])->setName('calendar-ical');
	$group->get('/calendar/ical/sharing-link', [CalendarApiController::class, 'IcalSharingLink']);
// CorsMiddleware and JsonMiddleware used to be added here too. They are now application
// level (app.php), outside authentication, which is the only place they can treat a 401
// and an OPTIONS preflight like every other API response. PathParameterMiddleware stays
// on the group - it needs the matched route - and is still wrapped by both, since
// application-level middleware is outside a group's.
//
// The catch-all `$app->any('/api/{routes:.+}', ...)` that used to follow this group is
// gone with them. It existed for CORS preflights, which the application-level middleware
// now answers; it was also, because it was `any` rather than `options`, what answered
// every unmatched /api/* request with an empty 200. Those are now a 404 from Slim through
// ExceptionController, which is a deliberate behaviour change rather than a side effect:
// two code paths adding the same headers was the worse of the two options. Plan 11.
})->add(new PathParameterMiddleware($container, $app->getResponseFactory()));
