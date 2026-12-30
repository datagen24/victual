# The one overlay this flake exports. Everything the flake builds hangs off
# `pkgs.victual`, so a consumer who wants one piece — the PHP build, say, or the
# webroot — gets it by adding this overlay rather than by importing files by path.
final: prev:

let
  inherit (final) lib;

  # The image tag and the derivation versions come from the same place the application
  # reports at /api/system/info. One version, one source.
  version = (builtins.fromJSON (builtins.readFile ../version.json)).Version;

  hashes = import ./hashes.nix;
  sources = import ./source.nix { inherit lib; };
in
{
  # **The third edge that put a shell in the app image's closure**, and the only one that
  # is not this fork's doing. `nix flake check`'s no-shell assertion traced it to
  # php-gd → gd → libavif → bash, where the referrer inside libavif is
  # `libexec/gdk-pixbuf-thumbnailer-avif`: a wrapper script for a desktop file manager's
  # thumbnailer, in a library that PHP's gd links for its `.so` alone. Nothing in a
  # container renders a thumbnail for a file browser.
  #
  # It is removed rather than allowed for, because allowing for it means editing
  # `nix/checks.nix` to permit a shell — and that check exists to make ADR-0013's "no
  # shell and no package manager" a property of the artifact rather than a sentence in a
  # record. `gdk-pixbuf = null` is not an option (the derivation dereferences it), so the
  # files go after the install. gd and php-gd rebuild from source as a result; libavif's
  # shared library, which is the only part gd uses, is untouched.
  libavif = prev.libavif.overrideAttrs (old: {
    postInstall = (old.postInstall or "") + ''
      rm -rf "$out/libexec" "$out/share/thumbnailers"
    '';
  });

  # …and the fourth, which the libavif fix uncovered: gd → libxpm → gzip → bash. X11
  # pixmap support drags in an X library, which drags in gzip, which is a shell script.
  #
  # `withXorg = false` is not a trim for its own sake — it is what the `Dockerfile`'s
  # production stage has always done, one line up from here in the same repository:
  # `docker-php-ext-configure gd --with-freetype --with-jpeg`, and nothing else. The two
  # images disagreed about what gd needs and only one of them said so out loud. This makes
  # the Nix build match the Dockerfile rather than the other way round, because the
  # Dockerfile's narrower list is the one that has been serving the application.
  gd = prev.gd.override { withXorg = false; };

  victual = lib.makeScope final.newScope (self: {
    inherit version hashes sources;

    # Which commit is being built. flake.nix sets it; a consumer who adds this overlay without
    # it gets an image that says it is older than any other of its version, so it never replaces
    # a later build's database objects unasked.
    buildSource = final.victualBuildSource or { revision = ""; commitTime = 0; };

    # PHP 8.5 with exactly the extensions the application asks for and nothing else.
    # The serving images get no pdo_sqlite: plan 10 made the prerequisite check
    # driver-aware, so a PostgreSQL deployment no longer loads it to satisfy a check.
    php = self.callPackage ./php.nix { };

    # The migrate image's interpreter. bin/victual-db-import reads SQLite as an import
    # format, which is the one thing ADR-0008 keeps it for.
    phpMigrate = self.php.override { withSqlite = true; };

    # The application tree with its Composer dependencies resolved.
    app = self.callPackage ./app.nix { };

    # public/packages — the yarn-installed frontend libraries the Blade layout links.
    frontend = self.callPackage ./frontend.nix { };

    # What the web tier serves: the static half of public/, plus the frontend packages.
    webroot = self.callPackage ./webroot.nix { };

    # Where the application root is inside every image. It is a store path rather than a
    # chosen name like /app, because the baked view cache's compiled file names hash the
    # absolute path of the views directory — so the path the warmer saw and the path
    # php-fpm serves from have to be the same one, and a store path is the only way to
    # get that by construction. See nix/app.nix.
    appRoot = self.app.root;

    # Runtime configuration files, generated rather than hand-maintained so that a
    # change to a path is a change in one place.
    runtime = {
      # php-ini.nix is a bare string rather than a derivation: it is baked into the PHP
      # build (nix/php.nix) so that every SAPI in every image reads the same settings.
      fpmConf = self.callPackage ./runtime/fpm-conf.nix { };
      nginxConf = self.callPackage ./runtime/nginx-conf.nix { };
      healthcheck = ./runtime/healthcheck.php;
    };

    # /opt/victual/healthcheck — what the pod manifest's exec probe runs. See the file.
    healthcheckBin = self.callPackage ./healthcheck.nix { };

    # /opt/victual/webcheck — the same thing for the nginx tier, statically linked so it
    # brings no libc into an image that holds no interpreter.
    webcheckBin = self.callPackage ./webcheck.nix { };

    # /opt/victual/php — the interpreter by a name a manifest can carry, so a Job can run a
    # bin/ command from the image (the Helm chart's hooks, ADR-0038 decision 9). One per
    # image, because the migrate image's PHP is not the app image's. See the file.
    phpLauncher = self.callPackage ./php-launcher.nix { };
    phpMigrateLauncher = self.callPackage ./php-launcher.nix { php = self.phpMigrate; };

    # The two workloads whose source lives outside this tree, built from the revisions
    # flake.nix pins. See nix/label-renderer.nix for why the pin is the reproducibility
    # boundary rather than a convenience.
    labelRenderer = self.callPackage ./label-renderer.nix { };
    labelWorker = self.callPackage ./label-worker.nix { };

    # The MCP sidecar. Unlike the two above, its source lives in this repository
    # (mcp/) — see nix/mcp.nix's header and docs/mcp-interface-spec.md's Open
    # Question 1 amendment (2026-09-19).
    mcp = self.callPackage ./mcp.nix { };

    # The Keycloak realm reconciler (deploy/keycloak/, plan 43), on the sidecar's Node.
    keycloakSetup = self.callPackage ./keycloak-setup.nix { };

    # Keycloak itself, for the all-in-one setup (ADR-0068). See the file for its version.
    keycloakServer = final.callPackage ./keycloak.nix { };

    # The licence texts in every image and the source bundle that goes with them (plan 44).
    licences = self.callPackage ./licences.nix { };

    imageLib = self.callPackage ./images/lib.nix { };

    image-app = self.callPackage ./images/app.nix { };
    image-web = self.callPackage ./images/web.nix { };
    image-migrate = self.callPackage ./images/migrate.nix { };
    image-label-renderer = self.callPackage ./images/label-renderer.nix { };
    image-label-worker = self.callPackage ./images/label-worker.nix { };
    image-mcp = self.callPackage ./images/mcp.nix { };
    image-keycloak-setup = self.callPackage ./images/keycloak-setup.nix { };
    image-keycloak = self.callPackage ./images/keycloak.nix { };
    image-sources = self.callPackage ./images/sources.nix { };

    loadImages = self.callPackage ./images/load.nix { };

    checks = self.callPackage ./checks.nix {
      # Passed explicitly: `runtime` is a plain attrset rather than a scope, so
      # callPackage cannot resolve `runtime.nginxConf` on its own.
      runtimeNginxConf = self.runtime.nginxConf;
    };
  });
}
