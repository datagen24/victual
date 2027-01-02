# Configuration

Every setting below is declared with `Setting('NAME', default)` in `config-dist.php`, which
is also where the comment for each one lives if this reference is too terse. Copy that file
to `data/config.php` and override what you need there — an unset setting falls back to the
default shown here.

Three ways to set a value, checked in this order:

1. A `<SettingName>.txt` file in `<data path>/settingoverrides`, containing the value.
2. A `VICTUAL_<SettingName>` environment variable.
3. The default in `config.php` (or `config-dist.php` if you have not overridden it).

This is how the Nix-built container images are configured: they carry no `config.php` at
all, and set `VICTUAL_DB_*`, `VICTUAL_FILE_STORAGE` and the rest as environment variables
from a ConfigMap and Secret — see [Deployment](../../deploy/README.md).
`VICTUAL_DATAPATH` moves the data directory itself, before any of the above is read.

Settings are validated at startup by `ConfigurationValidator`; an invalid value refuses
to serve rather than failing on first use. Validation starts with `MODE`, then `AUTH_CLASS`,
then the database settings. The sections below group settings by purpose. Where a
setting's allowed values or cross-setting requirements matter, they are noted below.

## Application mode {: #application-mode }

| Setting | Default | Notes |
|---|---|---|
| `MODE` | `production` | One of `production`, `dev`, `demo`, `prerelease`. Anything but `production` runs in demo mode: authentication is disabled, and demo data is generated on the first request to `/` during schema migration (add `?nodemodata` to skip that). |

## Database {: #database }

| Setting | Default | Notes |
|---|---|---|
| `DB_DRIVER` | `pgsql` | The only accepted value. A `config.php` still naming `sqlite` is refused at startup with the exact `bin/victual-db-import` command that moves the database across. |
| `DB_HOST` | `localhost` | Required when `DB_DRIVER` is `pgsql`. |
| `DB_PORT` | `5432` | |
| `DB_NAME` | `victual` | Required. |
| `DB_USER` | `victual_app` | Required. The application's login, or for `bin/victual-migrate` and `bin/victual-db-import` the migrating one (`victual_migrate`). |
| `DB_PASSWORD` | *(empty)* | |
| `DB_SSLMODE` | *(empty)* | One of `disable`, `allow`, `prefer`, `require`, `verify-ca`, `verify-full`, or empty for libpq's own default. |
| `DB_ROLE_PREFIX` | `victual_` | The start of the names of the ten database roles, e.g. `victual_app`. [`roles.sql`](../../deploy/postgres/roles.sql) creates the roles; give it the same value with `-v role_prefix=`. Change it when something else on the PostgreSQL server already uses these names. |
| `DB_ROLE_MIGRATE`, `DB_ROLE_APP`, `DB_ROLE_MQTT_PUBLISHER`, `DB_ROLE_AUTH_OWNER`, `DB_ROLE_ACCESS_OWNER`, `DB_ROLE_STOCK_OWNER`, `DB_ROLE_HOUSEHOLD_OWNER`, `DB_ROLE_CATALOG_OWNER`, `DB_ROLE_LABELS_OWNER`, `DB_ROLE_EVENTS_OWNER` | *(empty)* | The name of one role that does not follow the prefix. Empty means the prefix and the purpose, e.g. `victual_stock_owner`. |
| `DB_TRACE` | `off` | Which requests write a trace to the PostgreSQL server log: `off`, `request` or `all`. Read [Request tracing](operator/request-tracing.md) first, because a trace holds household data. |

The role settings name the roles and do not choose the login: that is `DB_USER`. Each command and
the application compare the two, and stop when they differ. The application answers 503 unless it
is logged in as the role for `app`, and `bin/victual-migrate` stops unless it is logged in as the
role for `migrate`. The application also refuses a login that is a superuser or has `BYPASSRLS`. No
setting turns this off.

## View cache {: #view-cache }

| Setting | Default | Notes |
|---|---|---|
| `VIEWCACHE_PATH` | `<data path>/viewcache` | Where compiled Blade templates, the route cache and the HTML sanitizer's definition cache go. Everything under this path is derived from the source tree and can be deleted and rebuilt at any time. |

