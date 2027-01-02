# Fixed-output hashes, in one file, because bootstrapping this flake means filling them
# in and a single-file edit is a smaller ceremony than hunting them through the tree.
#
# Both start as `lib.fakeHash`. The first build of each fails with a "hash mismatch"
# naming the real value; paste it here and build again. Each follows the files its
# derivation is built from — for the Composer one that is composer.json as well as
# composer.lock — and a changed input with an unchanged hash here is a build failure
# rather than a silently stale dependency set, which is the property we are buying.
#
#   nix build .#app       -> gives you composerVendor
#   nix build .#frontend  -> gives you yarnOfflineCache
#
# See nix/README.md, "Bootstrapping the hashes".
{
  # Hash of the Composer vendor tree built from composer.json + composer.lock.
  #
  # Re-bootstrapped 2026-09-19 for the first release: the tree records the root package's
  # version, which used to follow version.json (4.6.0) and is now pinned in nix/app.nix so
  # that this hash no longer moves on a release.
  #
  # Moved 2026-09-22 for the `autoload-dev.exclude-from-classmap` entry composer.json
  # gained. composer.lock did not change - its content hash does not cover autoload-dev -
  # and the `--no-dev` autoloader this derivation dumps is byte-identical with and without
  # that entry, so what moved the hash is composer.json, not anything it changed about the
  # dependency set. The note at the top of this file is narrower than the truth on that
  # point: the vendor hash follows both Composer files, not the lockfile alone. Taken from
  # the `flake` job's fixed-output failure on 74d3b1a and 4c85722, which reported the same
  # value, per nix/README.md's "Bootstrapping the hashes"; this sandbox has no nix.
  #
  # Moved 2026-12-28 for the nesbot/carbon 3.13.1 -> 3.15.2 bump (PR 1203), from the "got:"
  # value of that PR's failing `flake` check.
  #
  # Moved 2026-12-28 again for the slim/slim 4.15.2 -> 4.16.3, slim/http 1.4.0 -> 1.4.1,
  # slim/psr7 1.8.0 -> 1.9.0, guzzlehttp/guzzle 7.15.2 -> 7.19.1, guzzlehttp/promises
  # 2.5.3 -> 2.6.2, guzzlehttp/psr7 2.13.1 -> 2.13.8, laravel/serializable-closure
  # 2.0.15 -> 2.0.16 and nesbot/carbon 3.15.2 -> 3.17.0 bumps together. The "got:" value of
  # a local build of this derivation, which reproduces the previous value on the previous
  # lockfile.
  #
  # Moved 2026-12-29 for firebase/php-jwt 7.3.1, added for OAuth access tokens (plan 47). The
  # "got:" value of a local build of this derivation.
  composerVendor = "sha256-8/8eMPAcTLUJ4CMkADS0eTkJ3EOudrmRG6em+abZWyg=";

  # Hash of the yarn offline mirror built from yarn.lock.
  #
  # Updated for the fabric 5 -> 7 bump (issue #126). This sandbox has no nix, so rather
  # than guess it the previous commit reset this to the fakeHash placeholder and let the
  # `flake` CI job's fixed-output-derivation failure report the real value, per
  # nix/README.md's "Bootstrapping the hashes" - the same "got:" value a local
  # `nix build .#frontend` would have produced.
  #
  # Moved 2026-12-28 for the ws 8.21.3 -> 8.23.1 (PR 1197) and semver 7.8.5 -> 7.8.6
  # (PR 1210) bumps together. Computed on the merged yarn.lock with
  # `prefetch-yarn-deps --builder` and `nix hash path`, which reproduce the previous value
  # on the previous lockfile and the "got:" value of each PR's failing `flake` check.
  #
  # Moved 2026-12-29 for the parse5 7.3.0 -> 8.1.1 resolution (GHSA-wp8c-jm64-5g84), with
  # `prefetch-yarn-deps --builder` and `nix hash path`, which reproduce the previous value on
  # the previous lockfile.
  #
  # Updated for ws 8.23.4 in PR 1389. The flake check on 60c5d8a5 reported
  # this hash for the offline mirror built from the updated yarn.lock.
  yarnOfflineCache = "sha256-haSaIpJ5WHbOqrCuKfpzlzgaDAN2o1dkKc3qXKAPOno=";

  # Hash of the npm dependency tree for mcp/, built from mcp/package-lock.json.
  #
  # Filled 2026-09-19 (issue #86) from the first `nix build .#mcp` after the lockfile was
  # generated, the same fail-on-purpose loop as the two above. Changes whenever
  # mcp/package-lock.json does: re-run the build and take the "got:" value.
  #
  # Moved 2026-10-21 for the client 2.3.0 / server 2.3.1 / hono 4.13.13 bump. Computed with
  # `nix run nixpkgs#prefetch-npm-deps -- mcp/package-lock.json`, which reproduces the
  # previous value on the previous lockfile.
  #
  # Moved 2026-10-24 for the zod 4.6.5 -> 4.6.7 bump (PR 1101), from the "got:" value of
  # that PR's failing `flake` check.
  #
  # Moved 2026-11-27 for the @modelcontextprotocol/node 2.0.0 -> 2.1.0 bump (PR 1138), with
  # prefetch-npm-deps.
  #
  # Moved 2026-11-27 again for the hono 4.13.13 -> 4.13.18 bump (PR 1140), merged on top of
  # PR 1138's lockfile, with prefetch-npm-deps.
  #
  # Moved 2026-12-01 for the cross-spawn 7.0.6 -> 7.1.2 bump (PR 1177), from the "got:" value
  # of that PR's failing `flake` check.
  #
  # Moved 2026-12-28 for the hono 4.13.18 -> 4.13.28 bump (PR 1204), from the "got:" value of
  # that PR's failing `flake` check.
  #
  # Moved 2026-12-29 for jose 6.3.1 as a runtime dependency (plan 47 piece 4), with
  # prefetch-npm-deps.
  #
  # Moved 2026-12-29 again for the @hono/node-server 1.19.17 -> 2.1.13 bump
  # (GHSA-jpvv-r467-5p4w, GHSA-rmxm-3fg6-px4f), which brings @modelcontextprotocol/node 2.1.2
  # and server 2.4.0. The "got:" value of a local `nix build .#mcp`.
  mcpNpmDeps = "sha256-yd8UdtT8IFGofFvNkxD84crEXSubEyytOSzyJDqgYU8=";
}
