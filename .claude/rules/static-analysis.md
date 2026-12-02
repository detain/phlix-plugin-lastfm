---
description: PHPStan level 9 configuration and defensive narrowing of untrusted mixed data
paths:
  - phpstan.neon
  - src/**
---

# Static Analysis (PHPStan level 9)

- `phpstan.neon` runs at `level: 9` over `src` only (`vendor` and `tests` are
  excluded). CI mirrors it exactly: the Run PHPStan step of
  `.github/workflows/test.yml` runs
  `vendor/bin/phpstan analyse src --level=9`. Never lower the level; new code
  lands with zero errors.
- The `ignoreErrors` block is a complete measured inventory — exactly two
  messages, both scoped to `src/LastfmPlugin.php`: the `Class
  Phlix\Media\Library\ItemRepository not found.` message and the follow-up
  `Call to method findById() on an unknown class ...` message. Both exist
  because `ItemRepository` is a **phlix-server host class** (it lives in
  phlix-server, not in this package's vendor): in isolated plugin analysis the
  class is unresolvable, so PHPStan cannot type the container lookup at
  `LastfmPlugin::resolveTrackResolver()` or the `findById()` call it yields.
  Keep the ignore set minimal and add entries only from a measured PHPStan
  run, never speculatively. `reportUnmatchedIgnoredErrors` is `false`, so
  rot here is silent — prune the block when a host class becomes vendor-visible.
- Untrusted `mixed` is narrowed at the boundary, never cast:
  - `LastfmApi::decodeObject()` (in `src/LastfmApi.php`) is the JSON boundary
    parser: the `json_decode` result is `mixed`, narrowed with an `is_array`
    guard before use, and it returns `array<string,mixed>|null` — null for
    anything that is not a JSON object. Callers re-narrow field by field
    through the real helpers — `scrobbleOutcome()`, `failureOutcome()`,
    `numericField()` and `normalizeSessionField()` — never from an unchecked
    cast.
  - `LastfmPlugin::resolveTrackResolver()` re-narrows every host row field
    before returning: `title` and `artist` must both exist as strings (a row
    missing either is refused as `null`), `album` stays nullable, and
    `duration_seconds` is derived from `is_numeric`-checked `duration_ticks`
    through `PlaybackTicks::toSeconds()` — never from an unchecked cast.
  - `LastfmConfig::parseEnabled()` treats any non-scalar input as disabled
    (`false`) and otherwise parses with
    `filter_var(FILTER_VALIDATE_BOOLEAN)`, so junk strings can never enable
    the plugin.
- Idiom law (matches the tree): a leading `if (! ...)` is the normal negation
  form — `src/` uses it twenty-three times. Explicit `=== false` / `=== true`
  comparisons are reserved for where loose comparison would genuinely be wrong
  or boolean identity is the contract: `strpos(...) === false` in `LastfmApi`
  (a `0` offset is falsy), the `instanceof ItemRepository === false` guard in
  `resolveTrackResolver()`, the `is_array(...) === false` guard in
  `LastfmSessionRepository`, and the `=== true` gates on reflection-based
  coroutine results (`inCoroutine->invoke(null) === true` in the
  `coroutineContextProbe()` closure, channel `pop(...) === true` in the
  `buildCooperativeRunner()` rendezvous). Do not rewrite those `=== false`
  guards to bang-form to satisfy a style preference, and do not reach for
  `=== false` where `!` says the whole story.
