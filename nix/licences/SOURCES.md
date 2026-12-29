# Source of Victual's images

One directory for each package that the images of this version contain, named like the directories in
their `/share/licenses`. Each holds the source as its authors published it and the patches that were
applied to it.

- `nixpkgs/` has the build instructions of every package, and the patches that it keeps itself.
- `victual/` has the recipes of the images: `flake.nix`, `flake.lock` and `nix/`. To build an image from
  them, use the tag of this version of <https://github.com/datagen24/victual>.
- `keycloak-*/` has the source of the jars that are under EPL-2.0, GPL-2.0, LGPL-2.1 or MPL-2.0 only.
  The rest of Keycloak is under permissive licences.
