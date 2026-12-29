# Keycloak as an ADR-0013 image runs it: nixpkgs' package, built for PostgreSQL at build time.
#
# Three choices, each against what nixpkgs does by default:
#   - `kc.sh build` runs in the derivation with the options below, so the image starts with
#     `start --optimized` and never writes to its install tree.
#   - bin/ (kc.sh, kcadm.sh: bash scripts) is deleted. The entry point is the java command line
#     kc.sh would run, so no shell is in the closure.
#   - data/ links to /var/lib/keycloak/data, which the runtime mounts writable, because Keycloak
#     writes temporary files under its home directory.
{
  lib,
  keycloak,
  jre_headless,
  writeText,
}:

let
  # The version deploy/keycloak/realm.json is pinned to, and the chart that runs this image. The
  # chart's own version is the image's tag: raise its -r<n> to publish a rebuilt image.
  chart = builtins.readFile ../deploy/helm/keycloak/Chart.yaml;
  field = name: builtins.head (builtins.match ".*\n${name}: \"?([^\"\n]*)\"?\n.*" chart);

  # Build-time options. The database address, credentials, hostname and cache stack are runtime
  # ones, which the chart sets as environment variables.
  confFile = writeText "keycloak.conf" ''
    db=postgres
    health-enabled=true
    cache=ispn
  '';

  package = (keycloak.override { inherit confFile; }).overrideAttrs (old: {
    postInstall = (old.postInstall or "") + ''
      rm -rf $out/bin $out/data
      # PostgreSQL is the only runtime database (ADR-0008), so these two drivers are never loaded.
      # They are GPL-2.0 and LGPL-2.1 (plan 44, recommendation 2).
      rm $out/lib/lib/main/com.mysql.mysql-connector-j-*.jar
      rm $out/lib/lib/main/org.mariadb.jdbc.mariadb-java-client-*.jar
      ln -s /var/lib/keycloak/data $out/data
    '';
    postFixup = ""; # it wrapped the scripts in bin/

    passthru = (old.passthru or { }) // {
      jre = jre_headless;
      imageTag = field "version";
      inherit entrypoint;
      entrypointRoots = [
        package
        jre_headless
      ];
    };
  });

  # What kc.sh 26.8.1 runs for `start --optimized`, with its container heap defaults. Compare with
  # the script when Keycloak is upgraded.
  entrypoint = [
    "${jre_headless}/bin/java"
    "-Dkc.config.built=true"
    "-Djava.util.concurrent.ForkJoinPool.common.threadFactory=io.quarkus.bootstrap.forkjoin.QuarkusForkJoinWorkerThreadFactory"
    "-XX:MetaspaceSize=96M"
    "-XX:MaxMetaspaceSize=256m"
    "-Dfile.encoding=UTF-8"
    "-Dsun.stdout.encoding=UTF-8"
    "-Dsun.err.encoding=UTF-8"
    "-Dstdout.encoding=UTF-8"
    "-Dstderr.encoding=UTF-8"
    "-XX:+ExitOnOutOfMemoryError"
    "-Djava.security.egd=file:/dev/urandom"
    "-XX:+UseG1GC"
    "-XX:FlightRecorderOptions=stackdepth=512"
    "-Djdk.tls.rejectClientInitiatedRenegotiation=true"
    "-XX:MaxRAMPercentage=70"
    "-XX:MinRAMPercentage=70"
    "-XX:InitialRAMPercentage=50"
    "--add-opens=java.base/java.util=ALL-UNNAMED"
    "--add-opens=java.base/java.util.concurrent=ALL-UNNAMED"
    "--add-opens=java.base/java.security=ALL-UNNAMED"
    "--add-opens=java.base/java.lang=ALL-UNNAMED"
    "--enable-native-access=ALL-UNNAMED"
    "-Duser.language=en"
    "-Duser.country=US"
    "-Djava.io.tmpdir=/tmp"
    "-Dkc.home.dir=${package}"
    "-Djboss.server.config.dir=${package}/conf"
    "-Djava.util.logging.manager=org.jboss.logmanager.LogManager"
    "-Dpicocli.disable.closures=true"
    "-Dquarkus-log-max-startup-records=10000"
    "-cp"
    "${package}/lib/quarkus-run.jar"
    "io.quarkus.bootstrap.runner.QuarkusEntryPoint"
    "start"
    "--optimized"
  ];
in
assert lib.assertMsg (keycloak.version == field "appVersion") ''
  nixpkgs has Keycloak ${keycloak.version}, and deploy/helm/keycloak/Chart.yaml says ${field "appVersion"}.
  Upgrade both, realm.json's version and the licence inventory together: nix/README.md, "The Keycloak image".
'';
package
