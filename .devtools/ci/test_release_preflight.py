"""Release preflights must refuse unpublished images and temporary database readiness."""
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

import yaml

ROOT = Path(__file__).resolve().parents[2]


class ReleasePreflightTest(unittest.TestCase):
    def test_k3s_applies_only_after_every_image_is_available(self):
        for missing in (True, False):
            with self.subTest(missing=missing), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                (root / 'kubectl').write_text('''#!/bin/sh
if [ "$1" = kustomize ]; then
  printf '  image: registry/app:1\n  image: registry/web:1\n'
else
  echo applied >> "$CALLS"
  cat "$3" >> "$CALLS"
fi
''')
                (root / 'docker').write_text('''#!/bin/sh
echo "$3" >> "$CALLS"
[ "$MISSING" != yes ] || [ "$3" != registry/web:1 ]
''')
                for name in ('kubectl', 'docker'):
                    (root / name).chmod(0o755)
                env = dict(os.environ, PATH=f'{root}:{os.environ["PATH"]}',
                           CALLS=str(root / 'calls'), MISSING='yes' if missing else 'no')
                result = subprocess.run(['bash', str(ROOT / 'deploy/k3s/apply.sh')],
                                        env=env, capture_output=True, text=True)
                calls = (root / 'calls').read_text()
                self.assertIn('registry/app:1', calls)
                self.assertIn('registry/web:1', calls)
                self.assertEqual('applied' in calls, not missing)
                self.assertEqual(result.returncode == 0, not missing)

    def readiness_probe(self, script, never_ready=False):
        with tempfile.TemporaryDirectory() as directory:
            env = dict(os.environ, PROBE_COUNT=str(Path(directory) / 'count'),
                       NEVER_READY='yes' if never_ready else 'no')
            # The initialization server accepts Unix sockets, then shuts down.
            # TCP stays closed until the final server starts on the second poll.
            mock = '''
sleep() { :; }
docker() {
  if [ "$1" = run ]; then return 0; fi
  count=0
  if [ -f "$PROBE_COUNT" ]; then read -r count < "$PROBE_COUNT"; fi
  count=$((count + 1)); echo "$count" > "$PROBE_COUNT"
  if [ "$NEVER_READY" = yes ]; then return 2; fi
  case " $* " in
    *" -h 127.0.0.1 "*) [ "$count" -ge 2 ] ;;
    *) [ "$count" -eq 1 ] ;;
  esac
}
'''
            return subprocess.run(['bash', '-e', '-c', mock + script], env=env,
                                  capture_output=True, text=True, timeout=5).returncode

    def test_nix_waits_past_temporary_postgres_server(self):
        workflow = yaml.safe_load((ROOT / '.github/workflows/nix.yml').read_text())
        script = next(step['run'] for step in workflow['jobs']['flake']['steps']
                      if step.get('name') == 'Start PostgreSQL')
        self.assertEqual(self.readiness_probe(script), 0)
        self.assertNotEqual(self.readiness_probe(script, never_ready=True), 0)
        # Negative control reproduces the old socket probe's early success/final failure.
        old_socket_probe = script.replace(' -h 127.0.0.1', '')
        self.assertNotEqual(self.readiness_probe(old_socket_probe), 0)


class ReleaseDigestTest(unittest.TestCase):
    """Exercise the publication steps without a registry or credentials."""

    image = 'sha256:' + 'a' * 64
    chart = 'sha256:' + 'b' * 64
    keycloak = 'sha256:' + 'c' * 64

    def run_step(self, step_id, **overrides):
        workflow = yaml.safe_load((ROOT / '.github/workflows/release.yml').read_text())
        script = next(step['run'] for step in workflow['jobs']['publish']['steps']
                      if step.get('id') == step_id)
        # Helm writes the OCI pull digest to stderr and the chart metadata to stdout.
        mock = r'''
docker() {
  if [ "$3" = inspect ]; then printf '%s\n' "$MANIFEST"; fi
}
helm() {
  case "$1" in
    registry) cat >/dev/null ;;
    package) mkdir -p chart
      if [ "${2##*/}" = victual ]; then touch "chart/victual-$VERSION.tgz"
      else touch "chart/keycloak-$KEYCLOAK_TAG.tgz"; fi ;;
    push) echo "Pushed: $2" >&2
      if [[ $2 == chart/victual-* ]]; then echo "$PUSH" >&2
      else echo "$KEYCLOAK" >&2; fi ;;
    show) if [ "$PUBLISHED" = no ]; then echo 'not found' >&2; return 1; fi
      echo 'Pulled: registry/charts/keycloak' >&2
      echo "$KEYCLOAK" >&2
      echo 'name: keycloak' ;;
    *) return 1 ;;
  esac
}
'''
        with tempfile.TemporaryDirectory() as directory:
            output = Path(directory) / 'output'
            output.touch()
            env = dict(PATH=os.environ['PATH'], GITHUB_OUTPUT=str(output), GITHUB_ACTOR='test',
                       GHCR_TOKEN='placeholder', REGISTRY='registry', VERSION='0.6.0',
                       KEYCLOAK_TAG='26.8.1-r1', KEYCLOAK_PUBLISHED='yes',
                       MANIFEST='{"digest":"' + self.image + '"}', PUBLISHED='yes',
                       PUSH='Digest: ' + self.chart, KEYCLOAK='Digest: ' + self.keycloak)
            env.update(overrides)
            result = subprocess.run(['bash', '-c', mock + script], cwd=directory,
                                    env=env, capture_output=True, text=True, timeout=10)
            return result, output.read_text()

    def test_image_manifest_requires_one_digest(self):
        result, output = self.run_step('manifest')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn(f'registry/victual-app:0.6.0@{self.image}\n', output)
        for manifest in ('{}', '{"digest":"sha256:bad"}', '{"digest":"' + self.image + '"}\n{}'):
            with self.subTest(manifest=manifest):
                result, output = self.run_step('manifest', MANIFEST=manifest)
                self.assertNotEqual(result.returncode, 0)
                self.assertEqual(output, '')

    def test_charts_include_their_own_digests_on_first_publication_and_reuse(self):
        for published in ('yes', 'no'):
            with self.subTest(published=published):
                result, output = self.run_step('chart', PUBLISHED=published)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(output, f'chart=oci://registry/charts/victual:0.6.0@{self.chart}\n'
                                 f'keycloak-chart=oci://registry/charts/keycloak:26.8.1-r1@{self.keycloak}\n')

    def test_chart_push_and_lookup_reject_missing_malformed_and_duplicate_digests(self):
        for source in ('PUSH', 'KEYCLOAK'):
            for value in ('', 'Digest: sha256:bad', f'Digest: {self.chart}\nDigest: {self.chart}'):
                with self.subTest(source=source, value=value):
                    result, output = self.run_step('chart', **{source: value})
                    self.assertNotEqual(result.returncode, 0)
                    self.assertNotIn('keycloak-chart=', output)


if __name__ == '__main__':
    unittest.main()
