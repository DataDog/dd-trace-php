# Supported integration versions

`generate_supported_versions.sh` writes `supported_versions.json` at the repository
root, in the shared format of the APM Integrations Portal (one entry per instrumented
package). An optional first argument selects a different output path.

```sh
tooling/tested_versions/generate_supported_versions.sh
```

One-pipeline runs the generator through `SUPPORTED_VERSIONS_GENERATOR` (set in
`.gitlab/generate-package.php`), validates the file, and uploads it to
`s3://dd-apm-integrations-portal-artifacts-us1-prod/supported-versions/dd-trace-php/<ref>/supported_versions.json`
nightly on `master` and on every stable release tag. The file is not checked in.

## Where the data comes from

Nothing here lists integrations or packages; everything is read from the test suite.

- **Tested runtimes**: the `TEST_INTEGRATIONS_*` and `TEST_WEB_*` matrices in
  `Makefile`, which `.gitlab/generate-tracer.php` also turns into CI jobs.
- **Test files**: the directory or `--testsuite` (from `tests/phpunit.xml`) each
  target runs.
- **`integrationName`**: the test's directory under `tests/Integrations`, which is named
  after the integration (`Guzzle` is `guzzle`), checked against
  `tracer/integrations/integrations.h`. Tests outside an integration directory are skipped.
- **`libraryName`**: the test's `getTestedLibrary()`, resolved like
  `IntegrationTestCase` does: the nearest override in the class or its parents, else
  the first package required by the `composer.json` next to the test. Extensions
  bundled with PHP are skipped; only those built from PECL in
  `dockerfiles/ci/bookworm/build-extensions.sh` are reported.
- **`tested`**, in order:
  - extensions: the version of a pinned build the target loads (`redis-5.3.7.so`),
    else empty, since an unpinned PECL install is whatever the CI image got;
  - the target's test projects: a committed `composer.lock` when it runs
    `composer install`, else the `composer.json` constraint resolved to the newest
    stable Packagist release for the CI image's PHP version, which is what
    `composer update` installs. A package that ships the library inside it counts
    (`symfony/symfony` provides `symfony/framework-bundle`). Frameworks committed whole
    (Drupal, Magento) use their own version;
  - otherwise the version the test declares in `getTestedVersion()` (WordPress,
    Zend Framework 1).

  A target whose version cannot be found prints a warning and gets an empty list.
- **`supportedRange`**: always `*`. PHP integrations do not declare the versions
  they instrument; the few that check a version do it ad hoc in code, which cannot be
  read reliably. This is a known gap: declaring a range on each integration would let
  the generator report it.

This describes declared test coverage; it does not assert that the tests passed.
