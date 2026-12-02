---
description: Dependency audit gate rules for the Last.fm plugin (composer audit, CVE policy)
paths:
  - .github/workflows/test.yml
  - scripts/security-audit-check.php
  - tests/Unit/SecurityAuditCheckTest.php
  - composer.lock
---

# Security Audit Gate (phlix-plugin-lastfm)

- The gate is `scripts/security-audit-check.php`, run by the `composer-audit`
  job — the LAST job in `.github/workflows/test.yml` — and `composer.lock` is
  committed and read with `--locked`. The gate script must stay the last job in
  the file: the guard test asserts it and slices the audit job from its name to
  end-of-file, so any job appended after it (or any rename of the step ids) must
  move the guard in the same commit. The job needs no composer install step
  precisely because the audit runs against the committed lock.
- The command is always `composer audit --locked --format=json --no-interaction`,
  built from the script's `AUDIT_ARGUMENTS` constant (a list — the guard proves
  the spawn builds argv from it). That constant is the law: never add
  `--no-dev`, never drop `--locked`, never add baseline or ignore flags to the
  spawn. The old `--no-dev` posture is exactly what let a dev-only advisory
  through estate-wide while the server lane flagged it.
- The story behind the strict policy (S246, 2026-08): CVE-2026-67434
  (`GHSA-hmqg-cxww-wqhq`, squizlabs/php_codesniffer, OS command injection
  affecting `<3.13.6` and `>=4.0.0,<4.0.2` — the script header of
  `scripts/security-audit-check.php` is the authoritative account) was
  disclosed across the estate on 2026-08-06. The advisory
  was dev-only, yet on 2026-08-07 only phlix-server's pipeline went red —
  because the server ran `composer audit --locked` (whole lock) while the other
  lanes, this one included, ran `--no-dev` and were blind to it. The estate
  policy (option (a)) audits the whole lock: a dev-only advisory is still real
  install-time supply-chain exposure (CI installs dev deps), and runtime-vs-dev
  is a triage output, not a filter.
- The verdict table in `scripts/security-audit-check.php` (exit code is computed
  from the parsed JSON, never from composer's own status):
  - any advisory (runtime or dev) → blocking, exit 1, listed with
    `GHSA / package / severity / affected / scope / title` plus remediation
    guidance on stderr;
  - abandoned package → warning, exit 0 unless something else blocks;
  - an advisory ignored via `config.audit.ignore` → notice, exit 0, reported as
    IGNORED (that reporting is mandatory, see the escape-hatch rule below);
  - audit of an unreachable repository → blocking;
  - missing, empty, unparseable, or advisories-key-less payloads → blocking
    (silent green is the failure mode this script exists to prevent);
  - an audited corpus below the floors → blocking;
  - composer absent or older than `MIN_COMPOSER_VERSION` (`2.4.0`) → blocking;
    the `COMPOSER_BIN` environment variable is the documented venue override.
- Corpus floors are anti-regression lower bounds, not censuses:
  `MIN_AUDITED_PACKAGES = 34` and `MIN_AUDITED_DEV_PACKAGES = 29`, measured on
  the 2026-08-06 lock (40 packages = 6 require + 34 require-dev; the dev floor
  of 29 is what catches a future `--no-dev` slip). Never lower them; the script
  prints the actual total / require / require-dev corpus counts on every run.
- The ONLY ignore mechanism is `config.audit.ignore` in `composer.json`; the
  script reports every advisory under those packages as IGNORED, never silently
  drops them. There is no baseline file and no in-script ignore list, and one
  must not be reintroduced.
- The script accepts optional argv (`audit.json [composer.lock]`) to exercise
  the verdict logic offline against fixtures — that is how
  `tests/Unit/SecurityAuditCheckTest.php` (30 tests, the estate S440 guard lane,
  lane token `S440LASTFMGUARDM8Q2`) executes each verdict: dev advisory blocks
  and is labelled, runtime advisory is labelled, abandoned warns, config-ignored
  is reported, and unreachable / missing / empty / unparseable /
  no-advisories-key payloads all fail closed. The guard additionally parses the
  workflow itself (comment-stripped): it pins that the job runs the gate on PRs,
  that the audit job is not neutered (no `continue-on-error`, no conditional
  `if`), the exact run-line equality to the bare `php scripts/security-audit-check.php`
  invocation, that the spawn argv derives from `AUDIT_ARGUMENTS`, and that the
  guard's floor constants match the script's.
- Drift note: line coordinates in audit reviews of the 009–022 findings era are
  stale by construction. Since then the estate S440 guard hardening (2026-10-07)
  added the lane-token, run-line-equality and argv-constant laws, and the
  December fix wave added the `phpunit-swoole` job above `composer-audit` in
  `test.yml`, shifting the audit job's line numbers. Cite structure (job names,
  constant names, the from-`composer-audit:`-to-EOF slice) in any audit prose,
  not line numbers.
