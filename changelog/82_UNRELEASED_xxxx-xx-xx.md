> ⚠️ Authentication middleware was reorganized, review your `AUTH_CLASS` setting (see the default reference in `config-dist.php` as usual). `SessionAuthMiddleware` and `ApiKeyAuthMiddleware` no longer exist as classes - they were never valid `AUTH_CLASS` values, but a configuration naming one is now refused at startup rather than failing on the first request

> ⚠️ The LDAP authentication backend has been removed, along with the six `LDAP_*` settings. An LDAP directory reaches Victual through a reverse proxy that authenticates against it (`AUTH_CLASS = Victual\Middleware\Auth\ReverseProxyAuthMiddleware`), which is the same arrangement every other identity provider uses. An installation still set to `LdapAuthMiddleware` refuses to start, with a message saying so

> ⚠️ `DEFAULT_PERMISSIONS` now defaults to an empty list instead of `['ADMIN']`. New accounts, including those created by a reverse proxy, receive `USERFIELDS_READ` and `USERENTITIES_READ` to read definitions. Configure extra permissions or roles as needed

> ⚠️ Changing your own password now requires your current password

> ⚠️ API keys are now stored as a SHA-256 hash. Your existing keys keep working unchanged - only what is on disk changes - but the manage-keys page can no longer show you a key you already have. It shows the last four characters instead, and a newly created key is displayed once, with its description, on the page that creates it. Copy it then; nothing can produce it again

> ⚠️ A regular API key created from the manage-keys page now expires after `API_KEY_MAX_LIFETIME_DAYS` days (default 365) instead of practically never. Your existing keys are unaffected - only newly created ones get the new default. The page also gained a "Rotate" action per key: it creates a replacement with the same description and does not touch the key being replaced, so both work until you delete the old one yourself. The calendar sharing link and the label printer worker/verifier/renderer credentials are unaffected - they keep their own expiry and rotation

> ⚠️ `/logout` and `/manageapikeys/new` are `POST` routes now, not `GET`. As `GET`s they fired from any page that could get a browser to load a URL - the second one creating an API key with a description of the requester's choosing. The links in the interface were updated; a bookmark or a script calling either as a `GET` gets a `405`

> ⚠️ Failed logins against one username are now rate limited (`LOGIN_THROTTLE_MAX_ATTEMPTS`, default 10, inside `LOGIN_THROTTLE_WINDOW_MINUTES`, default 15). While the limit is reached, even the correct password is refused, and the refusal looks exactly like a wrong one. There is deliberately no per-address limit: behind a reverse proxy every request arrives from the proxy, so one here would lock out the whole installation rather than one client - rate limit a misbehaving address at your proxy instead

> ⚠️ An installation still using the seeded `admin`/`admin` password is sent to the password change form on every page until it is changed

> ⚠️ The API no longer sends `Access-Control-Allow-Origin: *`. Cross-origin browser access is now off unless the new `CORS_ALLOWED_ORIGINS` setting lists the origins that may use it

> ⚠️ Several API failure paths now answer a different status code - `403` for a permission failure, `404` for a missing object on `PUT`/`DELETE`, `400` where a `500` or a `404` was returned for a malformed request. Every changed code is on a failure path and no successful response changed shape; see the API section below for the full list

> ❗ Migration 0304 records which booking each unit of stock came from and fills that record from your existing history. Undo now finds a booking's units by what it booked rather than by which stock entry they are on, so it accepts several undos it used to refuse (for example the earlier of two merged purchases) and still refuses one whose units a later booking used. Purchases whose units were merged and then consumed or edited before this release cannot be told apart and can no longer be undone. See the operator manual, "Updating and migrations", for what the migration checks and how to recover

> 💡 Merging duplicate stock entries (`bin/victual-compact-stock`) is not scheduled by the shipped deployment and this release does not add a schedule; entries are merged only when you run the command. The command no longer rewrites stock entry ids in the journal, and its database role needs the grant list in the command's header

> ⚠️ The old "tare weight handling" product setting no longer does anything: `enable_tare_weight_handling` and `tare_weight` stay on `/objects/products` at their current values, but it can no longer be newly enabled (`PUT`/`POST` answers `400`), and its purchase/consume/inventory arithmetic is gone - the amount you enter for such a product is now the net amount, not a gross scale reading with the container weight subtracted automatically. Weigh an opened container by recording a measurement on the stock entry when you open it, or when you re-measure it later

