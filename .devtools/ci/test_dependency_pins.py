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

    def test_development_image_installs_an_exact_pcov_version(self):
        self.assertRegex((ROOT / 'Dockerfile').read_text(),
                         r'\bpecl install pcov-\d+\.\d+\.\d+(?=\s|$)')


if __name__ == '__main__':
    unittest.main()
