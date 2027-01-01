# Roles and permissions

Open the [permission tree](../../diagrams/permission-tree.html) to see what a grant includes.
Select a parent to follow its branch or search the page for a permission name.

## The model

Grant the permissions for the records and actions someone needs. For example,
`LOCATIONS_READ` lets a client list locations and `LOCATIONS_CREATE` lets it add one.
Neither permission lets it change an existing location. Web pages often need several
reads to display related records. See [Domain reads](#domain-reads).

A permission with children is a bundle. Granting it includes every permission below
it in the tree. For example, `MASTER_DATA_ADD` gives access to six create operations,
including `LOCATIONS_CREATE`. Granting a child gives no access to its parent or siblings.
Direct grants and roles assigned to the user or any of their groups add together.
To remove access, check each source, including parent permissions. Adding a more
restrictive role never removes an existing grant.

Assign roles and direct grants on `/user/{id}/permissions`. Manage roles at `/roles`.
You can change a role's display name but not its code. Built-in roles cannot be deleted.
You must hold every permission you grant. To administer another user, you must also
hold every permission they have.

### Choose permissions

On a role or a user's permissions page, search by feature, resource, label or
permission name. **Show granted permissions only** includes inherited access.
Expand **All of these** to check what a bundle grants before you select it.

For example, select **Create products**. The editor lists the reads the product
form needs, including locations and quantity units. Choose **Add missing reads**
to select those permissions too. Review the selections before saving. You can
save the create permission alone for a caller that already knows the IDs.

The location form needs reads for locations, storage classes and quantity
units. Editing a product also needs reads for quantity unit conversions and
product substitutions. The editor suggests only the reads you still lack.

Removing a direct grant leaves access from roles and bundles in place. To remove
the direct grant while keeping inherited access, choose **Remove direct grant**.
Save the change. The same permission stays checked until you remove the last
source of access.

### Explain access

On a user's permissions page, choose **Explain user access**. Find a permission
in the report and read **Granted through**. A direct grant, a role and several
groups can all grant the same permission. Check the bundle name beside each
source before removing access. The report shows saved grants.

You need all the reads for the user's permissions page plus `GROUPS_READ`.
Other reports have an additional requirement.

| Report | Where to open it | Additional permission |
|---|---|---|
| API key | Select the key ID on the user's permissions page | `API_KEYS_READ` |
| OAuth grant | Select the grant ID on the same page | `AUTH_AUDIT_VIEW` |
| Service credential | Open **Services** and choose **Explain access** beside the credential | `SERVICE_ACCOUNTS_MANAGE` |

For a key with selected permissions, the report lists the selection and marks
a permission **Ineffective** if the owner no longer holds it. A read-only key
cannot write. An OAuth
report shows the scopes the app has used within its current grant. A token can
carry fewer scopes. If the owner loses a permission that a scope includes, the
report marks it **Ineffective** and gives the reason. Service reports show the
assigned package version. A calendar link also requires the owner's permission
to see each type of event.

Use `GET /api/permission-sources/{kind}/{id}` for the same report. Set `kind`
to `user`, `key`, `oauth` or `service` and use the corresponding numeric ID.
Use the credential ID for a service. The API accepts no OAuth tokens for this
administrative request.

### Account and role permissions

| Task | Permissions |
|---|---|
| List accounts or create one | `USER_ACCOUNTS_READ` to list, `USER_ACCOUNTS_CREATE` to create |
| Open another account's edit form | `USER_ACCOUNTS_READ` and `USER_ACCOUNTS_UPDATE` |
| Delete an account | `USER_ACCOUNTS_DELETE` |
| Open a user's permission list in the browser | `USER_ACCOUNTS_READ`, `USER_PERMISSIONS_READ`, `PERMISSIONS_READ`, `USER_ROLES_READ`, `ROLES_READ` and `ROLE_PERMISSIONS_READ` |
| Change direct grants or role assignments | `USER_PERMISSIONS_UPDATE` for direct grants, `USER_ROLES_UPDATE` for assignments |
| List, create, rename or delete roles | `ROLES_READ`, `ROLES_CREATE`, `ROLES_UPDATE` or `ROLES_DELETE` respectively |
| Inspect or change a role's grants | `ROLE_PERMISSIONS_READ` to inspect, `ROLE_PERMISSIONS_UPDATE` to change |

Before deleting a custom role, open **Roles** and choose **Delete**. Review the
accounts and credentials that would lose access. A direct grant or another
role can preserve access. Cancel to leave all assignments in place.
The preview requires `ROLES_DELETE`, `ROLES_READ`, `ROLE_PERMISSIONS_READ`,
`USER_ACCOUNTS_READ` and `PERMISSIONS_READ`. The API exposes the same preview
at `POST /api/roles/{roleId}/delete/preview`. Deletion checks authority again.

The API route `GET /api/users/{userId}/permissions` checks the same five grant and
role reads as the permission list. The browser also needs `USER_ACCOUNTS_READ` to
display the account. To list one user's roles through the API, use `USER_ROLES_READ`
and `ROLES_READ`.

New human accounts receive `USERFIELDS_READ` and `USERENTITIES_READ` directly. These allow
reading custom field and object definitions. You can revoke them, but check the user's
roles for the same grants. [Configuration](../configuration.md#authentication) lets you
add `DEFAULT_PERMISSIONS` and `DEFAULT_ROLES`. Both lists start empty.

### Household groups

Use a group when several people need the same roles. For example, assign a stock
role to a group of kitchen staff. A new member gets that role immediately. Removing
a member leaves any direct grants and roles from other groups in place.

1. Open **Groups** at `/groups`. Select **Add**, enter a name and save the group.
2. Open the group. Select its roles and preview the change. Confirm to save.
3. Select the members and preview the change. Check who gains or loses permissions
   before you confirm. Each list replaces the previous selection when you save it.

The preview shows changes to effective permissions and counts affected API keys
and OAuth grants. You can see your own credential IDs. For other accounts,
`API_KEYS_READ` shows key IDs and `AUTH_AUDIT_VIEW` shows grant IDs.
The preview omits users whose access stays the same. You can also preview
changes to an existing role's permissions if you can read the affected accounts.

The key count includes active calendar links when the change affects
`CALENDAR_VIEW` or an event read allowed by the link's package version.
The OAuth count excludes grants for clients without an active registration.
OAuth tokens only gain access within their scopes. They cannot manage or read groups.

| Task | Permissions |
|---|---|
| List groups | `GROUPS_READ` |
| Open a group with its members and roles | `GROUPS_READ`, `USER_ACCOUNTS_READ` and `ROLES_READ` |
| Create a group | `GROUPS_CREATE` |
| Rename a group or replace its roles | `GROUPS_UPDATE` |
| Replace its membership | `GROUP_MEMBERS_UPDATE` |
| Delete a group | `GROUPS_DELETE` |

Group previews require the reads to open a group, `PERMISSIONS_READ` and the
permission for the change. You must be able to administer every current and proposed
member and grant every current and proposed role. A provider-managed group only
allows local changes to its name, description and roles. Victual does not yet
synchronize membership with an identity provider.

### Built-in roles

| Role | Examples of what the initial grants allow |
|---|---|
| `GUEST` | View stock, recipes and the meal plan without seeing prices. |
| `CHILD` | Also consume and open stock, add or change shopping items, track chores and complete tasks. |
| `ADULT` | Book purchases, view prices, manage shopping lists and delete tasks. |
| `HOUSEHOLD_MANAGER` | Start with the Adult grants plus `MASTER_DATA_EDIT`. This includes managing products and printing labels. |
| `ADMIN` | Inherit every permission. Private medication records still require ownership or a share. |

## API key rights

A regular or MCP key can use all the owner's current permissions or a selection.
Existing keys keep their access after the upgrade.

1. Open **API keys** at `/manageapikeys` and choose **Add**. Select the type and
   expiry. The configured maximum still applies and defaults to 365 days.
2. Under **Rights**, select **Only these permissions**. Start with **Custom**,
   **Read-only**, **Shopping** or **Consume**. If you have `ROLES_READ` and
   `ROLE_PERMISSIONS_READ`, you can also copy a role. Editing the role later
   leaves the selection unchanged.
3. Search the tree and review the selected permissions, including any that
   a parent grants. The editor disables permissions the owner lacks. Review
   suggested reads and add the ones the client needs. For example, a shopping
   client that creates items may also need to read the lists.
4. Check **Read-only** if the client needs no writes. MCP keys start with this
   restriction. Review the list, save and copy the key before leaving the page.
   Victual shows the secret only once.

**Consume** includes `STOCK_CONSUME`. That permission also grants creation of
medication presets and updates and deletions of consumption events and
mappings. Check the inherited permissions before issuing a key.

Victual checks the selection against the owner on every request. If the owner
loses a selected permission, the key loses it too. Restoring the permission
restores access. New grants outside the selection have no effect. The **Rights**
column shows the selection and identifies permissions the owner has lost.

A selection limits permission checks. Routes that require only authentication
remain available, including the caller's profile, settings and capabilities.
A scoped key cannot create, list or edit keys. It can revoke only itself.
A read-only key cannot revoke any key.

Use **Rotate** to copy the selection and read-only setting. Delete the old key
after switching clients. To change the selection, choose **Change permissions**,
review the new list and choose **Revoke and replace key**. The old key stops
working immediately. Give the replacement to the client.

## Independent agents

Use an agent when automation needs its own identity and permissions. An agent
has no password, cannot sign in through a browser and cannot link a Keycloak
account. An [assistant using OAuth](#connected-apps) acts with the person's
permissions within the approved scopes. A [service account](#service-accounts)
uses a versioned package.

### Create an agent and issue a key

1. As a human administrator with `ADMIN`, open **Users** and choose **Add agent**.
   Enter a username. You become the accountable administrator. The agent
   receives no default permissions or roles.
2. Select the roles the agent needs and save. You can also use
   [household groups](#household-groups) and direct grants. Check
   [Explain user access](#explain-access) before issuing a key.
3. Open **API keys** at `/manageapikeys` and choose **Add**. Change **Key owner**
   from **My account** to the agent. Agent keys use the **Regular** type.
   Leave **Read-only** selected unless the agent needs to write.
4. Give the key to the automation. The key can use only the agent's grants within its selection.
   It inherits no permissions from the administrator. Disable the agent to stop
   access through all its keys.

To transfer responsibility, edit the agent, select an enabled human with
`ADMIN` under **Accountable administrator** and save. Reassign or delete
all the administrator's agents before you disable the administrator, delete
the account or remove its last source of `ADMIN`. This includes role and
group changes.

### Agent API

To create an agent, send `{"username":"pantry-reader","kind":"agent"}`
to `POST /api/users`. Omit both password fields and `administrator_id`.
Use `GET /api/users` to find the new account. Only agent records include
`kind` and `administrator_id`. The same fields appear in `GET /api/user`
when the agent uses its key.

An account cannot change kind. To reassign an agent with
`PUT /api/users/{userId}`, include its username, the new `administrator_id`
and the profile fields you want to keep.

## Service accounts

Open **Service accounts** at `/services` with `SERVICE_ACCOUNTS_MANAGE`. Each account
represents a workload. Each credential on the account uses one version of a permission
package. The page shows credential IDs and assignments. It never displays keys or tokens.

### Bind a Keycloak workload

1. In the Keycloak realm that Victual trusts, create a dedicated client for the client
   credentials grant. Use the API audience and a token lifetime of at most five minutes.
   Have Keycloak include the Boolean claim `victual_service: true` in the signed access
   token. Keep user scopes, `victual_client` and `act` out of the token.
2. Enter a name and choose **Create service account**. Victual does not create
   Keycloak clients or pair devices on this page.
3. Enter a package name and permission names. For example, give a location reader
   `LOCATIONS_READ`. Choose **Publish version** and check **Show permissions**.
   You must hold every catalog permission you include. Packages cannot grant administration.
4. Open **Bind a Keycloak workload**. Select the account and package version.
   Enter the client ID (`azp`) and the service account subject (`sub`) from Keycloak.
   For a label package, enter the active worker ID too. Choose **Bind credential**.
   The client and subject must each be unique, even after revocation.

Use the workload's access token as a bearer token. For the location reader,
`GET /api/objects/locations` should succeed and `GET /api/objects/products` should
return `403`. A custom package permits only `GET` and `HEAD` on
`/api/objects/{entity}` and `/api/objects/{entity}/{objectId}`. Each entity requires
its read permission. The supported entities are `locations`, `products`,
`product_groups`, `product_barcodes`, `quantity_units`, `shopping_locations`,
`storage_classes`, `quantity_unit_conversions`, `product_substitutions` and
`product_location_min_stock`. Label tokens work only on the assigned worker's
permitted label operations.

### Built-in accounts and classic keys

Existing calendar links and label worker, verifier and renderer keys keep their
permissions in version 1 of the matching `special-key/` package. New classic keys
start on version 1. Rotating a label key preserves its assigned version. A built-in
account accepts only its own key type. To restrict a key, copy its package and
remove unwanted permissions. Label packages require `LABEL_WORKERS_UPDATE` in
addition to `SERVICE_ACCOUNTS_MANAGE`.

Only a static key can serve a calendar subscription. Keep `CALENDAR_VIEW` in every
calendar version. The feed uses the sharing user's settings and permissions, limited
by the package. Disabling that user blocks the feed. Deleting the user deletes the
subscription key. A revoked link stays revoked when the user reopens the sharing
dialog.

### Change or end access

Publishing freezes the permissions in a bundle as they stand that day. Existing
credentials keep their assigned version. Choose a credential and a new version,
then **Preview changes**. Check the affected IDs and the permissions gained or lost
before you save. To reduce access for all credentials on a version in one operation,
select **All credentials** for that version. The destination must remove permissions
from the same package without adding any.

You must be able to grant both the current and proposed versions. Revoking a
credential or retiring a version also requires permission to grant that version.
Before retiring a version, move or revoke every credential using it. Built-in
version 1 stays available for new keys.

Choose **Revoke credential** to stop one credential or **Revoke account** to stop
every credential on a custom account. Revoke built-in credentials individually.
Victual checks revocation on the next request, even for an unexpired token.

To stop Keycloak issuing tokens, configure the Kubernetes CronJob
`victual-workload-disabler` in the Helm chart. List each workload and give the
CronJob’s service account permission to view and manage only those clients in
Keycloak. The job checks once a minute and retries after an outage. Check the
job logs and the client’s enabled state.
Disable the client yourself if the job is off or the client is outside its list.

## Disabling a user

Disable a user to keep them out without losing what they recorded. Use the **Disable user**
button on `/user/{id}`, or `POST /api/users/{userId}/disable`. **Enable user** and
`POST /api/users/{userId}/enable` undo it.

Victual ends the user's sessions. From the next request, Victual refuses the
user's password, API keys, delegated OAuth tokens, calendar links and proxy
identity. Their records, permissions and API keys stay. The keys work again
once you enable the user.

- Changing another user's status requires `USER_ACCOUNTS_UPDATE` and every permission
  that user holds. Opening the edit page also requires `USER_ACCOUNTS_READ`.
- Label credentials belong to a [service account](#service-accounts). Disabling or
  deleting the person who set up a worker leaves it running. Revoke the credential
  or deactivate the worker to stop it.
- The last enabled administrator with a usable local password cannot be disabled. An account
  created without a password, such as one created by an authenticating proxy, does not count
  until a password is set. Victual did not record this before migration 0323, so an older account of that
  kind does count. Check that another administrator can log in before you disable one.
- With `DISABLE_AUTH`, nobody is asked for a credential, so the flag has no effect.

## Prices

`STOCK_PRICES_VIEW` controls price visibility. `STOCK_PURCHASE` includes it, so
users with `STOCK` or `ADMIN` inherit it too. The initial Child and Guest grants omit
prices. Someone with either role can still see prices if another grant permits it.

Without the permission, web pages omit price fields and API responses omit the
corresponding JSON keys. Naming a hidden price field in `query[]` or `order` returns
`400`. The price history route and the Spendings report require price access.
`GET /api/stock/products/{productId}/price-history` also needs `STOCK_JOURNAL_READ`
and `STORES_READ`.

`FEATURE_FLAG_STOCK_PRICE_TRACKING` ([Configuration](../configuration.md#feature-flags))
controls tracking for the installation. Viewing prices requires both tracking and the
permission.

## Server details

Grant `SYSTEM_INFO_READ` to let someone see the PHP version, database engine and operating
system on the About page and through `GET /api/system/info`. Administrators inherit this
permission from `ADMIN`. Granting it directly gives no other administrator privileges.

Without this permission, the About page omits those rows. The API omits `php_version`,
`sqlite_version`, `database_engine` and `os`. The response still includes the Victual
version, the migration number, the stock booking capability and the client name.
OAuth access tokens receive only these basic fields, even when the account holds
`SYSTEM_INFO_READ`.

## Domain reads

The following pages require all the reads in their row. An account can hold these
permissions directly or through a bundle such as `STOCK_VIEW`.

| Page | Required reads |
|---|---|
| Products | `PRODUCTS_READ`, `LOCATIONS_READ`, `QUANTITY_UNITS_READ`, `PRODUCT_GROUPS_READ` and `STORES_READ` |
| Stock overview | All Products reads plus `STOCK_ENTRIES_READ` and `PRODUCT_BARCODES_READ` |
| Stock journal | `STOCK_JOURNAL_READ`, `PRODUCTS_READ`, `QUANTITY_UNITS_READ` and `LOCATIONS_READ` |
| Shopping list | `SHOPPING_LISTS_READ` and `SHOPPING_LIST_ITEMS_READ` |
| Recipes | `RECIPES_READ`, `RECIPE_INGREDIENTS_READ`, `RECIPE_NESTINGS_READ`, `PRODUCTS_READ`, `QUANTITY_UNITS_READ` and `QUANTITY_UNIT_CONVERSIONS_READ` |
| Meal plan | All Recipes reads plus `MEAL_PLAN_ENTRIES_READ` and `MEAL_PLAN_SECTIONS_READ` |
| Chores | `CHORES_READ`. The journal also needs `CHORE_LOG_READ`. |
| Tasks | `TASKS_READ` and `TASK_CATEGORIES_READ` |
| Batteries | `BATTERIES_READ`. The journal also needs `BATTERY_CHARGE_CYCLES_READ`. |
| Equipment | `EQUIPMENT_READ`. Downloading a manual needs `EQUIPMENT_MANUALS_READ`. |
| Calendar | `CALENDAR_VIEW`. Each event also depends on access to its source records. |

`CALENDAR_VIEW` also permits session-based iCal access and creating or reading a
calendar sharing link. Treat that link as a credential. A client with a valid sharing
secret can read the feed without signing in.

### Stock bookings

API bookings require `STOCK_ENTRIES_READ` for the receipt as well as the action
permission. The purchase, consume, transfer, open and inventory routes check
`STOCK_PURCHASE`, `STOCK_CONSUME`, `STOCK_TRANSFER`, `STOCK_OPEN` and `STOCK_INVENTORY`
respectively. Their barcode variants check both permissions before looking up the
barcode. Missing either returns `403` and leaves stock unchanged.

Editing or measuring an entry and weighing a location require `STOCK_ENTRIES_UPDATE`
and `STOCK_ENTRIES_READ`. Undoing a booking or transaction requires `STOCK_BOOKINGS_UNDO`.
Reading its journal record requires `STOCK_JOURNAL_READ`.

## Medication presets

`CONSUMPTION_PRESETS_READ` is required for every operation on a
[medication preset](../using-victual/consumption-recipes.md). A user must also own the
preset or have a share with the appropriate right. A share applies only to one preset
and grants no account permissions. Even an administrator needs access to that preset.

| Task | Right on an existing preset | Additional permission |
|---|---|---|
| List or open | Read | None |
| Create | None | `CONSUMPTION_PRESETS_CREATE` |
| Edit | Edit | `CONSUMPTION_PRESETS_UPDATE` |
| Delete | Ownership | `CONSUMPTION_PRESETS_DELETE` |
| Record consumption | Record consumption | `STOCK_CONSUME` |
| View your history | Read | `CONSUMPTION_EVENTS_READ` |
| Undo your consumption | Undo | `STOCK_BOOKINGS_UNDO` |
| List shares | Share | `CONSUMPTION_SHARES_READ` |
| Add, change or remove another person's share | Share | `CONSUMPTION_SHARES_CREATE`, `CONSUMPTION_SHARES_UPDATE` or `CONSUMPTION_SHARES_DELETE` respectively |
| Give up your share | Read | `CONSUMPTION_SHARES_DELETE` |
| Transfer ownership | Ownership | `CONSUMPTION_PRESETS_UPDATE` and `CONSUMPTION_SHARES_UPDATE` |

The web editor also uses `PRODUCTS_READ`, `LOCATIONS_READ` and `QUANTITY_UNITS_READ`
to load choices. See [Refills](prescription-refills.md#routes) for the permissions on
fills, orders and notices.

Both `POST` and `PUT` can create or update a share. If the operation changes an existing
share through `POST` or creates one through `PUT`, it needs both create and update
permissions. A successful `204` does not reveal whether the target exists. An unknown
username, an unknown user ID or the owner receives no share.

## Consumption events and mappings

Only the user who owns an [external consumption event](external-consumption.md) or
mapping can read or change it. A request for another user's event returns `404`.

| Task | Required permissions |
|---|---|
| Read events | `CONSUMPTION_EVENTS_READ` |
| Read mappings | `CONSUMPTION_MAPPINGS_READ` |
| Read capabilities | `CONSUMPTION_PRESETS_READ` |
| Report or resolve an event | `CONSUMPTION_PRESETS_READ` and `CONSUMPTION_EVENTS_UPDATE` |
| Delete an event | `CONSUMPTION_PRESETS_READ` and `CONSUMPTION_EVENTS_DELETE` |
| Save a mapping | `CONSUMPTION_PRESETS_READ` and `CONSUMPTION_MAPPINGS_UPDATE` |
| Delete a mapping | `CONSUMPTION_PRESETS_READ` and `CONSUMPTION_MAPPINGS_DELETE` |

Approving a unit also changes the mapping and needs `CONSUMPTION_MAPPINGS_UPDATE`.
Deleting a mapping that removes voided or dismissed events also needs
`CONSUMPTION_EVENTS_DELETE`. A preset target requires the right to record consumption
on that preset. Booking through the preset also needs `STOCK_CONSUME`. Linking an
event to another user's booking still requires `STOCK_EDIT`.
The resulting bookings are visible to anyone who can read the stock journal.

## Adding a product, unit or location

For the generic object API, grant the resource permission that matches the operation.
A client that only adds products through `POST /api/objects/products` can use
`PRODUCTS_CREATE` alone. To let it check for duplicates, add `PRODUCTS_READ`.
Use the same pattern for the other resources in the [permission reference](#permission-reference).

| Object | Read | Create | Change | Delete |
|---|---|---|---|---|
| Product | `PRODUCTS_READ` | `PRODUCTS_CREATE` | `PRODUCTS_UPDATE` | `PRODUCTS_DELETE` |
| Quantity unit | `QUANTITY_UNITS_READ` | `QUANTITY_UNITS_CREATE` | `QUANTITY_UNITS_UPDATE` | `QUANTITY_UNITS_DELETE` |
| Location | `LOCATIONS_READ` | `LOCATIONS_CREATE` | `LOCATIONS_UPDATE` | `LOCATIONS_DELETE` |

`MASTER_DATA_ADD` includes creation of products, barcodes, locations, quantity units,
product groups and stores. Its parent `MASTER_DATA_EDIT` also includes changing and
deleting those records, managing conversions and printing labels. A grant applies to
all records of its type, including those another person created.

### Barcode lookup

`GET /api/stock/barcodes/external-lookup/{barcode}` requires `PRODUCTS_READ`.
With `add=true`, it also requires `PRODUCTS_CREATE`. A read-only API key cannot
use this route. When the lookup creates a product, it can also attach a barcode,
store a picture under an unused name and set the purchase-to-stock conversion.

If the user's settings enable automatic shopping list updates, Victual also checks
`STOCK_ENTRIES_READ`, `SHOPPING_LIST_ITEMS_CREATE` and `SHOPPING_LIST_ITEMS_UPDATE`.
Without all three, it skips the list update and still creates the product.

### Limits of the web product form

Opening the new product form needs the [Products page reads](#domain-reads) and
`PRODUCT_BARCODES_READ`. Editing an existing product also loads conversions and
substitutions, so it needs `QUANTITY_UNIT_CONVERSIONS_READ` and
`PRODUCT_SUBSTITUTIONS_READ`. Each save checks its own permission. For example,
adding a barcode requires `PRODUCT_BARCODES_CREATE`, uploading a picture requires
`PRODUCT_PICTURES_CREATE` and saving userfield values requires `USERFIELD_VALUES_UPDATE`.

Merging products requires `PRODUCTS_MERGE` and `STOCK_ENTRIES_UPDATE`. A merge moves
stock, history and references to the retained product and deletes the other product.
You cannot undo it.

For a [medication mapping](external-consumption.md#mappings), use the stock unit when
possible. Adding a separate conversion requires `QUANTITY_UNIT_CONVERSIONS_CREATE`.
Check any default conversions that product creation supplied before approving the mapping.

## Shopping lists

Grant list and item access separately. For example, `SHOPPING_LIST_ITEMS_UPDATE` allows
checking off an item. Renaming the list requires `SHOPPING_LISTS_UPDATE`. The initial
Child role includes `SHOPPINGLIST_ITEMS_ADD`, which grants create and update for both
resources. It grants neither delete permission.

Adding a product through `POST /api/stock/shoppinglist/add-product` requires
`SHOPPING_LIST_ITEMS_CREATE`. Increasing an existing quantity also requires
`SHOPPING_LIST_ITEMS_UPDATE`. Thermal printing needs `SHOPPING_LISTS_PRINT` and
`SHOPPING_LIST_ITEMS_READ`.

## Permission reference

For the resources below, append `_READ`, `_CREATE`, `_UPDATE` or `_DELETE` to the
name to get the permission for that operation. For example, `TASKS_DELETE` lets
the Adult role delete tasks. `CHORES_DELETE` belongs to `MASTER_DATA_EDIT`, so
the Adult role alone cannot delete chores.

| Domain | Resource names |
|---|---|
| Products | `PRODUCTS`, `PRODUCT_BARCODES`, `PRODUCT_GROUPS`, `PRODUCT_SUBSTITUTIONS`, `PRODUCT_MINIMUM_STOCK`, `MQTT_PRODUCT_ENTITIES` |
| Locations, stores and units | `LOCATIONS`, `STORAGE_CLASSES`, `STORES`, `QUANTITY_UNITS`, `QUANTITY_UNIT_CONVERSIONS` |
| Shopping | `SHOPPING_LISTS`, `SHOPPING_LIST_ITEMS` |
| Recipes and meal plan | `RECIPES`, `RECIPE_INGREDIENTS`, `RECIPE_NESTINGS`, `MEAL_PLAN_ENTRIES`, `MEAL_PLAN_SECTIONS` |
| Household | `CHORES`, `TASKS`, `TASK_CATEGORIES`, `BATTERIES`, `EQUIPMENT` |
| Custom data | `USERFIELDS`, `USERENTITIES`, `USEROBJECTS` |
| Administration | `USER_ACCOUNTS`, `ROLES`, `LABEL_PRINTERS` |

Other actions have specific permissions.

| Action | Permission |
|---|---|
| Track or undo a chore | `CHORE_TRACK_EXECUTION` or `CHORE_UNDO_EXECUTION` |
| Assign or merge chores | `CHORES_ASSIGN` or `CHORES_MERGE` |
| Complete or reopen a task | `TASKS_MARK_COMPLETED` or `TASKS_UNDO_EXECUTION` |
| Record or undo a battery charge | `BATTERIES_TRACK_CHARGE_CYCLE` or `BATTERIES_UNDO_CHARGE_CYCLE` |
| Upload or delete a userfield file | `USERFILES_CREATE` or `USERFILES_DELETE`. Reading it requires access to every owning record. |
| Print, reprint, promote or cancel | See [Label printing](label-printing.md). |

For files under `productpictures`, `recipepictures`, `equipmentmanuals` and
`userpictures`, the corresponding prefixes are `PRODUCT_PICTURES`, `RECIPE_PICTURES`,
`EQUIPMENT_MANUALS` and `USER_PICTURES`. Each has separate `_READ`, `_CREATE` and
`_DELETE` permissions. Replacing a file needs both delete and create access.
Your own profile picture has separate self-service rules.

## Keycloak accounts {: #keycloak-accounts }

With [an OAuth issuer configured](../configuration.md#oauth-access-tokens), an access token acts as
the Victual user its Keycloak account is linked to. Nothing is linked by user name or email
address: each link is made on purpose, on the **Linked Keycloak accounts** page, which the user's
edit page links to. A user can have several links, and a Keycloak account can be linked to only
one user. Linking changes neither the password nor the permissions.

- **Your own account.** Needs `USERS_EDIT_SELF` and your current Victual password. Victual sends
  you to Keycloak, which asks you to sign in even if the browser is already signed in there, so
  that a shared browser does not link somebody else's account. The attempt expires after 10
  minutes.
- **Another user's account.** Needs `USER_ACCOUNTS_UPDATE` and the right to administer that user.
  Enter the ID that the Keycloak admin console shows on the user's details page. This also works
  while Keycloak is stopped. You cannot link your own account this way.

Unlinking takes effect with the next request a token makes. Unlinking your own account needs your
password too. If Victual does not hold your password, for example behind an authenticating reverse
proxy, another administrator has to link and unlink your account.

Unlinking also ends the browser sessions that signing in with the account opened, except the one you
make the change from.

## Signing in through Keycloak {: #keycloak-sign-in }

With `OAUTH_ISSUER` and
[`OAUTH_CLIENT_SECRET`](../configuration.md#oauth-access-tokens) set, the login page has a **Sign in
with Keycloak** button beside the password form. It logs in the user the Keycloak account is
[linked](#keycloak-accounts) to. An account without a link is refused: signing in never creates a
user. Every Victual password keeps working.

Logging out of such a session also signs the browser out of Keycloak. A session that a password opened
ends in Victual only.

If a user has to change their Victual password, signing in through Keycloak still works, and the
browser goes to the password form first.

### Requiring Keycloak {: #keycloak-required }

An administrator can limit password login under **Sign-in through Keycloak** in the settings menu. A
password then logs in only the administrator that the installation started with (the user with the
ID 1) and users who hold `ADMIN`. Everyone else is told to sign in with Keycloak.

- Users without a link cannot log in. The page lists enabled human users who have no link. If any of
  them would lose access, you have to confirm a second time. Link their accounts first. They cannot do
  it themselves once they are locked out.
- Sessions end. Turning it on logs out everyone who logged in with a password and may no longer
  use it.
- API keys keep working, and so do tokens. The setting is about the browser.
- At least one enabled administrator needs a usable password, or it cannot be turned on.

This is off until somebody turns it on, and an administrator can turn it off again at any time. It has
no effect while `OAUTH_ISSUER` or `OAUTH_CLIENT_SECRET` is empty, or while a reverse proxy
authenticates people. A database import turns it off.

**If Keycloak is down,** log in as an administrator with the Victual password. That login cannot be
turned off, so keep one such password somewhere safe. [Login
throttling](../configuration.md#authentication) applies to it as always.

## Connected apps {: #connected-apps }

**Connected apps** in the settings menu lists the apps that act for you, with the access each has
used so far and when it was last used. Everyone sees only their own. An app chooses its own name, so
look at the address below it too.

**Disconnect** ends the app's access with its next request, even while Keycloak is stopped. Your
other apps keep working, also when you signed in to them at the same time. If nobody else uses the
app, it is removed from Keycloak too. To use it again, clear the login that the app saved, for
example with `claude mcp logout victual`, and sign in again.

## Authentication audit {: #authentication-audit }

`GET /api/auth-audit` returns the history of authentication events, newest first. It requires
`AUTH_AUDIT_VIEW`, which everyone with `USERS_READ` also has, and no OAuth access token can read
it. These events are recorded, each with the address the request came from. Behind a reverse proxy,
that is the proxy's address.

| Event | Recorded when |
|---|---|
| `token_exchange_used` | An [access token](../configuration.md#oauth-access-tokens) is used for the first time: the user, the client and the token's identifier |
| `provider_login` | Somebody [signs in through Keycloak](#keycloak-sign-in): the user and the Keycloak account |
| `provider_login_refused` | The Keycloak sign-in was right and Victual refused it. `reason` is `not_linked` or `disabled` |
| `link`, `unlink` | A [Keycloak account](#keycloak-accounts) is linked or unlinked: the user, the Keycloak account and who did it. Deleting a user removes their links without an `unlink` row |

Victual's own database login can add and read these rows but not change or delete them.
`bin/victual-migrate` deletes them once they are older than `AUTH_AUDIT_RETENTION_DAYS`.
