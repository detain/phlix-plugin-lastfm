---
description: Plugin boot, enable, config, schema-lifecycle and async-seam rules
paths:
  - src/LastfmPlugin.php
  - src/Database/**
  - plugin.json
---

# Plugin Lifecycle

- `plugin.json` is the source of truth for identity and settings. Its
  `settings` keys are `enabled`, `api_key` and `shared_secret`;
  `LastfmConfig::fromArray()` reads exactly those (strings default to `''`
  behind an `is_string` check; `enabled` parses strictly — see the
  static-analysis rule).
- There is no `config/lastfm.php` in this repo and there must not be one: the
  file was a ghost loaded by no code and was deleted (recorded in the
  `LastfmConfig` class docblock). Settings are per-installation DB state owned
  by the host's plugin-settings pipeline and handed to the plugin as an array.
  Never add file-based config and never read `config/` paths in `onBoot()` or
  `onEnable()`.
- `onEnable()` performs zero I/O: it wires runtime pieces and installs the
  lazy schema-ensure seam only.
- Schema ensure is once per instance, on the first scrobble event, and is
  marked **only after the ensure hook returns successfully**
  (`LastfmScrobbler::ensureSchema()` sets the guard after invoking the
  injected hook from `LastfmPlugin::makeSchemaEnsurer()`). If the hook throws,
  the guard stays unset so the next event retries the ensure — never mark an
  ensure that failed. The runner failure is logged and re-thrown; the scrobble
  boundary contains it, so one bad event cannot leave the instance permanently
  believing the schema exists.
- At runtime the ensure hook resolves `LastfmMigrationRunner` from the DI
  container; a runner that is not registered is a no-op that counts as
  ensured — the "schema managed elsewhere" verdict: on host installs the
  mirrored `lastfm_sessions` table is already created by the host's own SQL
  migrations (023/089/145), and the plugin defers its remaining DDL to this
  first-use seam. There is no separate host-side plugin-migration entry
  point.
- DDL is replay-safe: `CreateLastfmSessionsTable` issues `CREATE TABLE IF NOT
  EXISTS` behind a `SHOW TABLES` pre-check in `LastfmMigrationRunner`, and
  carries a `down()` (`DROP TABLE IF EXISTS`) counterpart. Plugin runtime code
  never drops tables — only uninstall/down does.
- The web-auth handshake (session-key exchange) is served by the HOST at
  `GET /api/v1/oauth/lastfm` and `GET /api/v1/oauth/lastfm/callback`; the
  plugin owns no HTTP controllers (the old controller subsystem was removed).
  The flow is Last.fm **Web Auth** (session-key based), not OAuth2 — even
  though the host routes are named `oauth`. Match that naming in docs and
  strings.
- Async seams: event-loop HTTP is built once at boot
  (`LastfmPlugin::createAsyncHttpRunner()`) as a `contextGatedRunner()` that
  selects the cooperative Swoole runner (`buildCooperativeRunner()`, a
  `Channel(1)` rendezvous with reflection-resolved push/pop) only when
  `cooperativeContextAvailable()` proves a coroutine context; otherwise it
  falls back to the blocking `LastfmApi::defaultHttp()` runner. A missing
  `Workerman\Http\Client` warns once and uses the same blocking fallback.
  `coroutineEntryApiShape()` classifies the Swoole API surface
  (`'absent' | 'inCoroutine' | 'getCid' | 'none'` — `absent` when the class is
  not loaded at all) so both old and new Swoole majors work,
  and the probes are static/memoized so `LastfmBootSafetyTest` can exercise
  the seams without a live event loop. Keep the cooperative wait ceiling
  (`HTTP_MAX_WAIT_SECONDS`) just above the HTTP transfer timeout, and keep new
  async seams in that static, host-resolvable shape.
