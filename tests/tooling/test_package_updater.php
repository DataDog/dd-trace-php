<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/PackageUpdater.php';

$failures = 0;

function assertSameValue($expected, $actual, string $label): void
{
    global $failures;
    if ($expected !== $actual) {
        $failures++;
        fwrite(
            STDERR,
            sprintf(
                "FAIL: %s\n  expected: %s\n  actual:   %s\n",
                $label,
                var_export($expected, true),
                var_export($actual, true)
            )
        );
    }
}

$minified = [
    ['version_normalized' => '13.48.0.0', 'require' => ['php' => '^8.3']],
    ['version_normalized' => '13.0.0.0'],
    ['version_normalized' => '12.78.0.0', 'require' => ['php' => '^8.2']],
    ['version_normalized' => '12.77.0.0', 'extra' => '__unset'],
];
$expanded = PackageUpdater::expandMinifiedPackages($minified);
assertSameValue('^8.3', $expanded[1]['require']['php'] ?? null, 'minified entry inherits require.php');
assertSameValue('^8.2', $expanded[3]['require']['php'] ?? null, 'minified entry inherits updated require.php');
assertSameValue(false, array_key_exists('extra', $expanded[3]), 'minified __unset deletes key');

assertSameValue(true, PackageUpdater::satisfiesPhpConstraint('^8.2', '8.2'), 'caret exact minor');
assertSameValue(true, PackageUpdater::satisfiesPhpConstraint('^8.2', '8.4'), 'caret higher minor');
assertSameValue(false, PackageUpdater::satisfiesPhpConstraint('^8.2', '8.1'), 'caret lower minor');
assertSameValue(false, PackageUpdater::satisfiesPhpConstraint('^8.2', '9.0'), 'caret next major');
assertSameValue(true, PackageUpdater::satisfiesPhpConstraint('^7.2.5 || ^8.0', '7.2'), 'caret patch-pinned same minor');
assertSameValue(true, PackageUpdater::satisfiesPhpConstraint('^7.2.5 || ^8.0', '8.5'), 'OR group second branch');
assertSameValue(false, PackageUpdater::satisfiesPhpConstraint('^7.2.5 || ^8.0', '7.1'), 'OR group below floor');
assertSameValue(true, PackageUpdater::satisfiesPhpConstraint('>=8.1 <8.5', '8.4'), 'AND range inside');
assertSameValue(false, PackageUpdater::satisfiesPhpConstraint('>=8.1 <8.5', '8.5'), 'AND range exclusive upper');
assertSameValue(true, PackageUpdater::satisfiesPhpConstraint('>=7.2.5', '7.2'), 'gte patch-pinned minor');
assertSameValue(false, PackageUpdater::satisfiesPhpConstraint('>=7.2.5', '7.2.1'), 'gte rejects lower concrete patch');
assertSameValue(true, PackageUpdater::satisfiesPhpConstraint('7.2.5 - 8.3', '7.2'), 'hyphen range lower patch-pinned minor');
assertSameValue(true, PackageUpdater::satisfiesPhpConstraint('~8.1.0 || ~8.2.0', '8.2'), 'tilde 3-part');
assertSameValue(false, PackageUpdater::satisfiesPhpConstraint('~8.1.0 || ~8.2.0', '8.3'), 'tilde 3-part excludes next minor');
assertSameValue(true, PackageUpdater::satisfiesPhpConstraint('7.4 - 8.3', '8.3'), 'hyphen range inclusive upper minor');
assertSameValue(false, PackageUpdater::satisfiesPhpConstraint('7.4 - 8.3', '8.4'), 'hyphen range excludes next minor');
assertSameValue(true, PackageUpdater::satisfiesPhpConstraint('8.0.*', '8.0'), 'wildcard match');
assertSameValue(false, PackageUpdater::satisfiesPhpConstraint('8.0.*', '8.1'), 'wildcard mismatch');