A container image points `VIEWCACHE_PATH` at an image-local path baked at build time with
`bin/victual-warm-cache` and mounted read-only, so the data directory is the only writable
path left.

## File storage {: #file-storage }

Where uploaded files — product, recipe and user pictures, user files and equipment
manuals — are kept.

| Setting | Default | Notes |
|---|---|---|
| `FILE_STORAGE` | `filesystem` | `filesystem` puts files below `<data path>/storage`, one folder per group. `database` stores them as `BYTEA` rows instead, so the application directory needs no persistent volume and one `pg_dump` captures a file and the row pointing at it together. Requires `DB_DRIVER` `pgsql`, and is refused in `demo`/`prerelease` mode (those instances share a storage path by suffix, and the files table has no column for it). |
| `FILE_STORAGE_MAX_SIZE_MB` | `64` | The largest upload accepted, for either backend. The value actually enforced is the smallest of this setting, PHP's `upload_max_filesize` and `post_max_size` — raise those `php.ini` directives too if you raise this. `GET /api/system/config` reports the effective value, not this one, and the migrate step's log says when a `php.ini` directive is the one that binds. |

Switching `FILE_STORAGE` does **not** move existing files: run
`php bin/victual-files-import` once, then `php bin/victual-files-import --verify` before
removing the old storage directory.

## Database migrations {: #database-migrations }

