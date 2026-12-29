# Getting started

Victual is a self-hosted groceries and household management application, forked from
[grocy](https://github.com/grocy/grocy). If you have run grocy before, three things are
different enough that community grocy installation guides do not apply here:

- **PostgreSQL is the only database engine.** There is no SQLite runtime mode; `DB_DRIVER`
  accepts `pgsql` alone. An existing SQLite database — grocy's or an older Victual's — is
  moved across with `bin/victual-db-import`, not run in place.
- **Production images are built by Nix, from `scratch`.** There is no base image, no shell
  and no package manager inside them, and no Victual-specific Docker Hub image to `docker
  pull`.
- **Nothing is written to the application directory.** Uploaded files live in PostgreSQL or
  on a separate storage volume you configure, not next to the code, so the running
  application needs no persistent volume of its own.

There are two ways to run Victual: from a checkout on your own web server, or from the
Nix-built container images. Both need a PostgreSQL 15 or newer server; nothing here manages
that server for you.

## From a checkout

From the repository root:

1. Clone the repository, then install its Composer (PHP) and Yarn (frontend) dependencies.
2. Copy `config-dist.php` to `data/config.php` and edit it — at minimum the `DB_*` settings
   under [Configuration](configuration.md#database).
3. Make sure the `data` directory is writable by the web server user.
4. Run `php bin/victual-migrate` to create the schema in your PostgreSQL database. On an
   empty database it creates the `admin` account and prints its generated password to
   stderr, once — or uses `VICTUAL_BOOTSTRAP_ADMIN_PASSWORD` if you set it for this command.
5. Point your web server's document root at the `public` directory.
   - nginx: add `try_files $uri /index.php$is_args$query_string;` in the location block.
   - Any server that cannot rewrite URLs: set `DISABLE_URL_REWRITING` to `true` instead
     (see [Configuration](configuration.md)).
6. Open the site — you land on `/login` unless `DISABLE_AUTH` is set — and log in as
   `admin` with the password from step 4; see [The first login](#the-first-login).
   Signing out again is "Log out" on the user menu, top right.

## From the Nix-built images

Production images are built by [Nix](../../nix/README.md) from `flake.nix`, one image
per workload, from `scratch` — no base image, no shell, no package manager, all three
running as uid 65532:

| Image | Role |
|---|---|
| `.#image-app` | php-fpm, listening on loopback:9000 |
| `.#image-web` | nginx on :8080, serving `public/` and the built frontend assets; no PHP |
| `.#image-migrate` | `bin/victual-migrate`, run as a Job or an initContainer before the other two start |

`nix run .#load` builds and loads all three into a local container runtime; on macOS that
needs a Linux builder, which [`nix/build-in-podman.sh`](https://github.com/datagen24/victual/blob/master/nix/build-in-podman.sh)
provides. [`deploy/podman/victual.yaml`](https://github.com/datagen24/victual/blob/master/deploy/podman/victual.yaml)
is a working pod definition (migrate initContainer, php-fpm, nginx), and
[Deployment](../../deploy/README.md) covers the bootstrap it expects — the ConfigMap
and Secret shapes, and which settings go in each.

Configuration for these images comes entirely from environment variables and mounted
secrets rather than a `config.php` file; see
[Configuration outside config.php](configuration.md#configuration-outside-configphp).

Log in as `admin`. The password is `VICTUAL_BOOTSTRAP_ADMIN_PASSWORD` if the migrate
container's Secret carried one on the first run, and otherwise the one that container
printed — see [The first login](#the-first-login).

## The first login {: #the-first-login }

A new installation has no password anybody knows in advance. The migration that creates the
database creates one account, `admin`, and gives it:

- **`VICTUAL_BOOTSTRAP_ADMIN_PASSWORD`**, when the environment `bin/victual-migrate` runs in
  has it. You chose it, so nothing forces you to change it.
- **Otherwise a generated password**, printed once on the migration's stderr:

  ```text
  Victual: created the first administrator "admin" with the generated password 9dc6e6780888a9c05e896f80 - it is shown once, here, and must be changed at first login. ...
  ```

  In a container that is the migrate container's log (`podman logs`, or
  `kubectl logs <pod> -c migrate`). Logs are kept and often shipped elsewhere, so this
  password **must be changed at the first login**: every page sends you to the
  change-password form, and the API answers `403` to everything except that form's save
  (`PUT /api/users/{your id}`), `GET /api/user` and `GET /api/system/db-changed-time`. That
  includes API keys the account already holds, and the save itself accepts only the
  password while the restriction is in force — a name or picture changed alongside it
  is refused too.

The same restriction applies to any account that logs in with the password `admin` — which is
how an installation seeded before this change, still on grocy's old `admin` / `admin`, is
caught at its next login. Changing the password lifts it, signs out every other session the
account holds, and replaces the session that made the change with a fresh one — so the
browser completing the change stays signed in under the new password rather than the old.

If the password line was lost before anybody logged in, empty the database and migrate again
with `VICTUAL_BOOTSTRAP_ADMIN_PASSWORD` set; the seeding happens only when the database is
empty.

## Quantity units

A new installation has two quantity units, Piece and Pack, and no conversions between units.
`.devtools/seed/seed_units.py` adds a working set through the REST API. Its `--system` option
picks US customary units, metric units, or both with the conversions between them, for a
household that uses both. Run it once after the first login. The
[seed README](https://github.com/datagen24/victual/blob/master/.devtools/seed/README.md) lists
the units and says how to run it.

## PostgreSQL

`DB_DRIVER` is `pgsql`; there is no other supported value. Set `DB_HOST`, `DB_PORT`,
`DB_NAME`, `DB_USER`, `DB_PASSWORD` and, if your server requires it, `DB_SSLMODE` — see
[Configuration](configuration.md#database). Create the logins first with
[`deploy/postgres/roles.sql`](../../deploy/postgres/roles.sql): `bin/victual-migrate` needs
`victual_migrate`, and the application needs `victual_app`. A fresh, empty database is a valid target: the
schema is created from a squashed baseline on first migration, not by replaying grocy's
SQLite migration history.

PostgreSQL 15 is the floor, because a nested-locations migration needs
`UNIQUE ... NULLS NOT DISTINCT`, which 15 introduced. Victual refuses to start against an
older server and names the version it found. An installation whose `config.php`
still names `sqlite` is refused at startup, with the exact command that moves it.

### Moving an existing SQLite installation across

Stop the application, and stop any label workers with it, before running the import. The
import replaces the product, stock, and print-job data those workers act on, the same reason
[Restoring](operator/backup-restore.md#restoring) gives for a restore.
Keep the SQLite source and a PostgreSQL backup until the import completes and the application
has been checked. A copy-verification mismatch rolls back the target replacement. A failure
in later row cleanup or cache rebuilding can leave the imported target partly processed;
restore the PostgreSQL backup before retrying in that case.

```
php bin/victual-migrate                                    # create the schema in the empty PostgreSQL database
php bin/victual-db-import /path/to/victual.db --force
```

`bin/victual-db-import` preserves row ids exactly. It accepts a grocy or Victual SQLite
database whose schema is between migrations 0255 and 0265 inclusive, and refuses anything
outside that span by naming both numbers. 0255 is where upstream grocy 4.x stops, and 0265
is the last migration the SQLite line will ever have.

During the import — not during a migration, because the target is already migrated when the
rows arrive — it also runs the HTML sanitizer over the five rich-text columns and replaces
any plaintext API key with its hash. Calendar sharing keys stay readable, as they do in an
in-place grocy upgrade.

A stock price of `0` is read as unknown after an import, not as free, because grocy's purchase
page stores `0` when the price field is left blank. The stored prices are copied unchanged; the
import says how many rows it read this way, and records it in the
`price_interpretation_reports` table. If your source recorded free items as `0`, pass
`--legacy-zero-prices=known`. That reads every `0` as free, including any price that was
never entered. Upgrading an existing Victual database applies the same "unknown" reading to
the zero prices it already holds.

See [db/pgsql/README.md](../../db/pgsql/README.md)
for the porting rules and the accepted behavioural differences between the two engines.

## Platform support

- PHP: 8.4.27 or later on 8.4, 8.5.12 or later on 8.5, and 8.6 or later. Earlier releases
  carry the PHP2Shell remote code execution flaws (GHSA-w8hw-w9fx-j79w,
  GHSA-6wmf-4rv5-p3rp) and the application refuses to start on them, naming the minimum for
  the branch it found. `composer.json` declares `~8.4.27 || ^8.5.12`; the images ship 8.5.12.
  Required extensions: `fileinfo`, `gd`, `ctype`, `intl`, `zlib`, `mbstring`, plus
  `pdo_pgsql`. `pdo_sqlite` is needed only for `bin/victual-db-import` and the differential
  test suite — the Nix migrate image carries it and the serving images do not.
- A recent Firefox, Chrome or Edge.

## Updating

This fork tracks no release schedule. Pull, check `config-dist.php` for settings you have
not set yet (an unset setting falls back to the default there), then run
`php bin/victual-migrate` — a deployment's init step does that for you. Migrations are meant
to work between releases, not between every commit, so pulling a specific tag rather than an
arbitrary commit is the safer habit. A tag (`v0.1.0-MVP` is the first) marks a commit that
was verified working, not a schedule: it is only placed after the full suites and a
deployment have passed on that commit. Upstream's `update.sh` is not the path used here.

## Localization

The default language is English, integrated into the code. Translations for everything
else come from upstream's [Transifex project](https://explore.transifex.com/grocy/grocy/);
strings this fork has added since forking are not translated there. Set the default with
`DEFAULT_LOCALE` (see [Configuration](configuration.md)); a signed-in user can also pick
their own language on the [user settings](using-victual/administration.md#user-settings)
page. Right-to-left languages are not yet supported.