> Before upgrading, run `deploy/postgres/roles.sql` again as a PostgreSQL superuser. The migration command now requires a tenth role, the `mqtt_publisher` login, even when MQTT is disabled. Keep the existing role names and passwords. With MQTT disabled, the new login needs no password. See [Upgrading from nine database roles](../docs/manual/operator/updating-migrations.md#before-upgrading-from-nine-database-roles).

> If MQTT is enabled, [configure the publisher database login](../docs/manual/operator/home-assistant-mqtt.md#configure-the-publisher-database-login) before upgrading. Set `MQTT_PUBLISHER_PASSWORD` when you run `roles.sql`. Supply the same password to the state Job and the app container through the dedicated Secret. Set `mqtt.databaseHost` to a direct PostgreSQL host or a session pool. A transaction pool cannot keep the publication lock between transactions.

> ⚠️ Victual now refuses to serve unless it is logged in to PostgreSQL as its application role (`victual_app`, or the name set with `DB_ROLE_PREFIX` or `DB_ROLE_APP`), and never as a superuser or a role with `BYPASSRLS`. `bin/victual-migrate` and `bin/victual-db-import` need the migrating role (`victual_migrate`). The default of `DB_USER` is now `victual_app`. Run `deploy/postgres/roles.sql` and change the logins before upgrading. See the operator manual, "Updating and migrations"

> ⚠️ The setting `MIGRATE_ON_ROOT_REQUEST` has been removed: the application role may not change the schema. Run `bin/victual-migrate` before starting the application

> ⚠️ With `DISABLE_AUTH`, or in an embedded, demo or development mode, requests that change something are refused when the default user is disabled

> 💡 `bin/victual-maintenance` is new and should run once a day with the application's login. The Helm chart and `deploy/k3s` schedule it

### New Feature: xxxx

- xxx

### Manual consumption retries

- Reusing a manual consumption request id with a different recipe, location or submitted time now returns `409 request_id_conflict` without changing stock ([#761](https://github.com/datagen24/victual/issues/761)). Identical retries still return the original event. Older events without an input fingerprint return `409 request_id_unverifiable`; inspect the recorded event before making another booking
### Consumption event fixes

- Fixed JSON-body deletion reasons being ignored on real HTTP requests when the input stream has no reported size ([#760](https://github.com/datagen24/victual/issues/760)). Query parameters still take precedence; clearing or archiving source history leaves stock unchanged

### Consumption event allocation lines

- Clarified that event lines represent stock-log allocations, so one product can appear on several lines after a correction ([#763](https://github.com/datagen24/victual/issues/763)). Clients sum amounts by product and location. The response shape and stock booking behavior are unchanged

### Consumption refills

- Added refill tracking for private consumption recipes (migration 0307, [ADR-0042](../docs/adr/0042-refill-dates-are-calendar-dates-derived-from-recorded-fills.md)). A person records each fill with its date and, optionally, the days it supplies, sets one rule per recipe (`days_before_end`, `fixed_interval` or `fraction_elapsed`) or enters a reorder date, and records an order and its receipt. Victual derives a reorder date, a warning date and a status (`ok`, `approaching`, `due`, `ordered`, `unknown`) from those facts. It does not read stock to decide when a refill is needed
- Added `GET /api/consumption/recipes/{recipeId}/refill` and its write routes (settings, fills, void, orders, receive, cancel), `GET /api/refills`, `GET /api/refills/notices` and `POST /api/refills/notices/ack`. All operations require `CONSUMPTION_PRESETS_READ`. The [refill routes](../docs/manual/operator/prescription-refills.md#routes) check `CONSUMPTION_REFILLS_READ`, `CONSUMPTION_REFILLS_CREATE` or `CONSUMPTION_REFILLS_UPDATE` as well as the caller’s rights on the preset. Receiving an order requires both create and update. A recipe the caller cannot read answers `404`. Dates are calendar dates, and every read takes an optional `as_of` date and reports `as_of_source`
- Notices are raised for `approaching` and `due` only while no order is open. Acknowledging one is stored per user, and a corrected reorder date raises a new notice. Victual does not send anything; a client polls the notices route. The capability list of `GET /api/consumption/capabilities` gains `refill` and `refill_notices`
- Added the user setting `refill_warning_lead_days` (0 to 60, default 7) and the page `/consumptionrefills`

### Stock

- Added measuring the contents of an opened container: opening a single unit can now record how much of it remains (net, or gross with a tare weight), in any quantity unit that converts to the product's stock unit; re-measure it later from the same control. The stock entry list shows what was last measured and when
- The product picker now searches product names accent insensitive
- Optimized the location input on the transfer page: The selected "From Location" is now automatically hidden in the "To Location" dropdown
- Fixed that the product picker workflow dialog was not displayed when the entered value contained double quotes
- Fixed that changing the location on the purchase page re-initialized the due date based on product defaults (if any)
- Fixed that when undoing a product consume or transfer transaction, the store of the corresponding stock entry wasn't restored
  - This will only apply to new consume / transfer transactions, not when undoing transactions made before using this release
- Fixed that the status filter on the master data products page always displayed "All" after selection (only affected Chrome/Edge)
- Fixed that the "This means _n QU_ will be removed/added from stock"-hint on the inventory page wasn't updated when changing the quantity unit only
- Fixed that the product open button on the stock overview page wasn't disabled after opening the last unit
- Fixed that when changing a product name to one that already exists, no corresponding error message was shown on the product edit page
- Merging two products is now refused with `400` when a row of the removed product that carries its own quantity unit (a consumption recipe line or mapping, a recipe ingredient that only checks a single unit, a barcode amount) or one of its sub products would convert to a different stock amount through the kept product's conversions. Nothing is changed when it refuses
- Fixed that merging two products multiplied the amount of a recipe ingredient that only checks a single unit by the unit conversion, although that amount is in the ingredient's own unit

### Shopping list

- Fixed that the shopping list setting (top right corner settings menu) "Round up quantity amounts to the nearest whole number" wasn't applied to shopping list item amounts where a quantity unit conversion was involved
- Fixed that printing the shopping list with "Group by product group" enabled created duplicated product group headlines in some cases
- Fixed that the total value at the top of the shopping list page wasn't updated after removing a shopping list item

### Recipes

- Fixed that the ingredient list showed fixed "Calories" instead of the configured `ENERGY_UNIT`

### Meal plan

- Fixed that "add recipe"-dropdown wasn't sorted alphabetically

### Chores

- Fixed that when tracking a chore via the context/more menu on the chores overview page, the chore name was missing in the confirmation popup
- A chore's "consume product on execution" flag is now restricted to 0 or 1 by the database, so the generic `POST`/`PUT /api/objects/chores` refuses any other value (migration 0312). Upgrading refuses, and changes nothing, while a chore holds another value; a legacy import refuses a source chore that holds one

### Calendar

- xxx

### Tasks

- Added a table filter for "Assigned to"

### Batteries

- xxx

### Equipment

- xxx

### Userfields

- Fixed that Userfields of type "Select list (a single item can be selected)" changed by keyboard only were not saved
- The shopping list page no longer shows product and product group userfield columns, values or file names to a user who can view the shopping list but not stock (part of [#905](https://github.com/datagen24/victual/issues/905)). A user who can view both sees the page as before

### General

- Upgrading an installation from before database migration 0292 is much faster. That migration recomputed every product's average price, which took over an hour on a few years of purchases; a later migration already rebuilds the same prices, so 0292 no longer does. Installations already past 0292 are unaffected
- The stock overview and stock entries pages load several times faster once `deploy/postgres/roles.sql` has been run again: it now turns PostgreSQL's JIT compilation off for the two database logins. PostgreSQL spent most of those requests compiling queries that run in milliseconds. See the operator manual, "Updating and migrations"
- Queries behind the stock, recipe and report pages and `GET /api/stock` are sent to the database once. Each of them used to run twice per request
- Fixed accent insensitive searching using the general table search field was broken
- Fixed that it wasn't possible to log in using passwords containing special escape sequences (e.g. `<<`)
- Fixed that the initially created location and quantity units weren't localized (only applies to new installations)
- Importing a legacy database now refuses, before anything is changed, a quantity unit conversion whose factor is not a positive, finite number (zero, negative, infinite or not numeric), listing the rows instead of failing partway with a database error; `--force` does not bypass this check

### API

- Fixed that the endpoints `POST /stock/shoppinglist/add-product` and `POST /stock/shoppinglist/remove-product` truncated decimal product amounts
- An unauthenticated API request is now answered with the usual `{ "error_message": ... }` body and `Content-Type: application/json` instead of a bodyless, untyped `401`
- A CORS preflight (`OPTIONS`) on an API route is now answered `204` instead of `401`, and carries the CORS headers when the request's `Origin` is listed in `CORS_ALLOWED_ORIGINS`
- Cross-origin responses no longer carry `Access-Control-Allow-Origin: *`. Set `CORS_ALLOWED_ORIGINS` to the exact origins that may call the API from a browser; the default is empty, which sends no CORS headers at all
- An unmatched `/api/...` path is now answered `404` instead of an empty `200`
- `POST /stock/products/{productId}/consume` and its by-barcode variant now answer `400` for a `location_id` that is not an integer or names no active location. The value used to be dropped, so the consumption came from any location. `null` and `""` still mean no location
- A state-changing API request authenticated by a session cookie (rather than by an API key) is refused `403` unless its `Origin` - or, when there is none, its `Referer` - is this site. An opaque `Origin: null`, as a sandboxed frame sends, is refused like any other. Requests carrying an API key are unaffected, and so are requests carrying neither header
- A permission failure is now always answered `403`. It was a `400` on `POST /chores/{id}/execute`, `POST /chores/executions/{id}/undo` and `GET /print/shoppinglist/thermal`, where the check happened to run inside the error handling rather than before it
- `POST /stock/products/{productIdToKeep}/merge/{productIdToRemove}` requires `STOCK_ENTRIES_UPDATE` and `PRODUCTS_MERGE`. The old `STOCK_EDIT` check let the seeded Adult role delete a product by merging it. Missing either permission now returns `403` before anything changes. The products page disables Merge for these accounts
- Stock booking routes check `STOCK_ENTRIES_READ` and the action permission before booking. This includes purchasing, consuming, transferring, opening and counting stock, editing and measuring entries and weighing locations. Without the receipt read, a booking used to commit and then return `403`. Now it returns `403` without changing stock. The barcode routes check both permissions before looking up the barcode
- `POST /chores/executions/calculate-next-assignments` now requires `CHORES_ASSIGN`. It had no permission check at all, so any authenticated key could rewrite every chore's next assignment
- `PUT` and `DELETE` on an object that does not exist are now answered `404` instead of `400`, which is what `GET` of the same object already answered
- `POST`, `PUT` and `DELETE` on `/objects/userfields` and `/objects/userentities` check the corresponding create, update or delete permission. For example, creating a field requires `USERFIELDS_CREATE`
- The generic `POST /objects/{entity}` and `PUT /objects/{entity}/{objectId}` no longer write `id` or `row_created_timestamp` from the request body. Those keys are ignored rather than refused, so a client that reads an object, changes a field and sends the whole thing back is unaffected
- `POST /objects/{entity}` with a body that sets no column of the entity is now answered `400`. It used to answer `200` with a `created_object_id` that identified nothing, because no row was ever inserted
- `GET /files/{group}/{fileName}` now answers `400` for an invalid file group or file name. Every failure used to be answered `404`, so "you asked wrongly" and "it is not here" were the same answer; a file that does not exist is still `404`
- `GET /files/userfiles/{fileName}` is no longer open to every authenticated caller. A file attached to a record through a file or image user field is now readable only by a caller who holds the read permission of every record that references it (for example `PRODUCTS_READ` for a product, `BATTERIES_READ` for a battery and `USEROBJECTS_READ` for a custom object), and a file that no record references, or whose record has been deleted, only by `ADMIN`. Files on user field and user entity definitions are `ADMIN` only, and files on API keys are not readable at all. A refused caller gets the same `403` whether or not the file exists, and `force_serve_as=picture` no longer creates a resized copy for them. Users can still read files attached to their own profile. Uploading a userfield file requires `USERFILES_CREATE` and deleting one requires `USERFILES_DELETE`
- Nine list endpoints no longer document a `500` response, because they no longer return one - an invalid filter or sort parameter has been a `400` since the previous release. The nine are `GET` `/objects/{entity}`, `/users`, `/stock/products/{productId}/locations`, `/stock/products/{productId}/entries`, `/stock/locations/{locationId}/entries`, `/recipes/fulfillment`, `/chores`, `/batteries` and `/tasks`. Clients that read `error_details` off those responses will no longer find it
- `GET /user/capabilities` also answers `user_permissions`: every permission the user holds. It equals `permissions` for an API key or a session
- The API can accept OAuth access tokens from a configured issuer (`OAUTH_ISSUER`, off by default)
- Apps such as Claude Code can register themselves for OAuth access at the new public address `/oauth/register`, at most 10 an hour and 32 at a time. This needs the new settings `OAUTH_ASSERTION_FILE` and `OAUTH_REGISTRATION_KEY` and an option on the Keycloak server; the Helm chart sets the first
- The new page "Connected apps", also available as `GET /user/connected-apps` and `POST /user/connected-apps/{grantId}/revoke`, lists the apps that act for you and disconnects them
- The MCP sidecar can accept OAuth access tokens too, beside API keys. A connection starts read-only and asks for more access when a tool needs it. The Helm chart sets this up when `OAUTH_ISSUER` is set and the sidecar has a public address
- Reading by an app needs one of two scopes: `victual:read.base` for household data, and `victual:read.medications` for medication records. An app that needs the medication records asks for them on a consent screen of their own. `victual:read.all` is both
- With `OAUTH_ISSUER` set, users can link and unlink their Keycloak account on a new page, reached from their user page, and administrators can do it for others. Linking your own account needs the new setting `OAUTH_CLIENT_SECRET`
- With `OAUTH_ISSUER` and `OAUTH_CLIENT_SECRET` set, the login page offers signing in with Keycloak beside the password form, for users with a linked account (migration 0331). Logging out of such a session signs the browser out of Keycloak too
- Administrators can require Keycloak on a new settings page or with `PUT /oauth/login-requirement`. A Victual password then logs in only administrators, which keeps the installation reachable while Keycloak is down. It is off by default, and it names the users who would lose access before it takes effect
- A second Helm chart, `deploy/helm/keycloak`, runs Keycloak beside Victual for an installation that has none. Its container image is published for amd64 and arm64
- Every container image now has the licence texts of what it contains in `/share/licenses`, and the new image `victual-sources` has the matching source. The licence label of the images now names all their main licences, not only `MIT`
- Fixed that the container images did not start on containerd 2.2.0, with the error `openat etc/passwd: path escapes from parent`
- New `GET /auth-audit` lists authentication events, which today are the first use of each OAuth access token, each sign-in through Keycloak and each change to a linked Keycloak account. It needs the new permission `AUTH_AUDIT_VIEW`, which everyone with `USERS_READ` has. Rows are kept for `AUTH_AUDIT_RETENTION_DAYS` (default 365)
- The OpenAPI specification now documents the `401`, `403` and `404` responses that the API actually returns
- The OpenAPI specification now states the string forms that stock amount, price and measurement fields already accepted (such as `"2.5"`, `"1e3"` or `" 2"`) and how `recipe_id`, `stock_label_type`, `permission_id` and the shopping list `product_id` read strings. No request is handled differently
- The OpenAPI specification no longer declares a `403` response on `POST /labels/pair`, `/labels/credentials/rotate`, `/labels/register` and `/labels/jobs/claim`. None of them has ever answered one: a worker route answers `401` for anything but a worker credential, and pairing is public. A client generated from the previous document carries a handler for a status the server never sends; regenerating removes it
- The OpenAPI specification no longer declares `track_count` on `ChoreDetailsResponse`. `GET /chores/{choreId}` has only ever sent `tracked_count`, so the declared key was always absent and a generated client exposed a field that was never filled. The response itself is unchanged ([#922](https://github.com/datagen24/victual/issues/922))
- The OpenAPI specification now describes the `422` body of 19 label operations (the revised, reprint, cancel and promote operations, and the template, asset, render status, preview image and renderer credential routes) as the `{field, code, error_message}` refusal the server sends. They were typed only as `object`

### Users and permissions

- Migration 0308 added `MASTER_DATA_ADD` under `MASTER_DATA_EDIT` ([ADR-0043](../docs/adr/0043-creating-shared-master-data-is-a-right-below-master-data-edit.md)). Migration 0320 added individual permissions under the existing bundles. Assign `PRODUCTS_CREATE` to allow product creation alone or `MASTER_DATA_ADD` to include barcodes, locations, units, groups and stores. See [Roles and permissions](../docs/manual/operator/roles-permissions.md)
- The new `HOUSEHOLD_MANAGER` role starts with the Adult grants plus `MASTER_DATA_EDIT`. This includes changing shared master data and printing labels. The individual label permissions include `LABELS_PRINT`, `LABEL_JOBS_REPRINT`, `LABEL_JOBS_CANCEL` and `LABEL_ARTIFACTS_PROMOTE`
- Shopping lists and their items have separate permissions. For example, `SHOPPING_LISTS_UPDATE` allows renaming lists and `SHOPPING_LIST_ITEMS_UPDATE` allows checking off items
- `GET /api/stock/barcodes/external-lookup/{barcode}` needs `PRODUCTS_READ`. With `add=true` it also needs `PRODUCTS_CREATE`. If a picture of the same name exists, Victual keeps the original and creates the product without a picture
- `GET /api/stock/barcodes/external-lookup/{barcode}` now answers `400` when a barcode source returns an infinite or not-a-number value in any field, or a `name` that is not a text string, and writes nothing. It used to store the product and then answer `500`. The message names the field, for example `Plugin output contains a non-finite number at extra.calories`. A product named `0` is no longer refused as empty ([#844](https://github.com/datagen24/victual/issues/844))
- `GET /api/stock/barcodes/external-lookup/{barcode}` now answers `400` when a barcode source's `__qu_factor_purchase_to_stock`, or the inverse stored with it, is not a normal number (below about `2.2e-308` or above about `4.5e307`). A factor near `5e-324` used to fail in the database with a generic error, and one near `1.8e308` stored a subnormal inverse ([#890](https://github.com/datagen24/victual/issues/890))
- Creating a product can add missing products to the shopping list when the user's settings enable it and the caller holds `STOCK_ENTRIES_READ`, `SHOPPING_LIST_ITEMS_CREATE` and `SHOPPING_LIST_ITEMS_UPDATE`. Without these permissions, Victual still creates the product
- The Adult role can create and edit chores and tasks. It also inherits `TASKS_DELETE` from `TASKS`. Deleting and merging chores require `CHORES_DELETE` and `CHORES_MERGE` respectively, both under `MASTER_DATA_EDIT`
- Changing another account requires `USER_ACCOUNTS_UPDATE` and every permission that account holds. An account with the old `USERS_EDIT` grant alone could previously reset an administrator's password. Deleting an account or changing its grants also requires all of the target's permissions and the corresponding action permission
- Changing your own password requires the current one (body field `current_password` or `current_password_base64`; the user form asks for it)
- Creating a user is now bounded by what the creator holds: `POST /api/users` is refused with `403` when `DEFAULT_PERMISSIONS` would confer something the creator does not have
- `DEFAULT_PERMISSIONS` defaults to empty instead of `['ADMIN']`
- The permission assignment endpoints now refuse a `permission_id` that names no permission, instead of storing a row that grants nothing
- `GET /api/users/{userId}/permissions` requires `USER_PERMISSIONS_READ`, `PERMISSIONS_READ`, `USER_ROLES_READ`, `ROLES_READ` and `ROLE_PERMISSIONS_READ`. Changing direct grants requires `USER_PERMISSIONS_UPDATE` and assigning roles requires `USER_ROLES_UPDATE`
- `POST /api/users` with an incomplete body is answered `400` naming the missing field, where it used to be a `500` carrying PHP's own type error
- Prices are a permission now, not just an instance-wide setting. `STOCK_PRICES_VIEW` sits under `STOCK_PURCHASE`, so anyone who records purchases still sees what things cost and nothing changes for an account holding `STOCK` or `ADMIN`. The seeded Child and Guest roles hold neither, so they no longer see prices anywhere - and neither does an account whose only stock grant is `STOCK_VIEW`, which could read every price before
- A field you may not see is now *absent* from an API response rather than `null`. That distinction is deliberate: `stock_log.price` is legitimately `null` for a consumption, and "there was no price" has to stay tellable from "you may not see it". The fields are `price` on `stock`, `stock_log` and `stock_next_use`, `value` on `stock_current`, `last_price` on `product_barcodes` and `product_barcodes_view`, `costs`, `costs_per_serving` and `prices_incomplete` on `recipes_resolved`, `costs` on `recipes_pos_resolved`, `price` on `products_average_price` and `products_last_purchased`, the three price columns of `uihelper_stock_current_overview`, the three of `uihelper_shopping_list`, and `last_price`, `avg_price`, `oldest_price`, `current_price` and `stock_value` on `GET /stock/products/{productId}`
- Naming a field you may not see in `query[]` or `order` is answered `400` rather than applied, so a price cannot be found by filtering or sorting on it either. The message distinguishes "no such field" from "you may not use this one"; both are `400`, since a distinct status would itself confirm the field exists
- `GET /stock/products/{productId}/price-history` and the `/stockreports/spendings` page answer `403` without `STOCK_PRICES_VIEW`. Both are entirely prices, so they refuse rather than return an empty shape
- The pages that show prices - stock overview, stock entries, the shopping list, recipes, the meal plan, the product card and the product form's barcode table - omit them for a caller who may not see them, rather than hiding them with CSS. There is nothing in the page source to read

### Authentication

- The LDAP backend was removed - see the note at the top
- Regular and MCP keys can carry selected permissions. Start with a preset or copy a role and review the permissions in the searchable tree. Rotation copies the selection. Changing it revokes the old key immediately. Existing keys keep their access.
- `GET /api/user/capabilities` reports `scoped`. For a key, both permission lists show only its effective grants. The MCP sidecar uses these grants to list tools.
- API keys are stored hashed - see the note at the top
- A user can be disabled on their edit page, or with `POST /api/users/{userId}/disable` and `/enable`. A disabled user is refused on the next request, whether they use a password, a session, an API key, the calendar link, a label worker or an authenticating proxy. Their sessions end. Their records, permissions and API keys stay, and the keys work again once the user is enabled. It needs `USER_ACCOUNTS_UPDATE`, which `USERS_EDIT` includes, and every permission the user holds, and the last enabled administrator with a usable local password cannot be disabled (migration 0323, [ADR-0067](../docs/adr/0067-victual-signs-people-in-through-keycloak-and-links-accounts-explicitly.md))
- Session keys are now stored as a SHA-256 hash, as API keys are. The upgrade hashes the existing rows in place, so nobody is logged out: the browser keeps its cookie, and only what is on disk changes. A copy of the sessions table - a backup, a dump, a replica - no longer holds usable sessions. Going back to an earlier version after this upgrade logs everyone out, because the older code looks sessions up by the raw key
- A regular API key now expires and can be rotated - see the note at the top
- An API key's "last used" time is recorded once a day rather than on every request. A read-only call used to issue a database write every time it was made
- The calendar iCal sharing link works again. The URL the sharing dialog produces answered `401`, because the code path that accepts its `secret` parameter could never be reached
- Each user now gets their own calendar sharing link. There used to be one for the whole installation, created by whoever opened the dialog first and authenticating as them
- An API key is no longer accepted in a `VICTUAL-API-KEY` query parameter. It lands in access logs, browser history and `Referer` headers; send it as the header. The calendar `secret` parameter is unaffected
- Logging out now expires the session cookie as well as deleting the session
- Expired sessions are deleted on login. The table was never pruned
- A login for a username that does not exist now takes the same time as one for a username that does

### Login

- Failed logins are rate limited per username - see the note at the top. The count lives in the database rather than in the process, so it survives a restart, and a successful login clears only its own username's failures
- Fixed that a login request with an empty, unparseable or XML body, with a username or password that is not a string, or with a username that is not valid UTF-8, was answered with a server error (`500`). It is now a failed login like any other
- An account still using the seeded `admin`/`admin` password is redirected to its own password change form from every page until the password is changed. The API is not gated, because that form saves through it

### Server errors and logging

- Uncaught exceptions are now written to `stderr` as one line each, carrying the request method and path, the response status, the exception class and - when error details are enabled - the file, line and stack trace. In production nothing was recorded anywhere before this
- A `4xx` that is neither "not found" nor "not allowed" - a `405`, say - now renders its own page with its own status, instead of the "a server error occured" page with a `500`
- The server error page no longer shows the exception message, file, line, stack trace and system info to everyone. That block is now shown in `dev` mode only, and every value in it is HTML escaped
- Every response now carries an `X-Request-Id` header. The error line in Victual's log has the same identifier, and so does the `application_name` of each database transaction the request opens
- An administrator can trace what the database did for a request, in the PostgreSQL server log. It is off by default: set `DB_TRACE`, and read [Request tracing](../docs/manual/operator/request-tracing.md) first ([ADR-0062](../docs/adr/0062-database-logic-is-traced-per-request-behind-an-operator-switch.md))
