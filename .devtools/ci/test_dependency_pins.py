"""Keep workflow actions and the development coverage driver reproducible."""
from pathlib import Path
import unittest

import yaml

ROOT = Path(__file__).resolve().parents[2]


class DependencyPinsTest(unittest.TestCase):
    def test_remote_actions_and_reusable_workflows_use_commit_ids(self):
        workflows = ROOT / '.github/workflows'
        for path in sorted(workflows.iterdir()):
            if path.suffix not in ('.yml', '.yaml'):
                continue
            for name, job in yaml.safe_load(path.read_text())['jobs'].items():
                for entry in (job, *job.get('steps', [])):
                    action = entry.get('uses')
                    if action and not action.startswith('./'):
                        with self.subTest(workflow=path.name, job=name, action=action):
                            self.assertRegex(action, r'@[0-9a-f]{40}$')

    def test_request_timing_replays_the_recorded_application(self):
        workflow = yaml.safe_load((ROOT / '.github/workflows/spike-adr0062.yml').read_text())
        job = workflow['jobs']['requests']
        baseline = next(step['with']['ref'] for step in job['steps']
                        if step.get('with', {}).get('path') == 'baseline')
        timing = ROOT / '.devtools/spikes/adr0062-tracing/request-timing'
        for version in (15, 16):
            evidence = (timing / f'results-pg{version}.txt').read_text()
            self.assertIn(f'commit: {baseline} (with prologue.patch applied', evidence)
        self.assertEqual(job['defaults']['run']['working-directory'], 'baseline')
        self.assertNotIn('SPIKE_COMMIT', str(job))

    def test_development_image_installs_an_exact_pcov_version(self):
        self.assertRegex((ROOT / 'Dockerfile').read_text(),
                         r'\bpecl install pcov-\d+\.\d+\.\d+(?=\s|$)')


if __name__ == '__main__':
    unittest.main()
