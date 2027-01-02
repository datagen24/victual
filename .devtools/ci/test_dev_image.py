"""Check the development image inputs before the container build."""
from pathlib import Path
import unittest


class DevelopmentImageTest(unittest.TestCase):
    dockerfile = (Path(__file__).resolve().parents[2] / "Dockerfile").read_text()

    def test_php_and_composer_use_immutable_image_indexes(self):
        self.assertRegex(self.dockerfile, r"(?m)^FROM php:\d+\.\d+\.\d+-[\w-]+@sha256:[0-9a-f]{64} AS dev$")
        self.assertRegex(self.dockerfile, r"(?m)^COPY --from=composer:\d+\.\d+\.\d+@sha256:[0-9a-f]{64} ")

    def test_composer_checks_the_actual_php_runtime(self):
        install = self.dockerfile.replace("\\\n", " ").split("RUN composer install", 1)[1].splitlines()[0]
        self.assertNotIn("--ignore-platform-req", install)
