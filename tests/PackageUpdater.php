<?php

declare(strict_types=1);

class PackageUpdater
{
    private const PACKAGIST_API_URL = 'https://repo.packagist.org/p2/%s.json';

    private string $repoRoot;
    private array $testedPhpVersionsByDir;
    private $packagistFetcher;
    private array $packagistCache = [];
    private array $processedPairs = [];
    private array $updates = [];
    private array $errors = [];
    private array $skipped = [];

    public function __construct(?string $repoRoot = null, ?callable $packagistFetcher = null)
    {
        $this->repoRoot = rtrim($repoRoot ?? dirname(__DIR__), '/');
        $this->packagistFetcher = $packagistFetcher;
        $this->testedPhpVersionsByDir = self::parseTestedPhpVersions($this->repoRoot . '/Makefile');
    }

    public function run(): void
    {
        try {
            $files = $this->findTestFiles();
            foreach ($files as $file) {
                $this->processFile($file);
            }
            $this->displaySummary();
        } catch (Throwable $e) {
            echo "Fatal error: " . $e->getMessage() . "\n";
            exit(1);
        }
    }

    public function getUpdates(): array
    {
        return $this->updates;
    }

    public function getSkipped(): array
    {
        return $this->skipped;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }

    public static function parseTestedPhpVersions(string $makefilePath): array
    {
        if (!is_readable($makefilePath)) {
            throw new \RuntimeException("Could not read Makefile at $makefilePath");
        }

        $makefile = file_get_contents($makefilePath);
        if (!is_string($makefile)) {
            throw new \RuntimeException("Could not read Makefile at $makefilePath");
        }

        $withoutComments = preg_replace('/^[ \t]*#.*\r?\n?/m', '', $makefile);
        if (!is_string($withoutComments)) {
            throw new \RuntimeException("Failed to preprocess Makefile at $makefilePath");
        }

        $joined = preg_replace("/\\\\\r?\n/", ' ', $withoutComments);
        if (!is_string($joined)) {
            throw new \RuntimeException("Failed to join Makefile continuations at $makefilePath");
        }

        $targetToVersions = [];
        if (preg_match_all('/^TEST_(?:INTEGRATIONS|WEB)_(\d)(\d+)[ \t]*:=[ \t]*(.+)$/m', $joined, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $phpVersion = "{$m[1]}.{$m[2]}";
                $line = preg_replace('/#.*$/', '', $m[3]);
                if (preg_match_all('/\btest_(?:integrations|web)_[a-z0-9_]+\b/', $line, $targets)) {
                    foreach ($targets[0] as $target) {
                        $targetToVersions[$target][$phpVersion] = true;
                    }
                }
            }
        }

        $dirToVersions = [];
        if (preg_match_all('/^(test_(?:integrations|web)_[a-z0-9_]+)[ \t]*:([^=\n].*)$/m', $joined, $rules, PREG_SET_ORDER)) {
            foreach ($rules as $rule) {
                $target = $rule[1];
                if (!isset($targetToVersions[$target])) {
                    continue;
                }
                if (preg_match_all('#\b(tests/[^\s:]+)/composer\.lock-php#', $rule[2], $paths)) {
                    foreach ($paths[1] as $dir) {
                        foreach (array_keys($targetToVersions[$target]) as $phpVersion) {
                            $dirToVersions[$dir][$phpVersion] = true;
                        }
                    }
                }
            }
        }

        if ($dirToVersions === []) {
            throw new \RuntimeException("Parsed zero tested composer directories from $makefilePath");
        }

        $result = [];
        foreach ($dirToVersions as $dir => $versionsMap) {
            $versions = array_keys($versionsMap);
            usort($versions, 'version_compare');
            $result[$dir] = $versions;
        }

        return $result;
    }

