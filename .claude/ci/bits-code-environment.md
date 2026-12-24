# Bits Code sandbox environment

Ubuntu 24.04 x86_64, checkout at `/workspace/repo`. The sandbox setup script
installed:

- PHP 8.3 (Ubuntu packages) with dev headers (`php8.3-dev`, `phpize`).
- Rust toolchain pinned by `rust-toolchain.toml`, with the crates of the
  snapshot's `Cargo.lock` in the Cargo cache (newer ones are downloaded on
  demand, which needs elevated permissions); libddwaf, with `LIBDDWAF_PREFIX`
  set through `/workspace/.cargo/config.toml`. Submodules are checked out
  (from their commits' tarballs, without history, if cloning them failed).
- LLVM 18 (Ubuntu's `llvm`) and libclang.
- JDK 17, the Gradle distribution and all dependencies of
  `appsec/tests/integration`. Its build containers share the host's Cargo
  cache.
- `docker` CLI, backed by Podman.
- Internal mirrors for downloads: apt (a dated Ubuntu snapshot), rustup and
  crates.io (`/workspace/.cargo/config.toml`), and, through `~/.gradle`,
  Docker images, GitHub release assets, Maven artifacts and the crates of the
  appsec build containers.

ddtrace is neither built nor installed. Build and install it from the
checkout before anything that needs the extension:
`make -j"$(nproc)" && make install install_ini`.

Commands run as root, but Codex's default sandbox can only write the checkout
and `/tmp`, and has no network or sockets. Offline Cargo builds work there.
Gradle doesn't, even with `--offline` (it always opens a socket), and neither
does `docker`; run those, `make install` and ddtrace's sidecar with elevated
permissions.

## Trying things out: use the appsec integration tests

To check how a change behaves at runtime, in any part of the tracer and not
only AppSec, prefer the appsec integration tests (`appsec/tests/integration`,
see [appsec-gradle-integration.md](appsec-gradle-integration.md)) to ad hoc
scripts. They build ddtrace and AppSec from the checkout, run them in real
SAPIs (PHP-FPM behind Apache or nginx, mod_php, FrankenPHP, CLI) for any PHP
version from 7.0 to 8.6, and capture what the tracer sends (traces, telemetry,
remote config) in a mock agent the test can assert on. The host only has the
PHP 8.3 CLI.

For an experiment, add a test method (and, if needed, a PHP script under
`src/test/www/`) to the closest existing test class, and run just that test:

    cd appsec/tests/integration
    ./gradlew test8.3-release --tests '*Apache2FpmTests*.your test name'

Any version and variant works. Each run first builds the tracer for its
target in a container (a few minutes, incremental afterwards) and pulls the
target's images through the mirrors. By default the tracer links a shared
Rust library without the profiler; add `-PwithProfiler` to build the profiler
in, as releases do (not on PHP 7.0). Rust is built without fat LTO unless
`-PwithFatLTO` is given, which only matters for optimizer-sensitive behavior.
Run Gradle with elevated permissions. Don't keep experiments in the change,
unless they are worth keeping as regression tests.

You can install more (e.g. with `apt-get`), subject to the sandbox's
restrictions on internet access.