assertSameValue(
    '12.78.0',
    PackageUpdater::selectCompatibleVersion($minified, ['8.2', '8.3']),
    'selectCompatibleVersion filters out PHP 8.3-only 13.x when PHP 8.2 is tested'
);
assertSameValue(
    '13.48.0',
    PackageUpdater::selectCompatibleVersion($minified, ['8.3', '8.4']),
    'selectCompatibleVersion selects 13.x when all tested PHPs are >= 8.3'
);
assertSameValue(
    null,
    PackageUpdater::selectCompatibleVersion($minified, ['8.1', '8.2']),
    'selectCompatibleVersion returns null when no version supports floor'
);

$missingThrew = false;
try {
    PackageUpdater::parseTestedPhpVersions('/nonexistent/Makefile');
} catch (\RuntimeException $e) {
    $missingThrew = true;
}
assertSameValue(true, $missingThrew, 'parseTestedPhpVersions throws on unreadable Makefile');

$tmpDir = sys_get_temp_dir() . '/dd_package_updater_test_' . bin2hex(random_bytes(6));
mkdir($tmpDir . '/tests/Integrations/Alpha/Latest', 0777, true);
mkdir($tmpDir . '/tests/Integrations/Demo/Latest', 0777, true);
try {
    file_put_contents(
        $tmpDir . '/Makefile',
        <<<'MAKE'
TEST_INTEGRATIONS_80 :=

TEST_INTEGRATIONS_81 := \
	test_integrations_alpha_latest \
	# test_integrations_commented \
	test_integrations_demo_latest

TEST_INTEGRATIONS_82 := test_integrations_demo_latest

test_integrations_alpha_latest: tests/Integrations/Alpha/Latest/composer.lock-php
	echo alpha

test_integrations_demo_latest: tests/Integrations/Demo/Latest/composer.lock-php
	echo demo
MAKE
    );

    $parsed = PackageUpdater::parseTestedPhpVersions($tmpDir . '/Makefile');
    assertSameValue(
        ['8.1'],
        $parsed['tests/Integrations/Alpha/Latest'] ?? null,
        'parseTestedPhpVersions keeps targets before mid-list comment and ignores empty preceding assignment'
    );
    assertSameValue(
        ['8.1', '8.2'],
        $parsed['tests/Integrations/Demo/Latest'] ?? null,
        'parseTestedPhpVersions keeps targets after mid-list commented backslash line'
    );

    $composerFile = $tmpDir . '/tests/Integrations/Demo/Latest/composer.json';
    $fetchCount = 0;
    $fakeFetcher = static function (string $library) use (&$fetchCount): array {
        $fetchCount++;
        return [
            'packages' => [
                $library => [
                    ['version_normalized' => '5.4.6.0', 'require' => ['php' => '>=8.2']],
                    ['version_normalized' => '5.2.18.0', 'require' => ['php' => '>=8.1']],
                    ['version_normalized' => '5.2.8.0'],
                ],
            ],
        ];
    };

    file_put_contents($composerFile, json_encode(['require' => ['vendor/demo' => '5.2.8']], JSON_PRETTY_PRINT) . "\n");
    $updater = new PackageUpdater($tmpDir, $fakeFetcher);
    $updater->updatePackageVersion('vendor/demo', $composerFile);
    $updater->updatePackageVersion('vendor/demo', $composerFile);
    $updated = json_decode((string)file_get_contents($composerFile), true);
    assertSameValue('5.2.18', $updated['require']['vendor/demo'] ?? null, 'updates to highest PHP-8.1-compatible version');
    assertSameValue(1, $fetchCount, 'memoizes Packagist responses per library');

    file_put_contents($composerFile, json_encode(['require' => ['vendor/demo' => '8.0.*']], JSON_PRETTY_PRINT) . "\n");
    $updater->updatePackageVersion('vendor/demo', $composerFile);
    $keptWildcard = json_decode((string)file_get_contents($composerFile), true);
    assertSameValue('8.0.*', $keptWildcard['require']['vendor/demo'] ?? null, 'preserves minor-wildcard pin');

    file_put_contents($composerFile, json_encode(['require' => ['vendor/demo' => '^13.0']], JSON_PRETTY_PRINT) . "\n");
    $updater->updatePackageVersion('vendor/demo', $composerFile);
    $keptCaret = json_decode((string)file_get_contents($composerFile), true);
    assertSameValue('^13.0', $keptCaret['require']['vendor/demo'] ?? null, 'preserves caret range constraint');

    file_put_contents($composerFile, json_encode(['require' => ['vendor/demo' => '5.3.0']], JSON_PRETTY_PRINT) . "\n");
    $updater->updatePackageVersion('vendor/demo', $composerFile);
    $keptHigher = json_decode((string)file_get_contents($composerFile), true);
    assertSameValue('5.3.0', $keptHigher['require']['vendor/demo'] ?? null, 'does not downgrade pinned version');

    $incompatibleFetcher = static fn(string $library): array => [
        'packages' => [
            $library => [
                ['version_normalized' => '6.0.0.0', 'require' => ['php' => '>=8.3']],
            ],
        ],
    ];
    file_put_contents($composerFile, json_encode(['require' => ['vendor/demo' => '5.2.8']], JSON_PRETTY_PRINT) . "\n");
    $skipUpdater = new PackageUpdater($tmpDir, $incompatibleFetcher);
    $skipUpdater->updatePackageVersion('vendor/demo', $composerFile);
    $keptIncompatible = json_decode((string)file_get_contents($composerFile), true);
    assertSameValue('5.2.8', $keptIncompatible['require']['vendor/demo'] ?? null, 'skips without throwing when no release satisfies all tested PHP versions');
    assertSameValue([], $skipUpdater->getErrors(), 'skip produces zero fatal errors');

    file_put_contents($tmpDir . '/tests/Integrations/Demo/Latest/OneTest.php', "<?php\n");
    file_put_contents($tmpDir . '/tests/Integrations/Demo/Latest/TwoTest.php', "<?php\n");
    file_put_contents($composerFile, json_encode(['require' => ['vendor/demo' => '5.2.8']], JSON_PRETTY_PRINT) . "\n");
    $runFetchCount = 0;
    $runFetcher = static function (string $library) use (&$runFetchCount): array {
        $runFetchCount++;
        return [
            'packages' => [
                $library => [
                    ['version_normalized' => '5.2.18.0', 'require' => ['php' => '>=8.1']],
                ],
            ],
        ];
    };
    $runUpdater = new PackageUpdater($tmpDir, $runFetcher);
    ob_start();
    $runUpdater->run();
    ob_end_clean();
    $runUpdated = json_decode((string)file_get_contents($composerFile), true);
    assertSameValue('5.2.18', $runUpdated['require']['vendor/demo'] ?? null, 'run scans repoRoot instead of __DIR__');
    assertSameValue(1, $runFetchCount, 'run deduplicates multiple Test files sharing one composer.json');
} finally {
    @unlink($tmpDir . '/tests/Integrations/Demo/Latest/OneTest.php');
    @unlink($tmpDir . '/tests/Integrations/Demo/Latest/TwoTest.php');
    @unlink($tmpDir . '/tests/Integrations/Demo/Latest/composer.json');
    @rmdir($tmpDir . '/tests/Integrations/Demo/Latest');
    @rmdir($tmpDir . '/tests/Integrations/Demo');
    @rmdir($tmpDir . '/tests/Integrations/Alpha/Latest');
    @rmdir($tmpDir . '/tests/Integrations/Alpha');
    @rmdir($tmpDir . '/tests/Integrations');
    @rmdir($tmpDir . '/tests');
    @unlink($tmpDir . '/Makefile');
    @rmdir($tmpDir);
}

$repoParsed = PackageUpdater::parseTestedPhpVersions(dirname(__DIR__, 2) . '/Makefile');
assertSameValue(true, in_array('8.1', $repoParsed['tests/Frameworks/CakePHP/Latest'] ?? [], true), 'real Makefile maps CakePHP Latest to PHP 8.1');
assertSameValue(true, in_array('8.2', $repoParsed['tests/Frameworks/Laravel/Latest'] ?? [], true), 'real Makefile maps Laravel Latest to PHP 8.2');

if ($failures > 0) {
    fwrite(STDERR, "$failures assertion(s) failed.\n");
    exit(1);
}

echo "All PackageUpdater tests passed.\n";
