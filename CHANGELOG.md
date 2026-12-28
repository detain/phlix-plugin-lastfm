# Changelog — phlix-plugin-lastfm

All notable changes to this plugin are documented here. The format follows
Keep a Changelog; versions follow SemVer. Catalog release entries are built
from git tags; the `1.2.0` tag landed on 2026-11-02, and the `1.3.0` cut
lands on 2026-12-28 (durable-queue/cipher/parity wave, S-lastfm-001..026).

## [1.3.0] — 2026-12-28 (tag `v1.3.0`)

### Added
- Swoole CI leg (`S-lastfm-01`, phlix-lastfm-009): `test.yml` gains a
  `phpunit-swoole` job (`PHPUnit (PHP 8.4 + Swoole)`) that installs the real
  extension and runs the suite — until now the ENTIRE cooperative half had
  zero execution coverage on CI (every leg loads PHP without swoole), which
  is precisely how the 001 crash shipped green. PHPStan deliberately stays
  in the extension-less leg: that is the venue the dynamic-reflection
  posture must analyze clean against. On legs without swoole the live tests
  skip with a named phlix-lastfm-009 reason, never silently.
- Probe-contract tests (`S-lastfm-01`): class-stub pins of
  `coroutineContextProbe()`/`coroutineEntryApiShape()` — a loaded class with
  neither entry API answers false (the 001 conviction), `inCoroutine` and
  `getCid` shapes drive their supported checks, `getCid` flips prove the
  answer stays per-call, missing classes are `absent`, and the memoized
  probe instance is identity-pinned. Live-swoole tests execute the
  cooperative arms for real where the extension exists: the probe answers
  true inside `Coroutine\run` and false after it, and the default
  rendezvous parks on a real `Swoole\Coroutine\Channel`.
- **Durable cross-worker scrobble state (phlix-lastfm-003)**: playback start offsets,
  scrobble claims and the transient retry queue now persist in two plugin-owned tables
  (`lastfm_playback_start`, `lastfm_scrobble_claim`) created by a new SHOW-gated
  `CreateLastfmPlaybackStateTable` migration behind `LastfmMigrationRunner`. A resumed
  stop is measured from the STORED start instead of the stop-time wall clock, and a
  second worker's stop sees the first worker's start. The store is container-resolved:
  the concrete MySQL store autowires through PHP-DI wherever the host binds
  `Workerman\MySQL\Connection` (the production container does), so durable mode
  activates at deploy with NO explicit registration — its two tables are created by
  the same deferred schema-ensure that lazily created `lastfm_sessions`. Only hosts
  without a bound Connection (minimal or test containers) degrade honestly to the
  previous process-local semantics (dormant, warning-quiet).
  [Corrected 2026-12-05 per S-lastfm-03 r1 review: the original text here stated
  durable mode awaited a follow-up owner/host wiring row; disk truth is that
  autowiring activates it wherever a Connection is bound.]
- **Atomic cross-worker dedupe**: an INSERT IGNORE claim on the (session, item) pair
  admits exactly one submitting worker; losing workers skip silently.
- **Honest verdict marking (phlix-lastfm-018/019)**: transient queueing no longer marks
  a pair scrobbled — a lost, evicted or exhausted queue entry re-admits the pair on the
  next stop; terminal rejections now DO mark the pair (one WARNING total, repeats
  silenced, a fresh start re-arms). Queue markers clear whenever an entry leaves the
  queue, so suppression never outlives the retry it backs.
- **Conservative unknown-start law (phlix-lastfm-034)**: a stop whose start this process
  never saw (worker restart, plugin enabled mid-track, or start-cache eviction) no
  longer silently measures from position zero when the zero-credited playhead would
  pass the rules — it refuses with one warning instead of scrobbling the unplayed
  beginning. Start and verdict lookups are LRU-touched so eviction sheds the
  least-recently-used entries.
- **onDisable dispositions**: disabling the plugin logs how many retry jobs remain
  (in-process and durable queued claims) instead of dropping them silently.
- Bounded track memo (128 items, LRU) shared by the now-playing and stop
  paths, replacing the per-event media-item re-resolution (phlix-lastfm-022).
