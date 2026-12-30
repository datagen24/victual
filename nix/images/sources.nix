# victual-sources: the source of what the other images contain (plan 44, recommendation 4).
#
# An image so that it is published to the same registry, by the same steps, as the images it belongs
# to. It has no entry point. nix/README.md, "Licences and source", shows how to unpack it.
{
  dockerTools,
  imageLib,
  licences,
  version,
}:

dockerTools.streamLayeredImage (
  imageLib.common
  // {
    name = "victual-sources";
    # Copied, not linked, so that `docker cp` finds files.
    extraCommands = ''
      mkdir sources
      cp -rL --no-preserve=mode ${licences.sources}/. sources/
    '';
    # A runtime needs a command to create a container from an image, even one it never starts.
    config = {
      Cmd = [ "/sources" ];
      Labels = imageLib.labels {
        component = "sources";
        licence = "NOASSERTION";
        inherit version;
      };
    };
  }
)
