# The Keycloak image: Keycloak on a headless JDK, for deploy/helm/keycloak (ADR-0068).
#
# A read-only root, uid 65532 and no shell, like the others. It has the version of its chart, not
# Victual's: see nix/keycloak.nix.
{
  imageLib,
  keycloakServer,
}:

imageLib.build
  {
    component = "keycloak";
    licence = "Apache-2.0 AND GPL-2.0-only WITH Classpath-exception-2.0 AND EPL-2.0";
    version = keycloakServer.imageTag;
  }
  {
    contents = [
      imageLib.passwd
      imageLib.certificates
    ];
    extraCommands = imageLib.scaffold ''
      mkdir -p var/lib/keycloak/data
    '';
    config = imageLib.commonConfig // {
      Entrypoint = keycloakServer.entrypoint;
      WorkingDir = "/tmp";
      ExposedPorts = {
        "8080/tcp" = { };
        "9000/tcp" = { };
      };
    };
  }