- Added `tests/Integration/LastfmSessionsRealDbTest.php`, a real-MySQL integration suite (finding phlix-lastfm-012): the final migration set — the host-mirrored `lastfm_sessions` DDL with its `user_id` parity leg, the plugin-owned playback pair, and the S-lastfm-19 `down()` uninstall legs — now EXECUTES against a live MySQL 8.x in a per-class `phlix_exec_l12_*` scratch database, closing the repo's mock-only gap for the S-lastfm-11 named binds and the row-alias `INSERT ... AS new` upsert on the reference session save path (both arms proven against a duplicate primary key). The Warning-1287 guard runs in two arms per the r1 review: the vendor native-prepared-statement path pins its exact structural condition readout — error 1295, the native protocol's prepare-time refusal of ON DUPLICATE KEY UPDATE for every spelling (mysqlnd's text fallback still executes it; the readout is spelling-blind, so it convicts nothing about 1287) — while a new emulated-protocol arm replays save()'s own captured composed statement through a text-protocol connection, proving the shipped `AS new` form lands with zero conditions on both arms and the deprecated `VALUES()` spelling draws Warning 1287 (measured 2-vs-0 on MySQL 8.0.46); a rewrite of save() back to `VALUES()` reddens that named test twice over (assertion-captured statement checks). The save→find→delete round-trip covers both delete arms (stale-key no-op vs unconditional), and the S-lastfm-20 user-link posture is proven on the real server: zero foreign keys across all three tables in both `information_schema` views, and orphan rows accepted and removable with no users table present at all. `phpunit.xml` gains the `Integration` testsuite plus estate-default `DB_*` env entries (mirroring the phlix-server venue block); the `Unit` suite only adds a lossless `<exclude>tests/Integration</exclude>` so every existing test keeps identical discovery (319 unchanged). Checkouts without a listening MySQL (the plugin CI legs) take an honest TCP-absent skip that names the missing premise; a reachable-but-unusable or non-8.x server is a loud red, never a laundered skip.
- Cross-repo DDL parity guard (`S-lastfm-20`): new
  `tests/Unit/LastfmMigrationsParityTest` replays every shipped migration's
  `up()` through a recording connection and compares the DDL the plugin would
  actually issue for `lastfm_sessions` — shared column definitions, the primary
  key, shared secondary-index shapes, and ENGINE/CHARSET/COLLATE — against the
  host's latest `CREATE` (phlix-server migration 089). This is the executable
  pin S-lastfm-19 deferred: its charset/collation and shape claims can no
  longer rot silently. Discovery is glob-driven on both sides: a future plugin
  table auto-joins the comparison (or must be registered in
  `NON_MIRRORED_TABLES` with a reason), and a host `ALTER` landing after the
  create authority fails loudly as "the host moved, re-anchor". The host-only
  `username` column/index ride an exact-set allow-list (new divergence fails,
  stale entry fails); column `COMMENT`s are excluded from comparison on
  purpose — the plugin's American-register spelling stays pinned by
  `LastfmMigrationRunnerTest`. Mutation-proven: a session_key width change and
  a stale allow-list entry each convicted. Skips honestly on plugin-only CI
  checkouts (estate host-twin discipline).
- Added golden signature vectors (`tests/Unit/LastfmSignatureVectorsTest.php`):
  externally-computed (md5sum-provenance) input/api_sig fixtures for the
  Last.fm `api_sig` algorithm — docs worked example, `format`/`callback`
  drop, idempotent re-sign over a pre-existing `api_sig`, scrobble wire
  shape, and non-ASCII UTF-8 values. The plugin's signing seam and the
  phlix-server `buildApiSig()` twin are now pinned to one anchor instead
  of vouching for each other; the cross-repo arm reads the host file
  directly and skips on plugin-only CI checkouts (S-20-style idiom).
  `LastfmApiTest` worked-example assertions no longer duplicate literals
  or self-refer (the old `md5(X) == md5(X)` arm now compares against the
  golden hex). `src/LastfmApi.php` signing docblocks record the twin, the
  divergence risk, and the deferred shared-signer/parity-guard decision.
- `.github/workflows/test.yml` phpunit job gains an `Enforce coverage floor` step between `Run PHPUnit` and the Codacy upload: reads the `line-rate` attribute of the run's transient `coverage.xml` (sed-extract, never committed — `.gitignore:2`) and fails the job with a `::error::` annotation via `awk -v r -v f 'BEGIN { exit (r+0 < f+0) }'` when the rate falls below `COVERAGE_FLOOR: '0.72'`; missing artifact or unparseable rate is a loud red, not a silent pass. Floor derivation recorded in the step comment: measured at tip `83a60d61` in the CI venue — plugin-only checkout (parity/host-twin legs skip like CI, pcov, no swoole): 922/1265 lines = 0.72885; estate host checkout present: 921/1261 = 0.73037 — floor = measured − 0.01 = 0.72 clears both readings; one floor governs both matrix legs (src/tests byte-shared); the swoole job and the composer-audit slice (S440 guard territory) are untouched, and the Codacy owner-switch comment block is preserved verbatim.
- `phpunit.xml` gains a documenting comment only: the `<source>` census is the exact denominator of the CI floor — extending the census must raise `COVERAGE_FLOOR` in the same change. No behavior change.
- Durable queue recoverability (`S-lastfm-019`, findings phlix-lastfm-020/
  -033/-035): `dueClaims()` now spans both in-flight states — a `submitting`
  row older than the declared crash window (`STALE_SUBMITTING_SECONDS = 300`,
  an order of magnitude above `EVENT_WALL_CLOCK_SECONDS` and far inside the
  24 h TTL) is re-claimed and replayed under the ownership flip, so a worker
  killed mid-submission no longer suppresses its pair for the full TTL; the
  reclaim flip carries `updated_at = NOW()` so it changes a row on real MySQL
  and keeps the affected-rows one-winner verdict (r1 cure; both SQL venues
  now model the changed-rows law). The drain admits a bounded batch
  (`MAX_DRAIN_PER_EVENT` 1 -> 8), hands rows it outruns on the time budget
  back cost-free, sweeps expired rows opportunistically, and a lost
  done-mark/terminal-mark now re-queues the ROW (attempts pre-spent,
  dedupe-safe replay) instead of falling back to the never-read in-process
  map. `queuedClaimCount()` counts what the drain can actually hand out
  (maturity + TTL + stale-submitting) as the announced depth metric.
- Indexed claim TTL sweep (`S-lastfm-010`): `KEY idx_claim_updated_at
  (updated_at)` ships in the claim CREATE DDL with a guarded parity ALTER for
  installed boxes (`ensureClaimUpdatedAtParity`: STATISTICS probe, one-shot
  ADD KEY on a positively-absent answer, once-per-process latch + named
  GET_LOCK — the S-lastfm-012 idiom), and `sweepExpired` is throttled per
  worker to at most one issued sweep per `SWEEP_THROTTLE_SECONDS` (1 h)
  window — the previous unindexed full range scan of the hottest write table
  on every playback start is gone.
- Async client teardown + generation tokens (`S-lastfm-017`, findings
  phlix-lastfm-021/-023): `onDisable` bumps the lifecycle generation, closes
  the client this enable built (the pool's connection-check timer, the
  idle/using sockets and the per-address request queue — pool listeners are
  removed FIRST so a teardown can never recycle a connection into dispatching
  the next queued credential-bearing POST) and clears `asyncTransportLive`,
  each leg contained. Enqueued-but-unfired callbacks are dropped by
  generation token (the lifecycle stream gates every leg, the now-playing
  stream gates only itself — a newer start never cancels the queued scrobble
  of the listen before it); a drop settles as `AsyncTaskDropped` so the
  handlers withhold breaker credit, the warning line and the session purge
  from what is not a transport failure. Disable->enable cycles no longer
  orphan a client per enable.
- CI executes the durable contract on real MySQL (`S-lastfm-021`, findings
  phlix-lastfm-024/-025): the unit fake's `dueClaims()` now mirrors the MySQL
  store's due predicate exactly (maturity, shared TTL cutoff,
  queued-plus-stale-submitting set, `ORDER BY not_before_at ASC`) in the
  drain AND the depth gauge — the old fake inverted the shipped drain — and
  the phpunit job carries the estate `mysql:8.0` service container, so the
  Integration suite finally runs on CI: the live drain's maturity-order pin
  (seeded against the PK order so a missing ORDER BY convicts) and a
  two-connection blocking probe proving the flip's one-winner law under
  InnoDB (error 1205 on the loser, zero jobs after the winner commits).

### Changed
- Housekeeping sweep (`phlix-lastfm-040`/`-041`, S-lastfm-026): the
  `composer.json` `suggest` block that repeated the hard-required
  `workerman/http-client` is dropped (a manifest pin in
  `LastfmBootSafetyTest` now refuses it); the rule-file citation of the
  nonexistent `Phlix\Plugins\PluginManager::runMigrations()` is replaced with
  the true "schema managed elsewhere" statement (the host's own SQL
  migrations create the mirrored table); the three src docblocks and the
  README Connect heading/body say **Web Auth** where they said "OAuth" (the
  host's literal `oauth` route paths are untouched), and the `enabled`
  settings cell uses `boolean` to match the manifest; stale pre-promotion
  posture annotations refreshed (the "--no-dev install default" inline arm is
  now the stripped-install exception, and `has()` names the sessions table
  rather than "the one table this runner owns"); internal ticket IDs are out
  of integrator-facing README prose; the `User-Agent` phlix-server repo URL is
  stated as a deliberate product-attribution choice; and both cross-repo guard
  tests (`LastfmSignatureVectorsTest`, `LastfmMigrationsParityTest`) now
  declare their plugin-only-CI skip posture in their headers and in the
  README's Development section — a plugin-only green run does not convict
  host-side signing or DDL drift. `LastfmSignatureVectorsTest` gains the house
  copyright header. Docs/manifest only; no behavior change.
- Parity guard re-anchored for the landed server mirror
  (`PLATE2-LASTFM-REANCHOR`): phlix-server migration
  `145_lastfm_sessions_session_key_width.sql` now carries the repo-side
  mirror of the owner's live `session_key` widening (a 132-idiom guarded
  MODIFY over the 089 create; 089's bytes stay verbatim history), so the
  single declared `SHAPE_LAG` pair this guard held since `968242e3` is
  RETIRED — the guard's own equality arm convicted the leftover entry
  ("stale — the two files now agree, retire the declared lag") exactly as
  its retirement ritual prescribes. The "a host ALTER after the create
  authority fails loudly" law now rides an exact-shape roster
  (`HOST_LATE_ALTERS`): each rostered late ALTER's file name and MODIFY-leg
  column shapes are verified against the host file and overlaid onto the
  effective host shape every comparison runs against; an unregistered late
  file still convicts "the host moved, re-anchor", and a stale roster
  entry, a moved basename, or a drifted leg shape convict too. Docs
  re-anchored to the 145 reality (sessions migration docblock, repository
  class/save docblocks, README at-rest section); the migration test
  rosters the new pin arm. ZERO behavior change to cipher, enqueue, drain
  or wire code — test-and-doc scope only.
- Scrobble retry queue ciphered at rest (`PLATE2-LASTFM-QUEUE`; closes
  the half-met gap PLATE2-LASTFM-CIPHER's review flagged: the durable
  `lastfm_scrobble_claim` queue persisted the SAME session key in
  plaintext while `lastfm_sessions` had just become envelope-capable):
  `LastfmMysqlPlaybackStateStore` gains the identical OPTIONAL
  `TokenCipherInterface` seam — encrypt-at-enqueue in `claimPair()`,
  decrypt-at-drain in `dueClaims()` with auth-failed envelopes skipped
  row-wise (never forwarded, never fatal to the batch) and `v1:` rows
  refused outright by a cipher-less reader — and
  `LastfmPlugin::resolvePlaybackState()` rebinds the container store onto
  the shared SSOT cipher under the same `TRAKT_TOKEN_ENCRYPTION_KEY`
  vocabulary, reusing `resolveTokenCipher()` unchanged. Fail-closed
  mirror of the sessions leg: no key means identity return with zero
  extra container traffic (byte-identical legacy queue), a keyed host
  without a usable Connection binding degrades with one debug line, and
  a foreign store implementation passes through untouched — construct-
  only on every path. `CreateLastfmPlaybackStateTable` widens the claim
  `session_key` to VARCHAR(255) (worst-case envelope for the 64-byte
  field cap measures 143 bytes); migrations never ALTER, so hosts whose
  table predates the widening need the owner ALTER BEFORE keying goes
  live — on a lagged VARCHAR(64) column `INSERT IGNORE` silences
  data-too-long and TRUNCATES the envelope (measured live: a 64-byte
  chopped ciphertext, unopenable forever; a queued-scrobble durability
  loss, never a plaintext leak). Hosts where the table has not been
  lazily created yet need nothing. New
  `tests/Unit/LastfmPlaybackStateStoreCipherTest.php` pins all seven
  laws (red-first against the plaintext tree; cipher-less verbatim and
  foreign-store passthrough pass unchanged at base as the legacy-
  preservation claim requires); `LastfmPluginCipherWiringTest` gains the
  store rewire/identity/breadcrumb/passthrough arms;
  `LastfmSessionsRealDbTest` executes the keyed queue round trip on the
  live column — through a test-local mirror of the host's 1-based
  bind-list repair, because the store's positional binds only ever meet
  the host's `PhlixMySQLConnection` in production (the pristine vendor
  class throws a PHP 8 ValueError on raw 0-based offsets, measured) —
  plus the lagged-column truncation conviction itself.
