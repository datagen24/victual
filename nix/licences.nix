# The licence texts in every image, and the source of what the images contain (plan 44,
# recommendations 3 and 4; ADR-0055 gate F).
#
# `packages` below lists everything any image contains. Each entry gives a directory of licence texts,
# which `forImage` puts in /share/licenses of the images that contain the package, and the source,
# which goes into victual-sources. An image with a store path that no entry matches does not build.
#
# An entry:
#   pkg       the nixpkgs package. Its src, patches, name and licence are the defaults of the rest.
#   name      the name and version in the store path, and the directory name.
#   match     a regular expression for the store paths it covers. By default `name` and its outputs.
#             null: linked into a binary, which the closure does not show; an image names it in `static`.
#   src       where the licence texts are read from.
#   source    what victual-sources gets: a list of files and directories. By default src and patches.
#   licence   SPDX. nixpkgs' own field is a list, and wrong for the ones that set it here.
#   texts     more files inside src, for a package that does not call them LICENSE, COPYING and so on.
#   spdx      standard texts to add, for a package whose source has none.
#   extra     a directory of further texts.
{
  lib,
  pkgs,
  runCommand,
  closureInfo,
  fetchurl,
  writeText,
  python3,
  lzip,
  zstd,
  spdx-license-list-data,

  keycloakServer,
  labelRenderer,
  labelWorker,
  version,
}:

