"""Tests for generate_supported_versions.py: python3 -m unittest discover -s tooling/tested_versions"""

import unittest

import generate_supported_versions as generator


class GenerateTest(unittest.TestCase):
    def test_groups_php_versions_that_tested_the_same_versions(self):
        [entry] = generator.generate({"guzzlehttp/guzzle": {"8.3": ["7.10.0"], "7.4": ["6.5.8"], "8.10": ["7.10.0"]}})
        self.assertEqual(entry["integrationName"], "guzzle")
        self.assertTrue(entry["autoInstrumented"])
        self.assertEqual(entry["versions"], [
            {"testedRuntimes": {"php": ["7.4"]}, "supportedRange": ">=6.5.8", "tested": ["6.5.8"]},
            {"testedRuntimes": {"php": ["8.3", "8.10"]}, "supportedRange": ">=6.5.8", "tested": ["7.10.0"]},
        ])

    def test_bundled_extension_is_versioned_by_php(self):
        [entry] = generator.generate({"ext-curl": {"8.3": ["8.3.20"], "7.0": ["7.0.33"]}})
        self.assertEqual(entry["versions"], [{"testedRuntimes": {"php": ["7.0", "8.3"]}, "supportedRange": "*", "tested": []}])

    def test_unmapped_library_fails(self):
        with self.assertRaises(SystemExit) as raised:
            generator.generate({"acme/unknown": {"8.3": ["1.0.0"]}})
        self.assertIn("acme/unknown", str(raised.exception))

    def test_sorted_by_integration_then_library(self):
        entries = generator.generate({
            "symfony/framework-bundle": {"8.3": ["7.3.3"]},
            "monolog/monolog": {"8.3": ["3.9.0"]},
            "laminas/laminas-log": {"8.3": ["2.17.1"]},
        })
        self.assertEqual([(e["integrationName"], e["libraryName"]) for e in entries], [
            ("logs", "laminas/laminas-log"), ("logs", "monolog/monolog"), ("symfony", "symfony/framework-bundle"),
        ])


if __name__ == "__main__":
    unittest.main()
