"""The source-file prototype needs the roles and ledger generator used in ADR-0060."""
from pathlib import Path
import unittest

import yaml


ROOT = Path(__file__).resolve().parents[2]
SPIKE = '.devtools/spikes/adr0060-source-files'


class SourceFileSpikeTest(unittest.TestCase):
    def test_both_jobs_use_the_application_from_the_recorded_merge(self):
        workflow = yaml.safe_load((ROOT / '.github/workflows/spike-adr0060.yml').read_text())
        # The evidence records a temporary merge with the spike. Its first parent
        # contains the application, through migration 0321.
        self.assertEqual(workflow['env']['SPIKE_APPLICATION'],
                         '244ada84d43ec5764cb335fccd88512bef1c7674')
        self.assertEqual(workflow['defaults']['run']['working-directory'], 'baseline')
        for job_name in ('pass', 'rehearsal'):
            job = workflow['jobs'][job_name]
            self.assertEqual(job['strategy']['matrix']['postgres'], ['15', '16'])
            checkout, prepare = job['steps'][:2]
            self.assertEqual(checkout['with']['fetch-depth'], 0)
            self.assertEqual(prepare['working-directory'], '.')
            self.assertIn('git worktree add --detach baseline "$SPIKE_APPLICATION"', prepare['run'])
            self.assertIn(f'cp -R {SPIKE} baseline/.devtools/spikes/', prepare['run'])
            self.assertNotIn('SPIKE_COMMIT', str(job))

    def test_rehearsal_starts_at_the_recorded_source(self):
        workflow = yaml.safe_load((ROOT / '.github/workflows/spike-adr0060.yml').read_text())
        for version in (15, 16):
            evidence = (ROOT / SPIKE / f'results-rehearsal-small-pg{version}.txt').read_text()
            self.assertIn(f"source: v0.2.0-MVP {workflow['env']['SPIKE_SOURCE']}", evidence)
        self.assertIn('git worktree add --detach "$RUNNER_TEMP/v020" "$SPIKE_SOURCE"',
                      str(workflow['jobs']['rehearsal']['steps']))


if __name__ == '__main__':
    unittest.main()
