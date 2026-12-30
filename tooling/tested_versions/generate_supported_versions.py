#!/usr/bin/env python3
"""Write supported_versions.json for the one-pipeline generate-supported-versions job.

The job runs this script, checks that supported_versions.json exists at the
repository root, then validates it and uploads it to the APM Integrations
Portal. The input is aggregated_tested_versions_by_runtime.json, which the
"aggregate tested versions" job keeps up to date
(tooling/tested_versions/create_or_update_supported_versions_pr.sh).

Uses only the standard library: the one-pipeline packaging image has no PHP.
"""

import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
INPUT_PATH = ROOT / "aggregated_tested_versions_by_runtime.json"
OUTPUT_PATH = ROOT / "supported_versions.json"

# Tested library (Composer package, or ext-* for a PHP extension) -> integration name.
# Integration names match the APM Integrations Portal (dd-trace-php-<name>).
INTEGRATIONS = {
    "cakephp/cakephp": "cakephp",
    "drupal/drupal": "drupal",
    "elasticsearch/elasticsearch": "elasticsearch",
    "ext-PDO": "pdo",
    "ext-curl": "curl",
    "ext-memcache": "memcache",
    "ext-memcached": "memcached",
    "ext-mysqli": "mysqli",
    "ext-pcntl": "pcntl",
    "ext-rdkafka": "kafka",
    "ext-redis": "phpredis",
    "ext-sqlsrv": "sqlsrv",
    "ext-swoole": "swoole",
    "google/cloud-spanner": "google-spanner",
    "guzzlehttp/guzzle": "guzzle",
    "laminas-api-tools/api-tools": "laminas",
    "laminas/laminas-log": "logs",
    "laminas/laminas-mvc": "laminas",
    "laravel/framework": "laravel",
    "laravel/lumen-framework": "lumen",
    "laravel/octane": "laravel",
    "magento/magento2": "magento",
    "mongodb/mongodb": "mongodb",
    "monolog/monolog": "logs",
    "nette/application": "nette",
    "openai-php/client": "openai",
    "php-amqplib/php-amqplib": "amqp",
    "predis/predis": "predis",
    "ratchet/pawl": "ratchet",
    "shardj/zf1-future": "zend-framework",
    "slim/slim": "slim",
    "spiral/roadrunner": "roadrunner",
    "symfony/console": "symfony",
    "symfony/framework-bundle": "symfony",
    "symfony/messenger": "symfony-messenger",
    "wordpress": "wordpress",
    "yiisoft/yii2": "yii",
    "zendframework/zf1": "zend-framework",
}

# Extensions bundled with PHP report the PHP version as their own version, so they
# have no independent package version: any version is supported on each tested PHP.
BUNDLED_EXTENSIONS = {"ext-PDO", "ext-curl", "ext-mysqli", "ext-pcntl"}


def version_key(version):
    """Sort key comparing numeric parts numerically ("8.10" after "8.9")."""
    return [(0, int(part), "") if part.isdigit() else (1, 0, part) for part in re.split(r"[.\-+]", version)]


def sort_versions(versions):
    return sorted(set(versions), key=version_key)


def build_versions(library, tested_by_runtime):
    if library in BUNDLED_EXTENSIONS:
        return [{"testedRuntimes": {"php": sort_versions(tested_by_runtime)}, "supportedRange": "*", "tested": []}]

    # The oldest tested version is the lower bound. There is no upper bound: the
    # newest tested version is not a known incompatibility.
    oldest = sort_versions(v for versions in tested_by_runtime.values() for v in versions)[0]
    supported_range = f">={oldest}"

    # PHP versions that tested the same library versions share one entry.
    groups = {}
    for runtime, versions in tested_by_runtime.items():
        groups.setdefault(tuple(sort_versions(versions)), []).append(runtime)
    entries = [
        {"testedRuntimes": {"php": sort_versions(runtimes)}, "supportedRange": supported_range, "tested": list(tested)}
        for tested, runtimes in groups.items()
    ]
    return sorted(entries, key=lambda entry: version_key(entry["testedRuntimes"]["php"][0]))


def generate(data):
    unmapped = sorted(set(data) - set(INTEGRATIONS))
    if unmapped:
        raise SystemExit(
            f"{INPUT_PATH.name} has libraries with no integration in {Path(__file__).name}: "
            f"{', '.join(unmapped)}. Add them to INTEGRATIONS."
        )
    entries = [
        {
            "libraryName": library,
            "integrationName": INTEGRATIONS[library],
            "autoInstrumented": True,
            "versions": build_versions(library, tested_by_runtime),
        }
        for library, tested_by_runtime in data.items()
        if tested_by_runtime
    ]
    return sorted(entries, key=lambda entry: (entry["integrationName"], entry["libraryName"]))


def main():
    if not INPUT_PATH.exists():
        print(f"{INPUT_PATH} not found: the aggregate tested versions job has not produced it yet.", file=sys.stderr)
        return 1
    entries = generate(json.loads(INPUT_PATH.read_text(encoding="utf-8")))
    OUTPUT_PATH.write_text(json.dumps(entries, indent=2) + "\n", encoding="utf-8")
    print(f"Wrote {len(entries)} entries to {OUTPUT_PATH}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
