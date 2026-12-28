Run the lazy connection regression tests in a disposable container:

```sh
docker run --rm --network none -e NETBIRD_TEST_CONTAINER=1 \
  -v "$PWD:/work:ro" -w /work \
  php:8.2-cli php tests/lazy-connection-test.php
```

These tests run the production startup environment and apply lifecycle blocks
against real process environments, with service operations stubbed. They cover
all override transitions, unchanged saves, clearing inherited overrides, failed
starts/restarts and retries, plus the real save endpoint's validation, disabled
settings, persistence, and compatibility with older forms. No host networking
or real NetBird daemon is used. Do not run them on a live Unraid host.

Run the Rosenpass regression tests from the repository root:

```sh
docker run --rm --network none \
  -v "$PWD:/work:ro" \
  -v "$PWD/src/usr/local/emhttp/plugins/netbird:/usr/local/emhttp/plugins/netbird:ro" \
  -w /work php:8.2-cli php tests/rosenpass-test.php
```

The tests exercise the installed shell guard and PHP status helpers with a
temporary fake NetBird CLI. They cover unset timestamps in different timezones,
handshake freshness and peer capability, malformed responses, persistent
fallback, and a hung status process. They also cover the strict ML-KEM guard,
its fallback when the account requires strict, Rosenpass standing down while
ML-KEM runs, ML-KEM flag detection, how the post-quantum choice is stored and
read back from status, and telling an account's minimum ML-KEM mode from a
saved choice that hasn't taken effect. No host networking or real daemon is used.

Run the post-quantum integration tests in a disposable container:

```sh
docker run --rm --network none -e NETBIRD_TEST_CONTAINER=1 \
  -v "$PWD:/work:ro" \
  -v "$PWD/src/usr/local/emhttp/plugins/netbird:/usr/local/emhttp/plugins/netbird:ro" \
  -w /work php:8.2-cli php tests/post-quantum-test.php
```

These tests install a fake CLI, service script, and configuration inside the
container, with and without the ML-KEM `up` flags. They cover the `up`
arguments built for Connect and profile switching, the real apply script's
arguments for every choice, clearing inherited ML-KEM environment overrides,
and the save endpoint's validation, refusal of ML-KEM on a NetBird without it,
waiting for the apply lock so the strict guard can't overwrite a save, and
compatibility with older forms. Do not run them on a live Unraid host.

Run the container block tests in a disposable container:

```sh
docker run --rm --network none -e NETBIRD_TEST_CONTAINER=1 \
  -v "$PWD:/work:ro" \
  -v "$PWD/src/usr/local/emhttp/plugins/netbird:/usr/local/emhttp/plugins/netbird:ro" \
  -w /work php:8.2-cli php tests/container-block-test.php
```

These tests run the real rule script against a small fake `iptables` that keeps
its rules in a file. They cover adding, repeating, repairing and removing the
rules, failures, concurrent runs, the disabled default, and the save endpoint's validation and
compatibility with older forms. Do not run them on a live Unraid host.

Run the CLI profile fallback tests in a disposable container:

```sh
docker run --rm --network none -e NETBIRD_TEST_CONTAINER=1 \
  -v "$PWD:/work:ro" \
  -v "$PWD/src/usr/local/emhttp/plugins/netbird:/usr/local/emhttp/plugins/netbird:ro" \
  -w /work php:8.2-cli php tests/profile-fallback-test.php
```

These tests install a fake CLI, service script, and configuration inside the
container. They cover current NAME/ACTIVE tables, legacy marker-first lists,
inactive profiles, whitespace, CLI failures, and the real apply script's no-op
save behavior when the JSON gateway is unavailable. Do not run them on a live
Unraid host.

Run the installer staging tests with Python 3 and the standard Linux tools:

```sh
python3 tests/installer-staging-test.py
```

These tests run the binary installation block from `plugin/netbird.plg` with
its paths redirected into a temporary sandbox. They check private staging,
preservation of existing shared files and symlinks, cleanup after success or
failure, termination handling, and installer shell syntax. No root access or
running daemon is needed.
