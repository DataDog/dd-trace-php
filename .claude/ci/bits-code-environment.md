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

You can install more (e.g. with `apt-get`), subject to the sandbox's
restrictions on internet access.