    public static function expandMinifiedPackages(array $entries): array
    {
        $expanded = [];
        $previous = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $merged = $previous;
            foreach ($entry as $key => $value) {
                if ($value === '__unset') {
                    unset($merged[$key]);
                } else {
                    $merged[$key] = $value;
                }
            }
            $expanded[] = $merged;
            $previous = $merged;
        }
        return $expanded;
    }

    public static function satisfiesPhpConstraint(string $constraint, string $phpMinorVersion): bool
    {
        $constraint = trim($constraint);
        if ($constraint === '' || $constraint === '*') {
            return true;
        }

        $parts = explode('.', $phpMinorVersion);
        $patch = isset($parts[2]) ? (int)$parts[2] : 999;
        $concrete = sprintf('%d.%d.%d', (int)($parts[0] ?? 0), (int)($parts[1] ?? 0), $patch);

        $orGroups = preg_split('/\s*\|\|?\s*/', $constraint);
        if ($orGroups === false) {
            return false;
        }

        foreach ($orGroups as $group) {
            $group = trim($group);
            if ($group === '') {
                continue;
            }
            if (self::satisfiesAndGroup($group, $concrete)) {
                return true;
            }
        }

        return false;
    }

    private static function satisfiesAndGroup(string $group, string $concrete): bool
    {
        if (preg_match('/^v?(\d+(?:\.\d+)*)\s+-\s+v?(\d+(?:\.\d+)*)$/', $group, $m)) {
            $low = self::padVersion($m[1]);
            $highParts = self::parseVersionParts($m[2]);
            if (count($highParts) === 1) {
                $upperExclusive = ($highParts[0] + 1) . '.0.0';
                return version_compare($concrete, $low, '>=') && version_compare($concrete, $upperExclusive, '<');
            }
            if (count($highParts) === 2) {
                $upperExclusive = $highParts[0] . '.' . ($highParts[1] + 1) . '.0';
                return version_compare($concrete, $low, '>=') && version_compare($concrete, $upperExclusive, '<');
            }
            return version_compare($concrete, $low, '>=') && version_compare($concrete, self::padVersion($m[2]), '<=');
        }

        $normalized = preg_replace('/(>=|<=|!=|==|>|<|=|\^|~)\s+/', '$1', $group);
        $tokens = preg_split('/[\s,]+/', trim((string)$normalized));
        if ($tokens === false || $tokens === []) {
            return false;
        }

        foreach ($tokens as $token) {
            $token = trim($token);
            if ($token === '' || $token === '*') {
                continue;
            }
            if (!self::satisfiesSingleToken($token, $concrete)) {
                return false;
            }
        }

        return true;
    }

    private static function satisfiesSingleToken(string $token, string $concrete): bool
    {
        $token = preg_replace('/@[a-z0-9.-]+$/i', '', $token) ?? $token;

        if (str_starts_with($token, '^')) {
            $ver = substr($token, 1);
            $parts = self::parseVersionParts($ver);
            $low = self::padVersion($ver);
            if (($parts[0] ?? 0) > 0) {
                $upper = ($parts[0] + 1) . '.0.0';
            } elseif (count($parts) >= 2 && $parts[1] > 0) {
                $upper = '0.' . ($parts[1] + 1) . '.0';
            } else {
                $upper = '0.0.' . (($parts[2] ?? 0) + 1);
            }
            return version_compare($concrete, $low, '>=') && version_compare($concrete, $upper, '<');
        }

        if (str_starts_with($token, '~')) {
            $ver = substr($token, 1);
            $parts = self::parseVersionParts($ver);
            $low = self::padVersion($ver);
            if (count($parts) <= 2) {
                $upper = (($parts[0] ?? 0) + 1) . '.0.0';
            } else {
                $upper = $parts[0] . '.' . ($parts[1] + 1) . '.0';
            }
            return version_compare($concrete, $low, '>=') && version_compare($concrete, $upper, '<');
        }

        if (preg_match('/^v?(\d+(?:\.\d+)*)\.[*xX]$/', $token, $m)) {
            $parts = self::parseVersionParts($m[1]);
            $low = self::padVersion($m[1]);
            if (count($parts) === 1) {
                $upper = ($parts[0] + 1) . '.0.0';
            } else {
                $upper = $parts[0] . '.' . ($parts[1] + 1) . '.0';
            }
            return version_compare($concrete, $low, '>=') && version_compare($concrete, $upper, '<');
        }

        if (preg_match('/^(>=|<=|!=|==|>|<|=)v?(\d+(?:\.\d+)*)/', $token, $m)) {
            $op = $m[1] === '=' ? '==' : $m[1];
            $target = self::padVersion($m[2]);
            return version_compare($concrete, $target, $op);
        }

        if (preg_match('/^v?(\d+(?:\.\d+)*)$/', $token, $m)) {
            $parts = self::parseVersionParts($m[1]);
            $low = self::padVersion($m[1]);
            if (count($parts) === 1) {
                $upper = ($parts[0] + 1) . '.0.0';
                return version_compare($concrete, $low, '>=') && version_compare($concrete, $upper, '<');
            }
            if (count($parts) === 2) {
                $upper = $parts[0] . '.' . ($parts[1] + 1) . '.0';
                return version_compare($concrete, $low, '>=') && version_compare($concrete, $upper, '<');
            }
            return version_compare($concrete, $low, '==');
        }

        return false;
    }

    private static function parseVersionParts(string $version): array
    {
        $clean = ltrim($version, 'vV');
        $clean = preg_replace('/[^0-9.].*$/', '', $clean) ?? $clean;
        return array_map('intval', explode('.', $clean));
    }

    private static function padVersion(string $version): string
    {
        $parts = self::parseVersionParts($version);
        while (count($parts) < 3) {
            $parts[] = 0;
        }
        return sprintf('%d.%d.%d', $parts[0], $parts[1], $parts[2]);
    }

    public static function selectCompatibleVersion(array $minifiedEntries, array $requiredPhpVersions = []): ?string
    {
        $entries = self::expandMinifiedPackages($minifiedEntries);

        $versions = array_filter(
            $entries,
            static fn($pkg) => isset($pkg['version_normalized'])
                && is_string($pkg['version_normalized'])
                && !preg_match('/(alpha|beta|rc|dev)/i', $pkg['version_normalized'])
        );
        if (empty($versions)) {
            return null;
        }

        usort(
            $versions,
            static fn($a, $b) => version_compare($b['version_normalized'], $a['version_normalized'])
        );

        foreach ($versions as $pkg) {
            $candidate = preg_replace('/^(\d+\.\d+\.\d+).*$/', '$1', $pkg['version_normalized']);
            if (!is_string($candidate) || $candidate === '') {
                continue;
            }

            $phpConstraint = $pkg['require']['php'] ?? null;
            if (is_string($phpConstraint) && $phpConstraint !== '' && !empty($requiredPhpVersions)) {
                $compatible = true;
                foreach ($requiredPhpVersions as $phpVersion) {
                    if (!self::satisfiesPhpConstraint($phpConstraint, $phpVersion)) {
                        $compatible = false;
                        break;
                    }
                }
                if (!$compatible) {
                    continue;
                }
            }

            return $candidate;
        }

        return null;
    }

    public function getRequiredPhpVersions(string $composerFile, array $composerData): array
    {
        $realComposer = realpath($composerFile) ?: $composerFile;
        $realRoot = realpath($this->repoRoot) ?: $this->repoRoot;
        $dir = dirname($realComposer);
        $prefix = rtrim($realRoot, '/') . '/';
        if (str_starts_with($dir, $prefix)) {
            $relDir = substr($dir, strlen($prefix));
            if (isset($this->testedPhpVersionsByDir[$relDir])) {
                return $this->testedPhpVersionsByDir[$relDir];
            }
        }

        $phpConstraint = $composerData['require']['php'] ?? null;
        if (is_string($phpConstraint) && preg_match('/(\d+\.\d+)/', $phpConstraint, $m)) {
            return [$m[1]];
        }

        return [];
    }

    private function findTestFiles(): array
    {
        $integrationsDir = $this->repoRoot . '/tests/Integrations';
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($integrationsDir));
        $regex = new RegexIterator($iterator, '/^.+Test\.php$/i', RecursiveRegexIterator::GET_MATCH);
        $files = array_map(fn($file) => $file[0], iterator_to_array($regex));
        sort($files);
        return array_filter($files, fn($file) => \str_contains(basename(dirname($file)), 'Latest'));
    }

    private function processFile(string $file): void
    {
        echo "Processing: $file\n";

        try {
            // Standalone integrations declare their tested library in composer.json.
            // Read it without loading test classes that may depend on uninstalled vendors.
            $composer = dirname($file) . '/composer.json';
            $className = null;
            if (!file_exists($composer)) {
                // Framework integrations use test metadata to locate their application.
                $content = file_get_contents($file);
                if (!preg_match('/namespace (.+);/', $content, $nsMatch) ||
                    !preg_match('/class (.+) extends/', $content, $classMatch)) {
                    return;
                }

                $className = "{$nsMatch[1]}\\{$classMatch[1]}";
                if (!class_exists($className)) {
                    require_once $file;
                    if (!class_exists($className)) return;
                }
            }

            // Find library and composer.json
            $library = $this->findLibrary($className, $file);
            if (!$library
                || str_starts_with($library, 'ext-') // e.g., ext-rdkafka
                || !str_contains($library, '/') // e.g., wordpress
            ) {
                return;
            }

            if ($className !== null) {
                $composer = $this->findComposerFile($className, $file);
            }
            if (!$composer) return;

            $pairKey = $library . "\0" . (realpath($composer) ?: $composer);
            if (isset($this->processedPairs[$pairKey])) {
                return;
            }
            $this->processedPairs[$pairKey] = true;

            $this->updatePackageVersion($library, $composer);
        } catch (Throwable $e) {
            $this->errors[] = "Error processing $file: " . $e->getMessage() . PHP_EOL . $e->getTraceAsString();
        }
    }

    private function findLibrary(?string $className, string $file): ?string
    {
        if ($className !== null && method_exists($className, 'getTestedLibrary')) {
            return call_user_func([$className, 'getTestedLibrary']);
        }

        $composerFile = dirname($file) . '/composer.json';
        if (file_exists($composerFile)) {
            $data = json_decode(file_get_contents($composerFile), true);
            foreach (array_keys($data['require'] ?? []) as $pkg) {
                if ($pkg !== 'php' && !str_starts_with($pkg, 'ext-')) {
                    return $pkg;
                }
            }
        }

        return null;
    }

    private function findComposerFile(string $className, string $file): ?string
    {
        foreach (['getAppIndexScript', 'getConsoleScript'] as $method) {
            if (method_exists($className, $method)) {
                $scriptPath = call_user_func([$className, $method]);
                if (!$scriptPath) continue;
                $dir = dirname($scriptPath);
                while (basename($dir) !== 'Frameworks') {
                    $possible = "$dir/composer.json";
                    if (file_exists($possible)) {
                        return $possible;
                    }
                    $dir = dirname($dir);
                }
            }
        }

        $composer = dirname($file) . '/composer.json';
        return file_exists($composer) ? $composer : null;
    }

    public function updatePackageVersion(string $library, string $composerFile): void
    {
        $composerData = json_decode((string)file_get_contents($composerFile), true);
        if (!is_array($composerData)) {
            throw new \Exception("Could not parse $composerFile");
        }

        $currentVersion = $composerData['require'][$library] ?? null;

        if (is_string($currentVersion) && !preg_match('/^\d+\.\d+\.\d+$/', $currentVersion)) {
            $this->skipped[] = "$library in $composerFile kept at range $currentVersion";
            return;
        }

        $requiredPhpVersions = $this->getRequiredPhpVersions($composerFile, $composerData);
        $latestVersion = $this->getLatestVersion($library, $requiredPhpVersions);
        if (!$latestVersion) {
            $phpNote = $requiredPhpVersions ? ' compatible with PHP ' . implode(', ', $requiredPhpVersions) : '';
            if (is_string($currentVersion) && $currentVersion !== '') {
                $this->skipped[] = "$library in $composerFile kept at $currentVersion (no release found$phpNote)";
                return;
            }
            throw new \Exception("Could not find latest version for $library$phpNote");
        }

        if (is_string($currentVersion) && version_compare($latestVersion, $currentVersion, '<')) {
            $this->skipped[] = "$library in $composerFile kept at $currentVersion (highest compatible found: $latestVersion)";
            return;
        }

        if ($latestVersion !== $currentVersion) {
            $composerData['require'][$library] = $latestVersion;
            file_put_contents($composerFile, json_encode($composerData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $this->updates[] = compact('library', 'currentVersion', 'latestVersion', 'composerFile');
        }
    }

    private function getLatestVersion(string $library, array $requiredPhpVersions = []): ?string
    {
        $data = $this->fetchPackagistData($library);
        if (empty($data['packages'][$library]) || !is_array($data['packages'][$library])) {
            return null;
        }

        return self::selectCompatibleVersion($data['packages'][$library], $requiredPhpVersions);
    }

    private function fetchPackagistData(string $library): ?array
    {
        if (array_key_exists($library, $this->packagistCache)) {
            return $this->packagistCache[$library];
        }

        if ($this->packagistFetcher !== null) {
            return $this->packagistCache[$library] = ($this->packagistFetcher)($library);
        }

        $ch = curl_init(sprintf(self::PACKAGIST_API_URL, $library));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
        ]);

        $response = curl_exec($ch);
        if (PHP_VERSION_ID < 80000) { curl_close($ch); }
        if (!$response) {
            return $this->packagistCache[$library] = null;
        }

        $data = json_decode($response, true);
        return $this->packagistCache[$library] = is_array($data) ? $data : null;
    }

    private function displaySummary(): void
    {
        if ($this->updates) {
            echo "\nPackages updated:\n";
            foreach ($this->updates as $update) {
                echo sprintf("- %s: %s → %s (%s)\n",
                    $update['library'],
                    $update['currentVersion'],
                    $update['latestVersion'],
                    $update['composerFile']
                );
            }
        }

        if ($this->skipped) {
            echo "\nPackages skipped:\n";
            foreach ($this->skipped as $msg) {
                echo "- $msg\n";
            }
        }

        if ($this->errors) {
            echo "\nErrors encountered:\n";
            foreach ($this->errors as $error) {
                echo "- $error\n";
            }
            exit(1);
        }
    }
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    require_once __DIR__ . '/vendor/autoload.php';
    require_once __DIR__ . '/bootstrap_phpunit.php';
    (new PackageUpdater())->run();
}