No setting lets a request migrate the database: the application's login may not change the schema.
Run [`bin/victual-migrate`](operator/updating-migrations.md#running-a-migration) as the migrating
login before starting the application. An application that finds the schema out of date refuses to
serve rather than guessing.

`MIGRATE_ON_ROOT_REQUEST` was removed. A value left in `config.php` or the environment is ignored.

## Localization and display {: #localization-and-display }

| Setting | Default | Notes |
|---|---|---|
| `DEFAULT_LOCALE` | `en` | A folder name under `/localization` (e.g. `de`). Used when neither the browser's preferred locale nor the signed-in user's own setting apply. |
| `CALENDAR_FIRST_DAY_OF_WEEK` | *(empty)* | `0` (Sunday) through `6` (Saturday); empty uses the locale default. |
| `CALENDAR_SHOW_WEEK_OF_YEAR` | `true` | Shows week numbers on calendar views. |
| `CALENDAR_UID_DOMAIN` | `victual` | The part after `@` in every export UID (`{type}-{id}@{domain}`). Set an installation-specific hostname (in punycode, if internationalized) when several installations' feeds reach one calendar client. Characters outside letters, digits, `.` and `-` become `-`; a result with no letters or digits falls back to `victual`. Changing it assigns every event a new UID; subscribed clients replace all events once. |
| `MEAL_PLAN_FIRST_DAY_OF_WEEK` | *(empty)* | Same 0–6 scale as above, plus `-1` to start the meal plan week dynamically on "today". Empty follows `CALENDAR_FIRST_DAY_OF_WEEK`. |
| `CURRENCY` | `USD` | An ISO 4217 three-letter code, used only to format money values — Victual does not convert between currencies. |
| `ENERGY_UNIT` | `kcal` | A display label only (e.g. `kcal` or `kJ`); nothing converts between energy units either. |
| `COUNTRY` | *(empty)* | The country the household shops in, as an ISO 3166-1 alpha-2 code such as `US` or `GB` (not `UK`), in either letter case. Startup refuses an unassigned code. Empty changes nothing. No feature reads it yet; later releases choose country-dependent defaults from it. `GET /api/system/config` reports it in upper case. |

## URLs {: #urls }

| Setting | Default | Notes |
|---|---|---|
| `BASE_PATH` | *(empty)* | The part of the URL after the document root when Victual runs in a subdirectory. With URL rewriting, e.g. `/victual` for `https://example.com/victual`; without it, the path including `index.php`. |
| `BASE_URL` | `/` | The base URL of the installation — `/` at the root of a (sub)domain, or e.g. `https://example.com/victual` in a subdirectory. |
| `DISABLE_URL_REWRITING` | `false` | Set `true` if the web server cannot rewrite URLs. |

## Barcode lookup {: #barcode-lookup }

| Setting | Default | Notes |
|---|---|---|
| `STOCK_BARCODE_LOOKUP_PLUGIN` | `OpenFoodFactsBarcodeLookupPlugin` | The plugin filename (under `/plugins`, or `/data/plugins` for a user plugin) without `.php`, used by the "External barcode lookup" product-picker workflow. Empty disables external lookups. See `plugins/DemoBarcodeLookupPlugin.php` for a commented example. |

## Entry page {: #entry-page }

| Setting | Default | Notes |
|---|---|---|
| `ENTRY_PAGE` | `stock` | Redirect `/` to `stock`, `shoppinglist`, `recipes`, `chores`, `tasks`, `batteries`, `equipment`, `calendar` or `mealplan`. A signed-in user without the [required reads](operator/roles-permissions.md#domain-reads) goes to `/about`. Signed-out visitors reach the login form through the selected page. |

## Authentication {: #authentication }

| Setting | Default | Notes |
|---|---|---|
| `DISABLE_AUTH` | `false` | Disables the login screen; anywhere user context is needed uses the default (first existing) user instead. |
| `SESSION_STAY_LOGGED_IN_DAYS` | `90` | How long a login with "Stay logged in permanently" checked stays valid. A login without it always expires after 30 days regardless of this setting; both are enforced server-side. |
| `AUTH_CLASS` | `Victual\Middleware\Auth\DefaultAuthMiddleware` | The authentication middleware class. `Victual\Middleware\Auth\ReverseProxyAuthMiddleware` is the alternative, for a reverse proxy that authenticates for you (see the two settings below); any other class must extend `BaseAuthMiddleware`. There is no LDAP backend — an LDAP directory reaches Victual through a reverse proxy that authenticates against it, the same way as any other identity provider. |
| `REVERSE_PROXY_AUTH_HEADER` | `REMOTE_USER` | The HTTP header your reverse proxy sets to the authenticated username. An underscore stands for a hyphen, so the default names the header `Remote-User`. Only used with `ReverseProxyAuthMiddleware`. |
| `REVERSE_PROXY_AUTH_USE_ENV` | `false` | If `true`, the username comes from the server environment instead of the header above. |
| `REVERSE_PROXY_AUTH_TRUSTED_PROXIES` | *(empty)* | Comma-separated IPs/CIDR ranges allowed to set the username header, e.g. `10.42.0.0/16, 192.168.1.10`. Required in header mode — without it, anyone who can reach Victual directly can authenticate as any user. Not used when `REVERSE_PROXY_AUTH_USE_ENV` is true. Your proxy must also strip this header from inbound requests before setting its own. |
| `LOGIN_THROTTLE_MAX_ATTEMPTS` | `10` | Failed logins allowed against one username inside the window below before further attempts are refused — answered exactly like a wrong password, so hitting the limit tells nothing to whoever is guessing. `0` disables the throttle. The count is per username, not per source address, and lives in the database so it survives the process scaling to zero. |
| `LOGIN_THROTTLE_WINDOW_MINUTES` | `15` | The window the above count resets over; a successful login also clears it. |
| `API_KEY_MAX_LIFETIME_DAYS` | `365` | The longest lifetime a regular API key may be given at creation (issue #130). The manage-keys screen offers a lifetime up to this many days; a value beyond it is clamped rather than refused. |
| `DEFAULT_PERMISSIONS` | `[]` | Additional direct grants for new users. Every new user also receives `USERFIELDS_READ` and `USERENTITIES_READ`. See [Roles and permissions](operator/roles-permissions.md). |
| `DEFAULT_ROLES` | `[]` | Immutable role codes assigned to new users, e.g. `['CHILD']`. |
| `CONSUMPTION_AUTO_VOID_DAYS` | `7` | Days after a dose within which a source's report that it was not taken (entered in error, not logged, skipped) restores stock without a person. An older report waits for a person. See [External consumption events](operator/external-consumption.md). |
| `CONSUMPTION_DUPLICATE_WINDOW_MINUTES` | `30` | Minutes either side of an imported dose within which a manual or direct consumption of the same product is listed as a possible duplicate. It is a suggestion only. |

`API_KEY_MAX_LIFETIME_DAYS` applies to the default API key type only — the calendar
sharing key and the label worker/verifier/renderer credentials each already have their own
expiry and rotation story and are unaffected.

## Cross-origin requests (CORS) {: #cross-origin-requests-cors }

| Setting | Default | Notes |
|---|---|---|
| `CORS_ALLOWED_ORIGINS` | *(empty)* | Comma-separated browser origins allowed to call the API cross-origin, e.g. `https://home.example.com, https://tablet.example.com`. Empty (the default) sends no CORS headers at all. Each entry must be a bare origin — scheme, host, optional port, no path and no trailing slash; `https://home.example.com/` never matches anything and silently behaves as if unset. |

## OAuth access tokens {: #oauth-access-tokens }

These settings let the API accept access tokens from a Keycloak set up from
[`deploy/keycloak`](https://github.com/datagen24/victual/blob/master/deploy/keycloak/README.md).
Users [link their Keycloak account](operator/roles-permissions.md#keycloak-accounts), and an app
such as Claude Code then needs only the MCP sidecar's address: it registers itself, and its user
signs in and approves what it may do. People can also
[sign in to the browser](operator/roles-permissions.md#keycloak-sign-in) through it. The feature is new, so try it on a test installation first.

| Setting | Default | Notes |
|---|---|---|
| `OAUTH_ISSUER` | *(empty)* | The issuer exactly as its tokens name it, e.g. `https://id.example.com/realms/victual`. Empty (the default) turns access tokens off. Must be https, except on localhost. |
| `OAUTH_API_AUDIENCE` | *(empty)* | The public address of this installation's API, e.g. `https://victual.example.com/api`. A token issued for another address is refused. Required with `OAUTH_ISSUER`, and must be https (except on localhost) and end in `/api`. |
| `OAUTH_DISCOVERY_URL` | *(empty)* | Where to read the issuer's discovery document if Victual cannot reach the public address, e.g. `http://keycloak:8080/realms/victual/.well-known/openid-configuration`. Use http only on a network you trust: whoever can change the answer can sign tokens for any linked user, and whoever can read the traffic sees `OAUTH_CLIENT_SECRET`. On a shared network, use an https address. |
| `OAUTH_CLIENT_SECRET` | *(empty)* | The secret of Victual's own client in the realm, `VICTUAL_CLIENT_SECRET` in the realm's configuration. Users need it to [sign in to the browser through Keycloak](operator/roles-permissions.md#keycloak-sign-in) and to link their own account; without it, only an administrator can link accounts. The Helm chart passes this secret from the Secret named in `keycloakSetup.realmSecret`. |
| `OAUTH_ASSERTION_FILE` | *(empty)* | A file with the service-account token of Victual's pod, which Keycloak accepts as Victual's credential for registering apps. The Helm chart mounts it and sets this. |
| `OAUTH_REGISTRATION_KEY` | *(empty)* | Encrypts what Victual stores to remove an app from Keycloak again. Any random text of at least 32 characters, e.g. from `openssl rand -hex 32`. Apps can register only when this and `OAUTH_ASSERTION_FILE` are set. The Helm chart passes `VICTUAL_REGISTRATION_KEY` from the Secret named in `keycloakSetup.realmSecret`. After a change of the key, Victual cannot remove the apps registered before it: delete those in Keycloak. |
| `AUTH_AUDIT_RETENTION_DAYS` | `365` | How many days the [authentication audit](operator/roles-permissions.md#authentication-audit) keeps a row. `bin/victual-migrate` deletes older rows each time it runs, so it needs this setting too, and a row can stay longer than this. |

Victual's own client in the realm needs two addresses. Its redirect address is `OAUTH_API_AUDIENCE`
with `/oauth/callback` in place of `/api`, e.g. `https://victual.example.com/oauth/callback`. The
address it returns to after logging out is the same without `oauth/callback`, e.g.
`https://victual.example.com/`.

The Helm chart gives the MCP sidecar the same settings, and an identity of its own at Keycloak,
when `OAUTH_ISSUER` is set under `settings` and the sidecar has a public address:
`mcp.ingress.host`, or `keycloakSetup.mcpAudience` if something else publishes it. Without an
address the sidecar accepts API keys only. OAuth in the sidecar needs Kubernetes.

### Letting apps register {: #oauth-registration }

Apps register at `/oauth/register`, which is public, because an app has no credential before it is
registered. A registered app can do nothing until a user signs in and approves it. Victual accepts
10 registrations an hour and 32 apps at a time, and removes an app that nobody used within an hour.

Apps find the address in Keycloak's discovery documents. Keycloak has to be told to put it there,
with a file such as this one:

```json
{
  "registration_endpoint": "https://victual.example.com/oauth/register",
  "scopes_supported": ["openid", "victual:read.base", "victual:read.medications", "victual:read.all", "victual:shopping", "victual:stock", "victual:catalog"]
}
```

The [Keycloak chart](https://github.com/datagen24/victual/blob/master/deploy/keycloak/README.md#run-keycloak-in-the-cluster)
does this when `victualUrl` is set. Otherwise start Keycloak with both of these options:

```sh
--spi-well-known--openid-configuration--openid-configuration-override=/path/to/discovery.json
--spi-well-known--oauth-authorization-server--openid-configuration-override=/path/to/discovery.json
```

**The options apply to every realm on that Keycloak server.** If other realms on it let apps
register, those apps are sent to Victual instead, so use a Keycloak of its own for Victual then.

If Victual is served below a path, route `/.well-known/oauth-protected-resource` on the same host
to it as well. Clients look for the metadata there and not below the path.

## Thermal printer {: #thermal-printer }

Receipt printers speaking the ESC/POS protocol (see
[mike42/escpos-php](https://github.com/mike42/escpos-php)), used for printing the shopping
list. Requires `FEATURE_FLAG_THERMAL_PRINTER`.

| Setting | Default | Notes |
|---|---|---|
| `TPRINTER_IS_NETWORK_PRINTER` | `false` | `true` for a network printer (uses `TPRINTER_IP`/`TPRINTER_PORT`); `false` for a locally attached one (uses `TPRINTER_CONNECTOR`). |
| `TPRINTER_PRINT_QUANTITY_NAME` | `true` | Print the quantity unit name next to each shopping list line. |
| `TPRINTER_PRINT_NOTES` | `true` | Print shopping list item notes. |
| `TPRINTER_IP` | `127.0.0.1` | Network printer address; ignored unless `TPRINTER_IS_NETWORK_PRINTER` is true. |
| `TPRINTER_PORT` | `9100` | Network printer port; same condition. |
| `TPRINTER_CONNECTOR` | `/dev/usb/lp0` | Local device path — often `/dev/usb/lp0` for USB, `/dev/ttyS0`-like for serial. The web server user needs write access to it (on Linux, add it to the `lp` group). |

## Feature flags {: #feature-flags }

Each hides and disables the matching part of the UI when set `false`. All are reported by
`GET /api/system/config` (feature flags are never treated as sensitive).

| Setting | Default | Notes |
|---|---|---|
| `FEATURE_FLAG_STOCK` | `true` | Stock: purchase, consume, transfer, inventory, the journal, products and locations. |
| `FEATURE_FLAG_SHOPPINGLIST` | `true` | Shopping lists. |
| `FEATURE_FLAG_RECIPES` | `true` | Recipes. |
| `FEATURE_FLAG_CHORES` | `true` | Chores. |
| `FEATURE_FLAG_TASKS` | `true` | Tasks. |
| `FEATURE_FLAG_BATTERIES` | `true` | Batteries. |
| `FEATURE_FLAG_EQUIPMENT` | `true` | Equipment. |
| `FEATURE_FLAG_CALENDAR` | `true` | The calendar overview. |
| `FEATURE_FLAG_LABELS` | `false` | The opaque label subsystem (identities, templates, printers, jobs, the delivery worker) every printable kind — locations, products, stock entries, recipes, chores, batteries — now prints through. Enabling it **requires `FILE_STORAGE` `database`** (checked at startup by `ConfigurationValidator::checkLabelSubsystem()`, refused in `demo`/`prerelease` mode for the same reason `FILE_STORAGE` `database` is). See [Label printing](operator/label-printing.md). |

## Sub feature flags {: #sub-feature-flags }

Finer-grained than the flags above; each narrows one already-enabled feature.

| Setting | Default | Notes |
|---|---|---|
| `FEATURE_FLAG_STOCK_PRICE_TRACKING` | `true` | Price fields on stock bookings. Whether a given *user* sees prices is a separate question - see [Prices](operator/roles-permissions.md#prices). |
| `FEATURE_FLAG_STOCK_LOCATION_TRACKING` | `true` | Per-location stock, rather than one pool per product. |
| `FEATURE_FLAG_STOCK_BEST_BEFORE_DATE_TRACKING` | `true` | Due/best-before dates. |
| `FEATURE_FLAG_STOCK_PRODUCT_OPENED_TRACKING` | `true` | "Opened" state and open-container measurement. |
| `FEATURE_FLAG_STOCK_PRODUCT_FREEZING` | `true` | Freezing/thawing tracking. |
| `FEATURE_FLAG_STOCK_BEST_BEFORE_DATE_FIELD_NUMBER_PAD` | `true` | The numeric keypad for due-date fields on supported mobile browsers. |
| `FEATURE_FLAG_SHOPPINGLIST_MULTIPLE_LISTS` | `true` | More than one shopping list. |
| `FEATURE_FLAG_RECIPES_MEALPLAN` | `true` | The meal plan. |
| `FEATURE_FLAG_CHORES_ASSIGNMENTS` | `true` | Chore assignment rotation. |
| `FEATURE_FLAG_THERMAL_PRINTER` | `false` | The ESC/POS thermal printer path above. |

## Feature settings {: #feature-settings }

| Setting | Default | Notes |
|---|---|---|
| `FEATURE_FLAG_DISABLE_BROWSER_BARCODE_CAMERA_SCANNING` | `false` | Disables scanning a barcode via the device camera (the browser API), leaving a USB/keyboard-wedge scanner as the only input. |
| `FEATURE_FLAG_AUTO_TORCH_ON_WITH_CAMERA` | `true` | Turns the device's torch/flash on automatically when camera scanning starts, if the device has one. |

## Home Assistant and MQTT {: #home-assistant-and-mqtt }

Off by default — see [Home Assistant and MQTT](operator/home-assistant-mqtt.md) for what
gets published and why each of these exists.

The Job and request-end publisher use a [dedicated PostgreSQL session](../adr/0071-the-mqtt-state-publisher-uses-a-dedicated-database-login.md).
When you enable MQTT, [configure the publisher login](operator/home-assistant-mqtt.md#configure-the-publisher-database-login)
before upgrading. If the password is missing, publication stops. The application keeps serving requests.

| Setting | Default | Notes |
|---|---|---|
| `MQTT_ENABLED` | `false` | Master switch. The remaining settings are validated only when this is true. |
| `MQTT_DB_HOST` | *(empty)* | PostgreSQL host for the dedicated publisher session. Use a direct connection or a session pool so the same backend holds the publication lock across transactions. |
| `MQTT_DB_PORT` | `5432` | PostgreSQL port for that session. The session shares `DB_NAME` and `DB_SSLMODE` with the application. |
| `MQTT_DB_PASSWORD` | *(empty)* | Password for the `mqtt_publisher` role selected by `DB_ROLE_PREFIX` or `DB_ROLE_MQTT_PUBLISHER`. The dedicated session has no fallback to the application password. |
| `MQTT_HOST` | *(empty)* | Broker hostname or IP. Required when enabled. |
| `MQTT_PORT` | `1883` | `8883` is the usual port when `MQTT_TLS` is true. |
| `MQTT_USERNAME` | *(empty)* | Leave empty for an anonymous broker. |
| `MQTT_PASSWORD` | *(empty)* | Never exposed by `GET /api/system/config`. |
| `MQTT_TLS` | `false` | Wrap the broker connection in TLS. |
| `MQTT_CLIENT_ID` | `victual` | Prefix of the MQTT client id; a per-connection suffix is appended so two publishes never collide. |
| `MQTT_TOPIC_PREFIX` | `victual` | Root of every published topic, e.g. `victual/state/stock`. |
| `MQTT_DISCOVERY_PREFIX` | `homeassistant` | Home Assistant's own MQTT discovery prefix. |
| `MQTT_DISCOVERY_MODE` | `device` | `device` publishes one config topic declaring every entity (Home Assistant 2024.11+); `entity` publishes one config topic per sensor. |
| `MQTT_CONNECT_TIMEOUT_SECONDS` | `2` | Connect and socket timeout — bounds how long a write is delayed when the broker is unreachable. Must be at least 1. |
| `MQTT_DEVICE_NAME` | `Victual` | The device name Home Assistant shows for the published entities. |

## InfluxDB {: #influxdb }

The other half of the same split: MQTT carries only facts anything on the broker may read,
so it never carries a price; InfluxDB is where spending history is written, queried with its
own credentials rather than broadcast. See
[Home Assistant and MQTT](operator/home-assistant-mqtt.md#influxdb).

| Version | Endpoint written to | Authentication |
|---|---|---|
| 1.x | `POST /write?db=` | Basic, `INFLUXDB_USERNAME` / `INFLUXDB_TOKEN`; none when the username is empty |
| 2.x | `POST /api/v2/write?org=&bucket=` | `Authorization: Token` |
| 3.x | `POST /api/v3/write_lp?db=` | `Authorization: Bearer`; none when the token is empty |

| Setting | Default | Notes |
|---|---|---|
| `INFLUXDB_ENABLED` | `false` | Master switch. |
| `INFLUXDB_VERSION` | `2` | Major version of the server: `1`, `2` or `3`. Picks the write endpoint and authentication, below. |
| `INFLUXDB_URL` | *(empty)* | Base URL of the InfluxDB server, e.g. `http://influxdb:8086` (`:8181` for 3.x Core). Required when enabled. |
| `INFLUXDB_TOKEN` | *(empty)* | 2.x and 3.x: an API token with write access to the bucket or database. 1.x: the password of `INFLUXDB_USERNAME`. Never exposed by `GET /api/system/config`. |
| `INFLUXDB_USERNAME` | *(empty)* | 1.x only: the user to write as (HTTP basic authentication). Empty writes without authentication. |
| `INFLUXDB_ORG` | `victual` | 2.x only: the InfluxDB organisation. |
| `INFLUXDB_BUCKET` | `victual` | The bucket (2.x) or database (1.x, 3.x) points are written to. For 1.x the database must already exist, e.g. `CREATE DATABASE victual`. |
| `INFLUXDB_TIMEOUT_SECONDS` | `2` | Connect and total timeout — bounds how long a write is delayed when InfluxDB is unreachable. Must be at least 1. |

## Configuration outside config.php {: #configuration-outside-configphp }

Every setting above can also be set without editing a file — see the precedence order at
the top of this page. This is how the container images are configured: the ConfigMap and
Secret in [Deployment](../../deploy/README.md) set `VICTUAL_DB_*`,
`VICTUAL_FILE_STORAGE` and the rest as environment variables rather than shipping a
`config.php`.

Three more mechanisms sit outside `config.php` entirely:

- **The first administrator's password.** `VICTUAL_BOOTSTRAP_ADMIN_PASSWORD` is an
  environment variable, not a setting, and is read once: when a migration creates the
  database from nothing and seeds the `admin` account. Set it only on whatever runs
  `bin/victual-migrate` (the `victual-bootstrap-admin` Secret in [Deployment](../../deploy/README.md)),
  never on the serving containers. Changing or removing it later does nothing — the account
  exists by then and its password is changed like any other. Without it the migration
  generates a password, prints it once to stderr, and the account must change it at first
  login; see [Getting started](getting-started.md#the-first-login).

- **Custom CSS or JS.** If `data/custom_js.html` exists, its contents are inserted just
  before `</body>` on every page; `data/custom_css.html`, just before `</head>`.
- **Embedded mode.** If the file `embedded.txt` exists at the application root, its
  contents must be a valid, writable path, used as the data directory instead of `data`;
  authentication is disabled in this mode.