let
  spdxTexts = "${spdx-license-list-data.text}/text";
  asList = x: if lib.isList x then x else [ x ];
  licenceOf = pkg: lib.concatMapStringsSep ", " (l: l.spdxId or l.shortName or "see the texts") (asList (pkg.meta.license or [ ]));

  entry =
    e:
    let
      pkg = e.pkg or { };
      name = e.name or pkg.name;
    in
    {
      inherit name;
      match = "${lib.escapeRegex name}(-.*)?";
      src = pkg.src or null;
      source = lib.optional (pkg ? src) (e.src or pkg.src) ++ (pkg.patches or [ ]);
      licence = licenceOf pkg;
      texts = [ ];
      spdx = [ ];
      extra = null;
    }
    // removeAttrs e [ "pkg" ];

  # Maven Central refuses a client that asks for many files at once; the second address is
  # Google's official mirror of it.
  sourcesJar =
    group: artifact: jarVersion: hash:
    let
      path = "${lib.replaceStrings [ "." ] [ "/" ] group}/${artifact}/${jarVersion}/${artifact}-${jarVersion}-sources.jar";
    in
    fetchurl {
      urls = [
        "https://repo1.maven.org/maven2/${path}"
        "https://maven-central.storage-download.googleapis.com/maven2/${path}"
      ];
      inherit hash;
    };
  tag =
    repo: ref: hash:
    fetchurl {
      name = "${baseNameOf repo}-${ref}.tar.gz";
      url = "https://github.com/${repo}/archive/refs/tags/${ref}.tar.gz";
      inherit hash;
    };

  # The jars with no permissive licence to choose: plan 44's list, without the two drivers that
  # nix/keycloak.nix deletes. collect_jars.py refuses a jar that the inventory does not have, so a
  # Keycloak upgrade needs a new inventory, and a new copyleft jar an entry here.
  copyleftJars = {
    jakarta-json-api = sourcesJar "jakarta.json" "jakarta.json-api" "2.1.3" "sha256-Gx+FhQN64fNK/QUgE8w2eIhTvUrU7VZv5fGQtjxQCNI=";
    parsson = sourcesJar "org.eclipse.parsson" "parsson" "1.1.9" "sha256-D7QXQ7NL12xpxOSEGAzsQvqd9YXeypd+cuKefk80OP4=";
    jakarta-servlet-api = sourcesJar "jakarta.servlet" "jakarta.servlet-api" "6.0.0" "sha256-PcIm+XYVKkv3iit+4MZ7oOYQKfG6b0OXZ9fFx6+u750=";
    h2 = sourcesJar "com.h2database" "h2" "2.5.252" "sha256-/z0nf5Yt9hQoPQp1SUnuoeRoXtZF9gOlkPGcXbvbg7M=";
    jakarta-annotation-api = sourcesJar "jakarta.annotation" "jakarta.annotation-api" "3.0.0" "sha256-FC39I0NCnfKqw+HPrPrMIcg5MRLA4CgNNihkjZthJHA=";
    jakarta-el-api = sourcesJar "jakarta.el" "jakarta.el-api" "6.0.1" "sha256-+1nsE2ZWtAkkT5TpcAxAkDa0HlEQ7p9y06OT0I4x0/g=";
    jakarta-interceptor-api = sourcesJar "jakarta.interceptor" "jakarta.interceptor-api" "2.2.0" "sha256-WmLRJYuu94h2Fzkf7am03nCRNqMLcG178j2XD7aJUFI=";
    jakarta-resource-api = sourcesJar "jakarta.resource" "jakarta.resource-api" "2.1.0" "sha256-OwEKMNoEmrlAmyaFVH72xD8dwmN/vz/XrLljHIn63ok=";
    jakarta-transaction-api = sourcesJar "jakarta.transaction" "jakarta.transaction-api" "2.0.1" "sha256-/vYCmc68b4PWrA1/6wJbojoLhcxZCHaYac10H05IJhQ=";
    jakarta-ws-rs-api = sourcesJar "jakarta.ws.rs" "jakarta.ws.rs-api" "3.1.0" "sha256-na9aJt09zlMEl4Sn1SWAN/ez2n3wfqoZoC77eFcZBS4=";
    expressly = sourcesJar "org.glassfish.expressly" "expressly" "6.0.0" "sha256-qgaFvSNfoVW2V8um7ledlKwgenJfHZWVUfbzg3NBAbw=";
    # GPL-2.0 and LGPL-2.1 count the build scripts as source, and a sources jar has none.
    nashorn-core = tag "openjdk/nashorn" "release-15.4" "sha256-2o8/kNw8TWUPgeYJy3IHTUrBuMl+qkeTw17A8lnavck=";
    jdk-classfile-backport = tag "smallrye/jdk-classfile-backport" "26" "sha256-8zg8r3mMAnvv0z2Yz8c/yqu/4kIiKKtsc+zbyVzQwok=";
    jboss-transaction-spi = tag "jbosstm/jboss-transaction-spi" "8.0.0.Final" "sha256-79M4SENDpRD/3ykUaw8Oa4eC/sK49WbrwLTNSpzYL28=";
  };

  jarInventory = ./licences/keycloak + "/keycloak-${keycloakServer.version}-jars.tsv";
  keycloakJars = runCommand "licences-keycloak-jars" { nativeBuildInputs = [ python3 ]; } ''
    python3 -I ${./licences/collect_jars.py} ${keycloakServer} ${jarInventory} \
      ${spdxTexts} "$out" ${lib.escapeShellArgs (lib.attrNames copyleftJars)}
  '';

  crates =
    name: package:
    entry {
      inherit name;
      match = null;
      src = null;
      source = [ ]; # none is copyleft; collect_crates.py refuses one that is
      licence = "permissive, listed per crate";
      extra = runCommand "licences-${name}" { nativeBuildInputs = [ python3 ]; } ''
        python3 -I ${./licences/collect_crates.py} ${package.cargoDeps} ${spdxTexts} "$out"
      '';
    };

  # This repository's own files that say how the images are built.
  recipe = lib.fileset.toSource {
    root = ../.;
    fileset = lib.fileset.unions [
      ../flake.nix
      ../flake.lock
      ../version.json
      ../deploy/helm/keycloak/Chart.yaml
      (lib.fileset.fileFilter (f: !f.hasExt "md") ./.)
    ];
  };

  packages = map entry (
    [
      # --- This repository and the nixpkgs revision that builds everything ---
      {
        name = "victual";
        match = "victual-.*|webcheck\\.c|php-extra-init-.*";
        src = ../LICENSE.md;
        source = [ recipe ];
        licence = "MIT AND BSD-3-Clause";
        spdx = [ "Apache-2.0" ]; # for one of the packages that vendored/ lists
        extra = ./licences/vendored;
      }
      {
        name = "nixpkgs";
        match = "nsswitch\\.conf|passwd|group|fake-nss|ca-certificates|set-java-classpath-hook.*";
        src = "${pkgs.path}/COPYING";
        source = [ pkgs.path ];
        licence = "MIT";
      }

      # --- In every image ---
      { pkg = pkgs.glibc; licence = "LGPL-2.1-or-later"; }
      {
        pkg = pkgs.gcc.cc;
        match = "x?${lib.escapeRegex pkgs.gcc.cc.name}-(lib|libgcc)";
        licence = "GPL-3.0-or-later WITH GCC-exception-3.1";
      }
      {
        name = pkgs.libidn2.name;
        src = pkgs.libidn2.src or (pkgs.callPackage "${pkgs.path}/pkgs/development/libraries/libidn2" { }).src;
        source = [ (pkgs.callPackage "${pkgs.path}/pkgs/development/libraries/libidn2" { }).src ];
        licence = "LGPL-3.0-or-later OR GPL-2.0-or-later";
      }
      { pkg = pkgs.libunistring; licence = "LGPL-3.0-or-later OR GPL-2.0-or-later"; }
      # certdata.txt carries a notice, and not the licence it names.
      { pkg = pkgs.cacert; spdx = [ "MPL-2.0" ]; }

      # --- PHP, nginx and Node ---
      { pkg = pkgs.php85.unwrapped; match = "php-([a-z_-]+-)?${lib.escapeRegex pkgs.php85.version}"; }
      { pkg = pkgs.nginx; }
      { pkg = pkgs.nodejs-slim_24; match = "node-runtime-.*"; }

      # --- Keycloak ---
      { pkg = pkgs.jre_headless; licence = "GPL-2.0-only WITH Classpath-exception-2.0"; }
      {
        name = keycloakServer.name;
        # The release that nixpkgs unpacks is built, not source. Keycloak and most of its jars are
        # under Apache-2.0, which does not ask for source; these are the ones that do.
        src = keycloakServer.src;
        source = lib.attrValues copyleftJars;
        licence = "Apache-2.0; its jars are listed in jars.tsv";
        extra = keycloakJars;
      }

      # --- Linked into binaries ---
      { pkg = pkgs.musl; name = "musl"; match = null; }
      {
        # The Rust standard library, under the first of its two licences.
        name = "rust";
        match = null;
        source = [ ];
        licence = "Apache-2.0 OR MIT";
        spdx = [ "Apache-2.0" ];
      }

      # --- Libraries whose source calls its licence something else ---
      { pkg = pkgs.freetype; texts = [ "docs/FTL.TXT" "docs/GPLv2.TXT" ]; }
      { pkg = pkgs.libselinux; licence = "public domain"; }
    ]
    ++ map (pkg: { inherit pkg; }) (
      with pkgs;
      [
        acl ada brotli bzip2 c-ares curl dav1d gd gdk-pixbuf giflib glib gtest hdrhistogram_c icu73
        icu78 keyutils krb5 lcms2 lerc libaom libargon2 libavif libdeflate libffi libjpeg libpng
        libpq libpsl libssh2 libtiff libuv libvmaf libwebp libxcrypt libxml2 libxslt libyuv
        llhttp lz4 merve nbytes nghttp2 nghttp3 ngtcp2 oniguruma openssl openssl_4_1 pcre2
        publicsuffix-list simdjson simdutf sqlite systemdLibs util-linuxMinimal uvwasi xz zlib zlib-ng
        zstd
      ]
    )
  ) ++ [
    (crates "label-renderer-crates" labelRenderer)
    (crates "label-worker-crates" labelWorker)
  ];

  # One directory of licence texts for each package, so that a new version of one rebuilds one.
  textsOf =
    e:
    runCommand "licences-${e.name}"
      {
        nativeBuildInputs = [
          python3
          lzip
        ];
      }
      ''
        mkdir "$out"
        ${lib.optionalString (e.src != null) ''
          python3 -I ${./licences/collect.py} ${e.src} "$out" ${lib.escapeShellArgs e.texts}
        ''}
        ${lib.concatMapStrings (id: ''
          cp ${spdxTexts}/${id}.txt "$out/${id}.txt"
        '') e.spdx}
        ${lib.optionalString (e.extra != null) ''
          cp -rL --no-preserve=mode ${e.extra}/. "$out/"
        ''}
        if [ -z "$(ls -A "$out")" ]; then
          echo "${e.name}: no licence text in its source. Give nix/licences.nix's entry texts or spdx." >&2
          exit 1
        fi
      '';

  sourceOf =
    e:
    runCommand "source-${e.name}" { nativeBuildInputs = [ zstd ]; } ''
      mkdir "$out"
      ${lib.concatMapStrings (item: ''
        item=${item}
        file=$(basename "$item" | sed -E 's/^([a-z0-9]{32}-)+//')
        # Several unpacked sources are all called "source".
        [ "$file" = source ] && file=${lib.escapeShellArg e.name}
        if [ -d "$item" ]; then
          tar --sort=name --mtime=@1 --owner=0 --group=0 --numeric-owner \
            -cf - -C "$item" . | zstd -q -10 -T0 -o "$out/$file.tar.zst"
        else
          cp -L "$item" "$out/$file"
        fi
      '') e.source}
    '';
in
{
  inherit packages;

  # /share/licenses for one image. `roots` are what its closure is computed from.
  forImage =
    {
      component,
      roots,
      static ? [ ],
    }:
    runCommand "victual-${component}-licences"
      {
        nativeBuildInputs = [ python3 ];
        closure = closureInfo { rootPaths = roots; };
        table = writeText "licences.json" (
          builtins.toJSON (
            map (e: {
              inherit (e) name match licence;
              texts = textsOf e;
            }) packages
          )
        );
        # Text only: a store path here would add its package to the image.
        allowedReferences = [ ];
      }
      ''
        python3 -I ${./licences/assemble.py} "$closure/store-paths" "$table" ${component} \
          ghcr.io/datagen24/victual-sources:${version} "$out/share/licenses" ${lib.escapeShellArgs static}
      '';

  # <package>/<source and patches> for every package above.
  sources = runCommand "victual-sources-${version}" { } ''
    mkdir "$out"
    ${lib.concatMapStrings (e: lib.optionalString (e.source != [ ]) ''
      ln -s ${sourceOf e} "$out/${e.name}"
    '') packages}
    cp ${./licences/SOURCES.md} "$out/README.md"
  '';
}