- Host cipher wired at rest + live-shape DDL (`PLATE2-LASTFM-CIPHER`; the
  owner widened the live host column 2026-12-12): `LastfmPlugin::resolveSessions()`
  now builds the shared SSOT `SodiumTokenCipher` from
  `TRAKT_TOKEN_ENCRYPTION_KEY` — mirroring the server's delegation idiom
  (phlix-server `Application.php:5805-5806` + `TraktOAuthController.php:153-160`;
  an env-only subset, the plugin never parses the host's `trakt.php`
  file-config) — and rebinds the container-resolved repository over the
  host's `Workerman\MySQL\Connection` binding with it, so session keys land
  as `v1:` envelopes whenever the host carries usable key material.
  Fail-closed by construction: absent or unusable key hands back the
  cipher-less repository untouched with no extra container traffic, and a
  keyed host without a usable Connection binding degrades with one debug
  line — construct-only on every path, the boot-safety pins hold.
  `CreateLastfmSessionsTable` follows the LIVE shape (`session_key`
  VARCHAR(255) carrying the host ALTER's exact comment text); the server
  repo's 089 mirror still spells VARCHAR(64) and aligns in its own lane —
  the parity guard now declares exactly that one lag (`SHAPE_LAG`: a
  drifted pair must equal the declared [plugin, host] definitions, a stale
  entry fails, any other drift still convicts) and the real-DB
  column-shape pin rotated from measured red. New
  `tests/Unit/LastfmPluginCipherWiringTest.php` pins the key forms, the
  fail-closed legs and the rebound cipher/db via reflection;
  `LastfmSessionsRealDbTest` gains a real-cipher at-rest round trip on the
  widened column (red-first: it convicted 1406 data-too-long pre-widening;
  the wiring suite convicted the absent seam). Prose re-anchors: the
  64-byte session-field cap is documented as the plaintext domain bound it
  always enforced, not a column width — envelopes never reach the boundary
  (decrypt-before-normalize under a cipher, `v1:` refusal cipher-less).
- Session crypto delegated onto the shared v0.60.0 cipher SSOT
  (`S-lastfm-18` plugin-side leg, PLATE row 8; closes the plugin half of the
  finding phlix-lastfm-007 posture): `LastfmSessionRepository` gains an
  OPTIONAL `Phlix\Shared\Security\TokenCipherInterface` leg (same shape the
  server family delegated onto at phlix-server 65c17f7e6) — with a cipher
  wired, `save()` stores the frozen `v1:` envelope and `findByUserId()`
  decrypts before the single `normalizeSessionField` boundary; untagged
  legacy plaintext rows pass through the decrypt unchanged so plaintext and
  ciphertext rows coexist across a transition; a recognised-but-failed
  envelope reads as "not connected" (re-authorization) rather than shipping
  raw ciphertext to Last.fm (finding -043 idiom), and a cipher-less read now
  REFUSES `v1:`-tagged rows (the short-plaintext 59-byte envelope fits the
  64-byte field cap, so the boundary alone could not). The keyed `delete()`
  arm re-qualifies under a cipher (scan, decrypt-compare, DELETE bound to
  the exact stored bytes) preserving the phlix-lastfm-015 rotation guard;
  without a cipher every statement is byte-identical to before. Default
  wiring stays cipher-less — the live host rows remain plaintext until the
  host leg lands — and the `VARCHAR(64)` column stays parity-pinned: the
  owner-host column-widening ALTER is the deliberately deferred half of the
  S-lastfm-18b family move (the plugin issues no ALTER against the
  host-owned table). `detain/phlix-shared` widens ^0.54.0 -> ^0.60.0 (lock
  diff: the shared node + content-hash only); README storage section and the
  migration docblock re-anchored to the landed leg; new
  `tests/Unit/LastfmSessionRepositoryCipherTest.php` pins pre-change
  host-era ciphertext capture, envelope round trips, mixed-shape reads,
  wrong-key/rotation declines and the cross-vector (raw sodium primitives
  decrypt the repo's own envelope) — red-first at the absent seam.
- Dependencies: dev toolchain upgraded to phpunit 10.5 -> 12.5.44 (PHP floor stays >=8.3; PHPUnit 12 needs 8.3), phpstan 2.3.1 -> 2.3.5, workerman 5.2.4 / coroutine 1.1.7. `detain/phlix-shared` pin (^0.54.0) intentionally unchanged. Tests migrated to PHPUnit 12 attributes (`#[CoversClass]`, `#[DataProvider]`, `#[AllowMockObjectsWithoutExpectations]`); GitHub Actions already on current majors.
- Audit gate (MAL-17): `scripts/security-audit-check.php` messages no longer print the slash-stem plurals "advisory/ies" / "repository/ies"; they pluralise correctly (1 advisory, 2 advisories). Estate family wave; test mirrors updated in lockstep.
- No per-dispatch reflection churn (`S-lastfm-01`, phlix-lastfm-035): the
  probe's ReflectionMethod and the Channel push/pop pair are memoized per
  class in statics; rendezvous bindings reuse the cached methods via
  `invoke()`.
- Fire-and-forget dispatch shipped (S-lastfm-04b, phlix-lastfm-004 leg 1): when the
  async transport is live and Swoole exposes a coroutine spawn, playback handlers now
  hand the signed scrobble/now-playing submission to the scheduler and return WITHOUT
  awaiting a verdict on the request; the completion callback settles it under the
  identical verdict table (marking, queueing, breaker credit, snapshot-qualified
  purge). Process-local mode dedupes in-flight pairs with a token-guarded marker — a
  superseded submission's late verdict is discarded, never written into dedupe memory;
  durable mode rides the claim row unchanged. A seam decline, a seam throw, or a host
  without the async transport keeps today's inline dispatch — honest degradation,
  never a dropped submission; signing stays inside LastfmApi (phlix-lastfm-029).
- `src/LastfmSessionRepository.php`: all three queries (findByUserId / save / delete) switched from positional `?` placeholders to named bind params (`:user_id`, `:session_key`) with associative bind arrays; constructor docblock now documents the host `bindMore` contract (vendor string-key branch prefixes `:`; pristine 0-based list keys go raw to `bindParam` and a real PHP 8 `PDOStatement` rejects index 0; the host connection re-keys lists 1-based but passes assoc arrays through — named binds are the one form correct on both roads). Addresses finding phlix-lastfm-010.
- `tests/Unit/LastfmSessionRepositoryBindingTest.php`: vendor-source pin re-aimed to composed truth — vendor default is native prepares, host forces emulated prepares for Swoole coroutine safety, and parameter binding (not the prepare mode) is what keeps values out of SQL text (finding phlix-lastfm-011); the old test asserted native prepares as the binding-safety contract. Added named-bind SQL shape pins (`?` count zero, `= :user_id`, `VALUES (:user_id, :session_key, NOW())`) for all arms plus a new delete key-qualified-arm test.
- `tests/Unit/LastfmSessionRepositoryTest.php`, `tests/Unit/LastfmSessionRepositoryEdgeCasesTest.php`: coupled mock pins rotated to the named-bind shape (same-class coupling; required for the SessionRepository filter to stay green).
- README: new Requirements section names the binding capability behind `phlix_min_server_version: 1.2.0` — settings delivery via `ConfigurableInterface::configure()` is the 1.2.0-era host contract (phlix-shared #31 / phlix-server #522) — and honestly discloses that the current manifest's `link` / `link_text` field-help keys make 1.2.1 the practical install floor (phlix-lastfm-043)
- README: Settings now states the interim credential contract — the configure dialog is the only source the scrobbler reads while the legacy global `lastfm.api_key` / `lastfm.shared_secret` host overlay (being retired pending phlix-server S-34) separately serves the OAuth handshake; all three divergence modes and their failure signatures, including terminal `INVALID_SIGNATURE` (13) and the host-owned session purge loop, are documented (phlix-lastfm-002)
- plugin.json: `api_key` and `shared_secret` setting descriptions carry the credential-source-of-truth warning, mirrored verbatim in the README settings table (phlix-lastfm-002)
- Disclosed the plaintext at-rest `session_key` (finding phlix-lastfm-007, S-lastfm-18 interim mandate): README gains a "Session-key at-rest storage (plaintext — disclosed)" section stating the fact, why encryption is deliberately follow-the-host (host-owned table, host is the sole live writer, plugin DDL pinned by the migrations parity guard), and interim containment (protect database read access; revoking on the Last.fm account page invalidates a leaked key); `LastfmSessionRepository` docblocks now state the plugin performs no decryption — reads return the stored value verbatim and must not be pointed at cipher-written rows until the seam lands; the migration docblock records that the `VARCHAR(64)` -> envelope widening moves WITH the host cipher writers as one coherent change, never ahead of them. Deferred closure is S-lastfm-18b; the cipher decision itself is escalated (server-internal classes cannot be plugin dependencies, no phlix-shared cipher interface exists yet, and the host's optional cipher leg is unwired at both construction sites). No behavior, DDL or dependency changes.
- Sessions schema honesty (`S-lastfm-19`): `CreateLastfmSessionsTable` no longer
  creates the `username` display column or its `idx_lastfm_sessions_username`
  index — no live path ever populated them (the host's write and the plugin's
  reference `save()` persist only `user_id`, `session_key`, `connected_at`).
  The retired column is simply absent on fresh plugin-owned tables; host 089
  keeps it on host-owned tables (host-side retirement is a separate change).
  `user_id` stays the canonical `VARCHAR(36)`; a new replay-safe
  `ensureUserIdParity()` leg reconciles 023-era `CHAR(36)` host tables with a
  single `ALTER TABLE ... MODIFY` (at most once — the `information_schema`
  probe skips after repair). `expires_at` remains, now with an honest parity
  docblock (host 089 does create it). Charset/collation pinned to the host's
  089 values (`utf8mb4` / `utf8mb4_unicode_ci`, verified equal).
- `MigrationInterface` gains a `down(Connection): void` contract and
  `CreateLastfmSessionsTable::down()` implements it as
  `DROP TABLE IF EXISTS lastfm_sessions` — the uninstall leg. The plugin
  runtime never drops the table (`onDisable` only releases the in-memory
  scrobbler); whole-table removal is a host uninstall-rollback action.
  [Corrected per S-lastfm-004 r1 review: BOTH halves of this entry are
  superseded. `lastfm_sessions` is host-owned (server migration 089, host
  writers), so the sessions `down()` is now a documented no-op that issues
  zero queries — see the `S-lastfm-004` entry at the end of this section.
  And the host's uninstall path performs zero table handling and invokes no
  `down()` at all, so whole-table removal is NOT a live host rollback
  action: today only tests reach these legs.]
- `LastfmSessionRepository::save()` (reference-only, zero plugin-src callers)
  drops the dead `username` parameter; its INSERT/ODKU now mirrors the host's
  live write exactly (`user_id`, `session_key`, `connected_at`).
- Unit tests: migration-runner legs cover the parity ALTER (fires once on a
  `CHAR(36)` host table, never across repeated runs), `down()` idempotency,
  and the retired column's absence from fresh DDL; session-repository legs pin
  the two-value bind contract across all three repository test files.
  `LastfmSessionRepository`/`MigrationRunner` filter: 27 tests green.
- User-link integrity posture documented (`S-lastfm-20`): README gains a
  "Session-row lifecycle" section and `LastfmMigrationRunner` a matching
  docblock — `lastfm_sessions.user_id` carries no database-enforced foreign
  key by decision (the host's 023/089 DDL declares none; a plugin-only bolt
  would fork exactly the schema the parity guard pins). Disconnect deletes the
  row on both code paths (host admin disconnect, plugin invalid-session
  self-heal); host-side user deletion may leave an orphan, which is inert
  (no read consults the table without a live `user_id`) and whose cleanup is a
  host-side duty.
- Migration lifecycle truth + opt-in orphan cleanup (`S-lastfm-004`,
  findings phlix-lastfm-003 / phlix-lastfm-028): `CreateLastfmSessionsTable::down()`
  no longer issues `DROP TABLE lastfm_sessions` — that table is host-owned
  (server migration 089, host writers), so the leg is a documented no-op and
  only `CreateLastfmPlaybackStateTable::down()` drops anything (its two
  plugin-owned tables). The ownership rule is stated on BOTH `down()`
  docblocks and on the `MigrationInterface` contract, and every docblock
  that asserted the host invokes `down()` on uninstall now states the truth
  (it does zero table handling; only tests reach these legs). Because
  nothing drops the plugin's durable state, a reinstall inherits the
  previous install's rows and their stale `done`/`terminal` verdicts
  suppress identical new listens until the 24 h TTL: the deferred
  schema-ensure gained an orphan leg that counts them, keeps + warns by
  default, and removes them only behind the new advanced
  `cleanup_orphan_state` opt-in (default off). [Scoped per S-lastfm-004 r1
  review: the first cut counted EVERY row of both tables and deleted both
  whole tables, so on any box that had played anything in the last 24 h it
  misdiagnosed a normal restart as a reinstall and — behind the opt-in —
  destroyed the live durable retry queue and the in-window resume offsets on
  every restart. The leg now compares against the host's
  `plugins.installed_at` install floor and counts/removes only rows this
  install provably cannot own AND that can still bite: settled `done` or
  `terminal` verdicts inside the TTL window, and start rows already aged out
  of the read window. `queued`/`submitting` rows and live offsets are never
  in scope, no provable floor means no action (fail-closed), and the two
  deletes share one transaction so the leg is all-or-nothing.]
- Docs: prose and style sweep (phlix-lastfm-042) — README web-auth naming unified (the host's routes keep their literal `oauth` paths), the run-on `enabled` settings cell split into short sentences, the circular step-4 wording fixed, the third Overview bullet given its missing bold lead, and `50 %` normalized to `50%` house-wide; `LogSafety`'s class docblock widened to cover all three guards and `scrubbed()` now fails fast with a response-string worded message (both guard messages pinned by tests); the sessions-table migration docblock gained its `@package` line; `LastfmApi` docblocks dropped the `{@see …()}'s` possessives. No behavior change.
- Install floor corrected (`S-lastfm-002`, finding phlix-lastfm-002 —
  supersedes the interim "1.2.1 practical floor" disclosure entry above): the
  manifest's `phlix_min_server_version` rises `1.2.0` -> `1.2.4`. Verified
  against the phlix-shared schema on disk: the closed settings schema
  (`additionalProperties: false`) first admits the `tier` key every setting
  here carries at shared **v0.43.0**, and no RELEASED server bundles a
  tier-capable schema (1.2.0..1.2.3 pin shared 0.18..0.20, whose validator
  rejects `tier` outright) — so the old floor made install impossible on
  every tagged host, not merely understated. 1.2.4 is the lowest server that
  can carry all three dependencies (settings delivery 1.2.0, `link`/
  `link_text` 1.2.1, `tier` at the first server release bundling a
  tier-capable shared line), the same floor and rationale the sibling trakt
  plugin landed; the README Requirements section now states the derivation
  per capability and the honest consequence (installs of this manifest are
  refused on every tagged host until a >= 1.2.4 server ships).
- Atomic claim transition (`S-lastfm-009`, findings phlix-lastfm-008/-017):
  the durable claim is now the flip — `UPDATE ... SET state='submitting'
  WHERE ... AND state='queued'`, won on the affected-rows count (the same
  one-winner verdict `INSERT IGNORE` gives the submit leg) — instead of a
  SELECT hand-out where two workers both believed they owned a row and the
  LAST answer won; every verdict write (`markQueued`/`markDone`/
  `markTerminal`) names the state it may leave, so the first settled verdict
  is the last word and a late one affects zero rows. A claim the drain
  refuses to use is now COSTED (`refuseClaim()`: one attempt spent,
  `REFUSAL_BACKOFF_SECONDS = 900` maturity, terminal at
  `MAX_CLAIM_REFUSALS` — pinned equal to `MAX_SCROBBLE_ATTEMPTS` by the new
  law 7) instead of staying immortal at the strictly-oldest drain head,
  starving the queue forever and refreshing its own TTL.
- Durable claim deletes state-filtered, start transactional, upsert over
  expired (`S-lastfm-011`, findings phlix-lastfm-013/-014/-016):
  `recordStart()` no longer deletes a `queued` retry row (the ONLY copy of
  that listen's submit tuple — the scrobble was lost outright) or another
  worker's in-flight `submitting` row (which made the pair claimable a second
  time while a submission was on the wire) — the pair-keyed DELETE names only
  the states a new start really settles (`done`, `terminal`) plus anything
  the shared TTL cutoff already made invisible; the offset write and that
  delete share one transaction through the host's own verbs, and the verdict
  upsert overwrites an expired row instead of losing to a stale-key no-op.
- One clock domain for durable retries (`S-lastfm-014`, finding
  phlix-lastfm-022): `markQueued()` now takes a DELAY and composes the
  maturity server-side (`UNIX_TIMESTAMP() + :not_before_in`), like-with-like
  with the drain's due test and the store-clock TTL legs — where host PHP and
  mysqld disagree (the estate's recorded skew case), retries could fire
  systematically early or late by exactly the difference. The scrobbler's
  three durable stamps and the refusal backoff pass delays, not PHP epochs;
  the interface carries the law. User-facing listen-time columns
  (`scrobble_timestamp`, `started_at`) stay PHP epochs by design.
- Durable store on named binds (`S-lastfm-013`, finding phlix-lastfm-011
  twin): every statement in `LastfmMysqlPlaybackStateStore` binds an
  associative array against `:placeholders` — the one shape correct on BOTH
  roads (pristine vendor `bind()` prefixes string keys with `:`; the host
  connection re-keys only lists 1-based and passes maps through) — and the
  class/ctor docblocks no longer claim positional `?` binding is the shipped
  design. Mechanical diff only: predicates, guard arms and bind values are
  unchanged, now pinned by a probe running the real vendor path.
- Schema-parity ALTER batch (`S-lastfm-006`, findings phlix-lastfm-005/
  -031/-032): `CreateLastfmPlaybackStateTable` gains
  `ensureColumnShapeParity()` — one guarded `information_schema.COLUMNS`
  probe over both plugin tables, one grouped MODIFY ALTER per deviating table
  (one metadata lock per table), latched once per process behind its own
  named GET_LOCK (the S-lastfm-012 doctrine). It widens a legacy 64-char
  claim `session_key` to VARCHAR(255) so a cipher envelope can never be
  silently truncated by `claimPair()`'s `INSERT IGNORE` (the durability loss
  no longer waits on an owner ALTER), moves `started_at`,
  `scrobble_timestamp` and `not_before_at` off signed INT (the 2038 ceiling)
  to BIGINT, and converges the opaque PK-anchor/key columns to `utf8mb4_bin`
  — byte-exact comparison with zero data conversion, so a corrupt legacy row
  can never poison the schema-ensure forever.
- Parity legs serialized + one lock-naming law (`S-lastfm-012`, finding
  phlix-lastfm-006; r1 cure under `S-lastfm-017`): `ensureUserIdParity()`
  runs its probe/ALTER window behind
  `GET_LOCK(CONCAT(DATABASE(), '.phlix_lastfm_user_id_parity'), 10)` with
  `RELEASE_LOCK` in a finally and a once-per-process latch (a lock-wait
  timeout stands down UN-latched so the next ensure retries; the winner's
  ALTER makes that retry settle at zero DDL), and `src/Database/ParityLock.php`
  is the single naming law for every advisory parity lock: the schema enters
  as a fixed-width SHA2 digest and the composition is wrapped in
  `LEFT(..., 64)`, so MySQL's 64-char user-lock-name cap (error 4163, which
  on any host whose database name reaches 28 characters threw every parity
  leg and stranded the whole schema-ensure) is structurally unreachable —
  SHA2, not SHA1/MD5, because the legacy spellings are removed in MySQL 9.x
  (measured: 1305). The sessions-migration docblock's false "the plugin
  issues no ALTER" claim is replaced with the honest statement.
- Cipher resolution loud and file-first at enable (`S-lastfm-016`, findings
  phlix-lastfm-009/-010): the host token-cipher key now resolves file-first
  with every decline named — the boot-I/O exception is identified by name,
  the host-root probe is bounded, and every unkeyed durable arm is loud — so
  a keyed host silently running the plaintext queue is no longer a reachable
  state.
- Session-field boundary on both durable read legs (`S-lastfm-015`, finding
  phlix-lastfm-012): `dueClaims()` funnels every stored `session_key` —
  decrypted and plaintext alike — through `LastfmApi::normalizeSessionField()`
  (the repo's ONE boundary), so an over-cap or control-bearing queue row is
  terminal-dropped at the read, never forwarded to the signer or a log.
- Claim-table key material redacted in logs (`S-lastfm-020`, finding
  phlix-lastfm-018): `LogSafety`'s premise is restated to cover all its
  guards, and every durable-queue log path that could carry a claim-table
  `session_key` now redacts it inside the bounded messages.
- Docs: the README cipher and durable-operator sections are rewritten against
  shipped behavior (`S-lastfm-007`, finding phlix-lastfm-027 — the operator
  warning quoted by its verbatim src prefix), and the Connect walkthrough is
  corrected (`S-lastfm-008`, finding phlix-lastfm-026): overlay+restart
  reality, the admin-only link, and a truthful status example.

### Fixed
- PHP 8.5 compatibility (owner wave 2026-12-27): the blocking default HTTP
  runner in `LastfmApi::defaultHttp()` read the predefined locally scoped
  `$http_response_header`, deprecated in 8.5 in favour of
  `http_get_last_response_headers()` — and the notice is COMPILE-time: on
  8.5 any loaded file that reads the literal name emits it, even from a
  never-executed branch (measured on 8.5.14). The runner is therefore split
  into two platform arms: a modern closure in `LastfmApi` using the 8.5
  function, and the legacy `$http_response_header` arm in
  `src/legacyHttpRunner.php`, required only when the 8.5 function is absent
  (8.3/8.4) so 8.5 never compiles the deprecated name. Both arms share one
  dial (`streamContextFor()`) and one verdict assembly
  (`streamResponseResult()`), so neither can drift. Five test files dropped
  their `setAccessible(true)` reflection calls — no-ops since 8.1 and
  deprecated since 8.5. The CI phpunit matrix gains `8.5` beside
  `8.3`/`8.4`; `composer.json` needed no platform change (`php: >=8.3`
  already admits 8.5, no `config.platform` pin) and the lock re-resolved
  clean under both binaries. Two deprecations remain outside this repo's
  reach: `workerman/mysql` v1.0.9 (latest) still uses
  `PDO::MYSQL_ATTR_INIT_COMMAND`, and the host-twin parity test reads
  `phlix-server/src/Server/Integrations/Lastfm/LastfmApi.php`, which is
  cured in the server's own wave item.
- Request budget: the wait ceiling and the drain window are now real bounds
  (S-lastfm-018, phlix-lastfm-019). Three drifts close together.
  `LastfmPlugin::HTTP_MAX_WAIT_SECONDS` was a hand-written `12.0` while the
  async client dialed `timeout: 10` plus `connect_timeout: 3` — a rendezvous
  could give up before the request it was waiting on was even allowed to
  fail — so the ceiling is composed from the shared
  `LastfmApi::HTTP_CONNECT_TIMEOUT_SECONDS`/`HTTP_TRANSFER_TIMEOUT_SECONDS`
  (`MAX_REQUEST_BUDGET_SECONDS = 13`, ceiling 15). `MAX_DRAIN_SECONDS` was a
  gate on dispatch ADMISSION that said nothing about how long an admitted
  await could take, so a slow upstream still held `playback.stop` for a full
  timeout per leg: every typed API call (`getSession`, `updateNowPlaying`,
  `scrobble`) now takes an absolute monotonic `$deadlineAt`, the blocking
  stream runner clamps its own `timeout` to the remaining budget, a dispatch
  that finds the budget spent is declined without touching the transport, and
  the drain replay's await is clamped to the window itself. The live
  submission runs under the wider `EVENT_WALL_CLOCK_SECONDS` (the window plus
  one full request allowance plus margin) because a clamp small enough to cut
  a scrobble mid-flight would spend an attempt on every slow-but-answering
  upstream until the listen was lost to `MAX_SCROBBLE_ATTEMPTS`. Where the
  async transport is live, drain replays are handed to the coroutine dispatch
  seam instead of awaited inline on the event-loop callback, and a now-playing
  post whose event budget is already spent is skipped with a debug line
  instead of starting a fresh request.
- Retry-job logs: the exhausted-retries warning logs `media_item_id` instead of free-text track/artist, and queued jobs now carry `media_item_id`.
- Response-sourced envelope message and ignore reason are now control-stripped and capped at 256 bytes.
- Throwing HTTP runner: an injected runner that throws now degrades at LastfmApi::dispatch() to the status-0 transport shape (transient, queued for retry) with one bounded warning, instead of escaping to the playback-hook containment and losing the scrobble.
- Blocking stream fallback TLS: the `LastfmApi::defaultHttp()` runner now
  states `verify_peer`, `verify_peer_name` and `allow_self_signed=false`
  explicitly in its stream context (new `defaultHttpContextOptions()`),
  matching the async client's strict `ssl` subtree instead of relying on
  PHP's stream defaults. No behaviour change under PHP's safe defaults.
- Retry-After ceiling: a server `Retry-After` hint above
  `LastfmApi::MAX_RETRY_AFTER_SECONDS` (3600s) is no longer honoured when a
  transient scrobble failure is queued or re-queued — the job falls back to
  the 60s default backoff instead of being parked for as long as the server
  claims (e.g. `Retry-After: 31536000`). Hints at or below the ceiling are
  honoured as before, and logs still show the raw hint the server sent.
- Log wording: every `LastfmPlugin` log line now uses the same
  "Last.fm <subject> …" prefix as the API and scrobbler, the missing
  workerman/http-client degraded path is named "blocking stream fallback"
  (matching the out-of-coroutine notice) instead of "sync fallback", and
  the missing-session-storage warning now says in plain words that the
  plugin is not enabled and scrobbling stays off. Behaviour is unchanged.
- Docs: the `enabled` setting row in the README no longer calls `'false'` a
  "junk string". `'false'`, `'0'`, `'off'`, `'no'` and `''` are the canonical
  false strings — they disable the plugin by design, the same as `false`.
  Only values outside the canonical set (e.g. `'banana'`, `null`, arrays)
  are junk, and those stay disabled too. This also corrects the 1.2.0
  W-min50 entry below, which used the same wrong wording; the entry is left
  as written because it is release history. Behaviour is unchanged.
- Cooperative probe crashed on every Swoole 6 host (`S-lastfm-01`,
  phlix-lastfm-001, CRITICAL): `cooperativeContextAvailable()` guarded only
  `class_exists()` before reflecting `Swoole\Coroutine::inCoroutine` — an API
  Swoole 6.x REMOVED. On the estate's Swoole 6.3 hosts every scrobble raised
  `ReflectionException` per dispatch, LastfmApi::dispatch swallowed it as a
  status-0 transport failure, and the plugin degraded silently forever. The
  probe now resolves the class's coroutine-entry API through
  `coroutineEntryApiShape()` — `inCoroutine` (Swoole <= 5), `getCid`
  (Swoole >= 6: id >= 0 inside a coroutine, -1 outside), or a conservative
  `none` (loaded-but-unknown builds probe false, never throw, and
  `createAsyncHttpRunner()` announces that shape once at enable time instead
  of surprising per dispatch).
- Transport error causes vanished (`S-lastfm-01`, phlix-lastfm-030): the
  cooperative runner's vendor `error` callback accepted no `Throwable`, so
  DNS/TLS/refused-connection reasons never reached any log — the caller only
  ever saw the opaque zero-status outcome. The callback now receives the
  error and, when a logger is wired (the production runner passes its
  own), warns `'Last.fm async HTTP transport failed'` with
  `exception`/`error`/`url` context in the exact shape of
  `LastfmApi::dispatch`'s runner-throw branch (`LogSafety::boundedMessage`,
  request body never forwarded). The logger parameter is optional; logger-
  free test/seam call sites keep today's silent zero-status behavior.
- Monotonic clock for pacing and retry timing (phlix-lastfm-031): the per-instance pacing floor (`pace()`/`lastDispatchAt`) and the retry-queue `not_before` maturities now measure on `hrtime` via the new `LastfmApi::monotonicSeconds()` (monotonic seconds, estate convention) instead of `microtime(true)` — an NTP correction or manual wall-clock step can no longer skip or double the 0.2s dispatch floor, nor prematurely release (or freeze) queued scrobbles. Wall clock stays only where the wire demands it (the submitted scrobble `timestamp`). The backward-clock-step clamp in `paceWaitSeconds()` remains as a belt (stamp-anomaly rows pinned in the provider); its dedicated test now plants an ahead-of-now monotonic stamp. No new wire codes; the retry queue stays process-local, so no persisted value ever mixes clock bases.
- Stop events now short-circuit decided pairs through a hoisted verdict check
  placed directly after schema admission — a repeat stop pays neither the
  session SELECT nor the track resolve (phlix-lastfm-033).
- The transient-replay drain runs only BEHIND session eligibility and admits
  at most ONE job per stop event (MAX_DRAIN_PER_EVENT 5 -> 1); the 021 twin
  time window stays armed as the belt for that single admission
  (phlix-lastfm-004, phlix-lastfm-021).
- Unconnected users pay at most one session SELECT per bounded (60 s, LRU
  256) negative memo; the memo is cleared by the invalid-session purge and a
  mid-window connected flip self-heals on the next stop after expiry
  (phlix-lastfm-022).
- Session-purge correctness (S-lastfm-05, phlix-lastfm-005/014/015):
  `LastfmOutcome::INVALID_SESSION_ERROR_CODES` narrows from `[4, 9, 17, 88]`
  to `[9, 17, 88]` — code 4 is a legacy input/param-class rejection and
  purging on it looped users through re-auth when the shared_secret pairing
  was the actual fault. A terminal code 13 `INVALID_SIGNATURE` now raises one
  loud, credential-free configuration warning and structurally never purges
  (it stays outside the invalid-session set). Live now-playing and scrobble
  failures pass their call's session-key snapshot into the purge, and the
  delete is key-qualified (`user_id` AND `session_key`), so a stale-snapshot
  rejection can never wipe a freshly rotated session. A mid-drain session
  purge now stops dispatching the remaining same-user jobs in that batch (the
  dropped in-process entry clears its pair marker). Zero new error codes; no
  envelope changes.
- Backoff floor and consecutive-failure circuit breaker (S-lastfm-06,
  phlix-lastfm-020): an absent or absurd (> `LastfmApi::MAX_RETRY_AFTER_SECONDS`)
  `Retry-After` hint now always falls back to the 60 s default backoff on
  every path, first queueing included — a 429 without a hint can no longer be
  re-attempted on the very next stop. Every computed delay is stretched by
  upward-only jitter in [1.0, 1.25] (server-sent hints stay floors, never
  cut), de-synchronising the cross-process fleet after recovery. Five
  consecutive transient failures open a 300 s circuit-breaker window during
  which `handlePlaybackStopped` dispatches nothing (queued claims/jobs stay
  unmarked and immature); opening and closing each announce exactly one
  WARNING. No new wire codes.
- Bounded drain budgets (phlix-lastfm-021): every stop event's replay drain now runs under TWIN budgets — the existing per-event dispatch cap (`MAX_DRAIN_PER_EVENT`, unchanged at 5) plus a new total-time budget `MAX_DRAIN_SECONDS = 2.0` measured on the monotonic clock (same hrtime seam as pacing, queue maturity and the breaker window). The deadline gates dispatch admission only: an in-flight submission is never abandoned, while any work past either bound stays untouched — in-process jobs requeue with attempts and maturity preserved, durable rows simply remain due (the abandoned remainder is announced once at debug with counts and no credentials). A slow-failing upstream (host HTTP timeout 10 s each) can therefore no longer wedge the resident worker ~50 s per stop event: the hard worst case per event is one in-flight request plus the window. The finding's literal batch-POST ask was rejected — per-item `ignored` verdicts would break the one-outcome-per-job retry/backoff state machine (S-03), whose durable queue also removes the pressure that motivated batching. No new wire codes; pure-seam + fake-clock pins per the pacing-test law.
- LogSafety::scrubbed() and the auth.getSession field boundary now share one widened control/format character class: C0, DEL, the C1 8-bit controls (U+0080-U+009F, e.g. CSI/OSC, which are legal UTF-8 and previously passed through), and Unicode format characters (\p{Cf}: soft hyphen, zero-width joiners, bidi isolates, BOM) are scrubbed from response-sourced log text and refused at the session-field boundary; the normalizeSessionField docblock now states exactly the guarantees it holds (no UTF-8-well-formedness/sql_mode claim) (phlix-lastfm-026, phlix-lastfm-027).
- Session reads are now guarded by the same boundary as wire answers (phlix-lastfm-028): `LastfmSessionRepository::findByUserId()` funnels the stored `session_key` through `LastfmApi::normalizeSessionField()` (trim / ≤64 bytes / reject C0, DEL, C1, and Unicode format characters — the S-lastfm-08 character class), so an oversized or control-bearing stored row refuses to load (null session ⇒ scrobble inert) instead of flowing into signed dispatch and logs. `normalizeSessionField` widened private→public static for the shared use; guarantees and byte cap unchanged; docs extended to record the shared boundary. Read-path tests: oversized/ceiling(64)/five control-char datasets/whitespace-only/trim-pass, red at parent (8 convictions), green after; full suite 311T/2340A.
- The deferred schema-ensure one-shot guard now marks only after the hook SUCCEEDS: a throwing migration runner leaves the guard pending so the next playback event retries, instead of pinning an un-migrated schema and silencing every later DB access (contained as one warning per failed event, never a crash).
- The plugin's migration runner gained a `SHOW TABLES` existence pre-check — a present `lastfm_sessions` table now means zero DDL reaches the server per worker-first-event — with `CREATE TABLE IF NOT EXISTS` kept as the idempotence backstop for racing workers and unreadable probe shapes.
- Fixed `.gitignore` re-inclusion of the versioned rule docs: the old `.claude/` directory exclusion made every `!.claude/...` negation inert (git never descends into an excluded directory), so `.claude/rules/*.md` sat silently untracked from the day they were written; replaced with the re-includable `.claude/*` + `!.claude/settings.json` + `!.claude/rules/` form, the three rule docs are now tracked, and the fix class is pinned behaviorally (ls-files + check-ignore --no-index) and textually by `GitignoreHygieneTest`.
- Treat any 3xx redirect as a terminal outcome (phlix-lastfm-032): Last.fm never redirects authenticated POSTs, so a redirect means a repointed or hostile endpoint, and a re-queue would re-dispatch the credential-bearing form toward it; a smuggled error-29 envelope under a 3xx no longer buys a transient verdict. The default stream context now pins `follow_location` => 0 and `max_redirects` => 0 so the wrapper surfaces the 3xx to the classifier instead of following it. No new wire codes.
- Gate correction (r1 review, same law): the `updateNowPlaying`/`scrobble` success branches now require a 2xx status (`isSuccessStatus()`) before trusting an ok-shaped body — previously a 3xx (or any non-2xx) carrying parseable JSON without an `error` key was ruled SUCCESS, so a repointed endpoint could forge a `nowplaying` echo or a `scrobbles.@attr.accepted=1` verdict in total silence, defeating the 3xx-terminal law it sat next to. Shipped red-first with two new pins (307 + nowplaying echo, 302 + scrobbles/@attr, each asserting success=false, transient=false, single dispatch; both proven failing on the pre-fix tree). The 2xx+ok success rows and the 429/5xx/envelope-29 transient rows are unchanged; non-2xx bodies without an error key now classify through `failureOutcome` (3xx terminal, no re-dispatch). No new wire codes; envelope path unchanged.
- Scrobbles never dispatched on a real host (`S-lastfm-001`, finding
  phlix-lastfm-001, CRITICAL): the track resolver read `$row['duration_ticks']`
  from `ItemRepository::findById()` — a `SELECT * FROM media_items`, a table
  that carries NO duration and no artist column (duration lives only on
  `playback_state`/`watch_history`) — so duration resolved to null on every
  real host row, `meetsScrobbleRules` refused the null, and NOTHING ever
  dispatched. Duration now sources from `metadata_json`
  (`duration_seconds`/`duration_secs`/`duration_ms`, mapped through
  `PlaybackTicks` — the package's single unit naming), artist from metadata
  only, and raw `metadata_json` is decoded when the row is unhydrated;
  resolver unit pins plus a scrobbler dispatch pin (red on master) hold the
  leg.
- Status-gated `getSession` + honest `Retry-After` parsing (`S-lastfm-024`,
  findings phlix-lastfm-030/-038): `getSession` trusts the session payload
  only inside the 2xx window and honors the error envelope as a
  per-session-key failure flag even on a 200 — the forged-4xx-session hole
  closes (the dead `call()` seam went with it); a non-positive `Retry-After`
  parses to null so the 60 s backoff floor always applies instead of
  collapsing to an immediate replay; the authorize-URL docblock drops the
  `&token=` the flow never puts on the authorize link (the token arrives on
  the callback redirect).
- Schema-ensure failure latches a not-ready verdict (`S-lastfm-022`, finding
  phlix-lastfm-028): a throwing ensure now backs off for 5 monotonic minutes
  with one warning per window instead of re-running the failing DDL on every
  playback event, and the not-ready verdict is honest about the state it
  latched.
- Boundary/message batch (`S-lastfm-025`, finding phlix-lastfm-039): six
  mechanical guards, each with a discriminating pin — `decodeObject` refuses
  a list-shaped JSON body instead of admitting it behind the
  `array<string,mixed>` claim (a 200 answering a bare list no longer reads as
  an accepted scrobble); a mid-drain throw hands the throwing job AND its
  untouched tail back to the queue before re-raising into the handler's
  containment (none lost); `lookupStart` clamps a foreign negative
  `start_ticks` to the same floor `recordStart` writes, so `playedSeconds`
  cannot inflate past it; an int-overflowed `@attr` accepted+ignored sum
  renders through a digit-string helper, never exponent notation;
  `api_key`/`shared_secret` longer than the new 255-byte ceilings
  (`MAX_API_KEY_BYTES`/`MAX_SHARED_SECRET_BYTES`, the estate column width)
  are refused to the empty-string shape — `isUsable()` stays false instead of
  signing with junk; and the LogSafety control/format class gains
  `\p{Zl}\p{Zp}` so U+2028/U+2029 cannot forge a second log line.

### Security
- Security (phlix-lastfm-029): sealed the Last.fm signing surface — `LastfmApi::buildApiSig()` is now the private `signParams()`, so holders of the DI-resolved client can no longer mint valid `api_sig` values over arbitrary parameter sets outside the audited dispatch path. The docs worked example keeps full coverage through a narrower public test seam, `signatureInputForTests()`, which exposes only the secret-free parameter-half of the signature input (sorted `key.value` concatenation); the real signed wire dispatches remain pinned end-to-end.

## [1.2.0] — 2026-11-02 (tag `v1.2.0`)

### Fixed

- W-min53 minors batch: `LastfmApi::getSession` now parses inbound session
  fields at the boundary (trimmed, non-empty, ≤64 bytes matching the
  `VARCHAR(64)` columns, ASCII control chars rejected) so a hostile or
  compromised Last.fm response can never persist junk into
  `lastfm_sessions`, and `save()`'s upsert moved from the deprecated
  `VALUES()` spelling (MySQL 8.0.20+) to the row-alias `AS new` form
  (8.0.19+), pinned both ways.
- W-min52 minors batch: the workerman/mysql prepared-statement binding path
  is now exercised end-to-end (`LastfmSessionRepositoryBindingTest` drives
  the real vendor `execute()`/`bindMore()` against a socket-free PDO probe —
  placeholder SQL constant, hostile values never in SQL text, emulated
  prepares pinned off) and the scrobble call site gained its missing
  error-in-200 envelope pin plus a recorded Last.fm docs payload exercising
  the `@attr` verdict parser.
- W-min51 minors batch: README now states the real phpstan level (9, matching
  the CI gate) and the `phpstan.neon` `class.notFound` ignore is narrowed from
  a file-wide blanket to the two measured ItemRepository messages — any new
  unknown-class error in `LastfmPlugin.php` now fails the gate; the three
  snake_case test names in `LastfmPluginConfigureTest` are camelCase.
- W-min50 minors batch: `enabled` is parsed strictly (junk strings such as
  `'false'`, `'no'`, `'off'` and non-scalars no longer enable the plugin via
  loose `== true` comparison — canonical booleans still do), the Overview
  states the true auth split (host performs web-auth and persists session
  keys; the plugin signs and consumes), and `LastfmApi::getSession` +
  `LastfmSessionRepository::save` are annotated as host-mirrored reference
  code with zero plugin-runtime callers.
- W-min49 minors batch: truthful `api_sig` exclusion docs, honest deferred
  migration docblock, documented reserved `expires_at` column, exact
  callback-URL registration step, documented `api_key` non-mask judgment,
  and a debug breadcrumb for now-playing replies missing the documented
  `nowplaying` echo.
- Invalid-session self-heal: a stored session key the API permanently
  rejects (codes 4/9/17/88) now deletes its row so credential replay stops
  and the host UI shows disconnected; cleanup failure is contained with its
  own warning.
- Transient vs terminal classification at the API boundary (transport drop,
  429, 5xx, envelope-29 retryable; permission/item/parse terminal),
  `Retry-After` honored, a per-key pacing floor, and a bounded in-process
  scrobble replay queue drained on stop events — transient failures no
  longer silently drop a submission.
- Every playback-hook throw is contained: the host `ListenerRegistry`
  dispatches without per-listener isolation, so repository/resolver/API
  explosions degrade to one warning line instead of breaking the user's
  playback request.
- Last.fm's per-submission `accepted`/`ignored` verdict is parsed: a 200
  with `scrobbles.@attr.ignored > 0` is a `scrobbleRejected` outcome
  carrying the ignore reason, never a false success.
- The 200-with-error-envelope path is logged and every write outcome is
  consumed — typed `LastfmOutcome` replaced the discarded bool.
- Cooperative HTTP runner: the 1 ms busy-spin is gone, replaced by a
  `Channel(1)` rendezvous pop gated on coroutine context (outside one, the
  blocking stream fallback is chosen with one loud warning); the wait
  ceiling is injected rather than consumed by polling.
- The ghost `config/lastfm.php` (loaded by no code) was deleted; settings
  arrive only via `configure()` from the DB.
- Dependency security updates (`2ffb7db`): phpunit 10.5.64→.66,
  phpstan 2.2.5→2.3.1, workerman/* and nikic/php-parser refreshed.
- Codacy upload step synced to the fail-closed family idiom (`4826087`).

### Changed

- Boot semantics: `onEnable()` is wire-only (zero I/O); the
  `lastfm_sessions` schema is ensured lazily on the first playback event
  (`5f4af20`).
- Settings surface: per-field `tier` classifications added (`d7c3883`).
- Static analysis gate raised to PHPStan level 9 (`aa792cd`).

### Removed

- Dead OAuth controller subsystem and the fake `callback_url` setting
  (`e209fdc`); the fake `username` setting (`5f4af20`). The OAuth handshake
  is host-served (`GET /api/v1/oauth/lastfm[/callback]`).

### Added

- S440 whole-lock security-audit gate and its guard test suite
  (`7a908ed`, `4d2dee7`); PHPStan level-9 CI gate (`aa792cd`).

## [1.1.0] — 2026-07-10 (tag `v1.1.0`)

- Baseline scrobbler: Now Playing + scrobble submission with the official
  >30s / >50% rules, per-user `lastfm_sessions` store, shared-secret-signed
  POSTs (credentials in the request body, never the URL). See the git
  history between the initial releases for itemized detail.
