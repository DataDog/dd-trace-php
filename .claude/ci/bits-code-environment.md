# Bits Code sandbox environment

Ubuntu 24.04 x86_64, running as root, checkout at `/workspace/repo`. The
sandbox setup script installed:

- PHP 8.3 (Ubuntu packages) with dev headers (`php8.3-dev`, `phpize`).
- `ddtrace.so` built from the checkout, installed and enabled.
- Rust toolchain pinned by `rust-toolchain.toml`, with the Cargo dependencies
  in the local cache; libddwaf, with `LIBDDWAF_PREFIX` set through
  `/workspace/.cargo/config.toml`.
- LLVM 21 and libclang.
- JDK 17, the Gradle distribution and all dependencies of
  `appsec/tests/integration`.
- `docker` CLI, backed by Podman.
- Gradle configured (in `~/.gradle`) to get images, GitHub release assets and
  Maven artifacts from internal mirrors.

Commands that need the network, sockets or a writable `~/.gradle` (Gradle,
`docker`, ddtrace's sidecar) fail in Codex's default sandbox; run them with
elevated permissions.

You can install more (e.g. with `apt-get`), subject to the sandbox's
restrictions on internet access.
