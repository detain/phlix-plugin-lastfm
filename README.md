# phlix-plugin-lastfm

[![tests](https://github.com/detain/phlix-plugin-lastfm/actions/workflows/test.yml/badge.svg)](https://github.com/detain/phlix-plugin-lastfm/actions/workflows/test.yml)

> Last.fm scrobbler plugin for [Phlix](https://github.com/detain/phlix-server) —
> scrobbles what you play to [Last.fm](https://www.last.fm).

## Overview

Connects a Phlix server to your Last.fm account:

- **Now Playing** — on playback start the plugin calls Last.fm
  `track.updateNowPlaying` so your profile shows what you're listening to in
  real time.
- **Scrobbling** — on playback stop the plugin submits a `track.scrobble`,
  enforcing Last.fm's official rule (track longer than 30 seconds **and** more
  than 50% *played*) measured from where playback started on this server, so
  resuming a half-finished track cannot credit its unplayed beginning.
- **Connection — admin-only, one account today** — the Last.fm link is made
  through the **web-auth** flow served by the host: the host performs the
  authorize + callback handshake and persists one session key per user into
  `lastfm_sessions`; the plugin signs authenticated calls with your shared
  secret and consumes those stored session keys when scrobbling. Both
  handshake routes are registered behind the host's `AdminMiddleware` and the
  only surface that drives them is the admin **Services** page, so a member
  cannot connect their own account: one Connect run links **the admin who
  performed it**, and that is the only user whose playback scrobbles. The
  per-user row shape is the schema's capacity, not a member-facing promise —
  see Connect below.

It subscribes to `phlix.playback.started` and `phlix.playback.stopped`.

## Requirements

Requires a Phlix server at version **1.2.4** or newer. The floor is set by the
newest of the host-side capabilities this manifest shape depends on:

- **Settings delivery** — this plugin receives its persisted settings,
  including the `api_key` / `shared_secret` pair, exclusively through the
  host's `ConfigurableInterface::configure(array $settings)` call on enable:
  the interface was introduced in phlix-shared #31 (shipped first in v0.18.0)
  and settings-on-enable delivery is the host's 1.2.0 release (phlix-server
  #522). That call is the only channel by which dialog values reach
  `LastfmConfig`, and the scrobbler consumes the playback-events envelope
  (`phlix.playback.started` / `phlix.playback.stopped`) as contracted in that
  same host era.
- **`link` / `link_text` field-help keys** — accepted by the host's manifest
  validator from the phlix-shared v0.19.0 line (server tags 1.2.1+,
  phlix-server #523); before that a link-carrying manifest failed install as
  invalid.
- **`tier` classification** — every setting in this manifest carries a
  `tier` key, which the host's closed (`additionalProperties: false`)
  manifest schema first admits in phlix-shared **v0.43.0** (measured against
  the shared schema on disk 2026-12-23). No *released* server bundles that
  schema line: the newest release, v1.2.3, pins phlix-shared 0.20.0, whose
  settings schema rejects `tier` outright — so the old `1.2.0` pin was
  uninstallable on every released host, not merely understated.

1.2.4 is the lowest server version that can carry all three; it matches the
sibling trakt plugin's floor, raised for the same schema surface. The host
enforces the floor at install time — the plugin loader's
`satisfiesServerVersion()` check compares this pin against the server's
`Phlix\Common\Version::STRING` — and releases currently report `1.2.3`, so
installs of this manifest are refused on every tagged host until a >= 1.2.4
server ships. That is the honest state of this dependency set, not a bug in
the version check.

## Install

From the Phlix admin **Plugins** section, paste this repo's URL:

```
https://github.com/detain/phlix-plugin-lastfm
```

…or from the CLI:

```bash
php bin/phlix plugin:install https://github.com/detain/phlix-plugin-lastfm
```

## Settings

Configure these in the Phlix admin **Plugins → Configure** dialog.

| Setting | Type | Required | Default | Description |
|---|---|---|---|---|
| `enabled` | boolean | no | `false` | Master on/off for Last.fm scrobbling. Parsing is strict. A real boolean, or a canonical true string (`'true'`, `'1'`, `'on'`, `'yes'` — case-insensitive), enables it. The canonical false strings (`'false'`, `'0'`, `'off'`, `'no'`, `''`) disable it. Anything else — junk strings such as `'banana'`, numbers other than `1`/`0`, `null`, arrays — stays disabled. |
| `api_key` | string | **yes** | — | Your Last.fm API key. Create a free API account at [last.fm/api/account/create](https://www.last.fm/api/account/create). The scrobbler reads this key only from this dialog; until the legacy global lastfm.api_key host overlay is retired, both stores must hold the same value. |
| `shared_secret` | string (secret) | **yes** | — | The "Shared secret" shown next to your API key on your [Last.fm API accounts](https://www.last.fm/api/accounts) page. Used to sign authenticated requests. The scrobbler signs with this secret only from this dialog; if it diverges from the legacy global lastfm.shared_secret host overlay, scrobbles fail with Last.fm error 13 (INVALID_SIGNATURE). |
| `cleanup_orphan_state` | boolean | no | `false` | **Advanced.** Opt-in delete of durable playback-state rows a *previous install* left behind. Default off: the enable-time orphan leg keeps the rows and logs one warning naming the counts. Turn it on and the leg deletes them — scoped to rows this install provably cannot own (older than the host's `plugins.installed_at` for this plugin) that can still suppress a new listen; live `queued`/`submitting` retry rows and in-window resume offsets are never removed, and the host-owned `lastfm_sessions` table is never touched. See "Uninstall and orphaned durable state" under Development. This setting is unreleased post-`1.2.0` master — see the release-boundary marker under "Durable retry queue and playback state". |

> **Interim credential contract — read before debugging a divergence.** The
> dialog values above are the **only** source the scrobbler reads: the plugin
> builds its request-signing client solely from its own settings blob. The
> host's web-auth handshake is a separate consumer — it reads the legacy global
> overlay only: the `lastfm.api_key` / `lastfm.shared_secret` / `lastfm.enabled`
> rows in the host's `server_settings` store, applied over `config/lastfm.php`
> (which itself pulls `LASTFM_API_KEY` / `LASTFM_SHARED_SECRET` /
> `LASTFM_ENABLED` from the environment), and never consults this dialog. That
> dual surface is being retired pending a host-side ruling; until it
> lands, **keep both stores holding identical `api_key` and
> `shared_secret` values.** The overlay is also **baked at boot** — the
> handshake controller is built when its routes are registered — so after
> filling or editing it, **restart the server** before clicking Connect.
> If they diverge:
>
> - **Host overlay filled, dialog empty** — the UI shows Connected (the status
>   endpoint re-reads the overlay per request), but the plugin is not usable
>   and nothing scrobbles.
> - **Dialog filled, host overlay empty** — Connect fails: the handshake has
>   no API key with which to start the auth request, and the browser bounces
>   to `/app/admin/services?lastfm=not_configured`. Provision the overlay
>   (`server_settings lastfm.*` or the `LASTFM_*` env) and restart.
> - **Both filled but different** — the session key is minted under the host's
>   pair while scrobbles are signed with the dialog's copy: every scrobble is
>   rejected with Last.fm error 13 (`INVALID_SIGNATURE`) — a terminal config
>   fault that never self-heals — or surfaces as invalid-session codes
>   (9, 17, 88), which purge the **host-owned** `lastfm_sessions` row on
>   every reconnect: a silent purge loop. A broken pairing can also answer
>   legacy code 4 (input/parameter-class rejection); that code is
>   deliberately **not** purged, so seeing it never means the stored session
>   went bad.
>
> This wording is interim and finalizes when the host-side overlay
> retirement lands.

> The web-auth "Connect Last.fm" handshake (authorize + callback; the host's
> routes spell it `oauth`) is served by the **host** at
> `GET /api/v1/oauth/lastfm` and `GET /api/v1/oauth/lastfm/callback`.
> The `cb=` URL the host sends to Last.fm is resolved by the estate
> `CallbackUrl` allowlist law — **never blindly from the request `Host:`**:
> an operator-set `callback_url` counts only when it comes from the host's
> env/config-file — `LASTFM_CALLBACK_URL`, read by `config/lastfm.php`. It is
> **not** a dialog field, and the settings overlay map carries no
> `lastfm.callback_url` key, so nothing written through the admin UI or the
> plugin-settings store is ever consulted here. A set value counts
> only if it is absolute *and* its path is exactly
> `/api/v1/oauth/lastfm/callback`, and otherwise the request host is trusted
> only when it matches the server's `PHLIX_DOMAIN` exactly (the value
> `scripts/install.sh --domain` records; a port carried there is kept). If
> neither branch yields a trusted callback, Connect fails closed: the browser
> bounces to `/app/admin/services?lastfm=not_configured` and no auth request is
> minted. The plugin manifest itself declares no `callback_url` setting.
> Session keys are stored in `lastfm_sessions` per user row and consumed by the
> scrobbler — but the handshake is admin-gated, so today only the connecting
> admin ever has a row (see Connect below).

### Where to get your credentials

1. Sign in to Last.fm and open [**Create an API account**](https://www.last.fm/api/account/create).
2. Fill in the application name/description. For the **Callback URL**,
   register the exact URL the host will send as `cb=` — under the default
   (no `LASTFM_CALLBACK_URL` override) that is
   `https://<PHLIX_DOMAIN>/api/v1/oauth/lastfm/callback`, where
   `<PHLIX_DOMAIN>` is the server's allowlisted host exactly as configured
   (including its port if that value carries one). The host sends that URL on
   every auth request, and Last.fm validates the request against this
   registered URL, so a different or query-strewn value fails the handshake.
3. Copy the **API key** into `api_key` and the **Shared secret** into `shared_secret`.
4. Save the dialog with `enabled` switched on — that master switch starts the scrobbler.

`api_key` is deliberately **not** marked `secret` while `shared_secret` is:
a Last.fm API key is a public client identifier — the web-auth flow embeds it
in the browser-facing authorization URL by design — whereas the shared secret
is signing material that never leaves the server and is masked in the admin UI.

### Session-row lifecycle (no foreign keys, by decision)

`lastfm_sessions.user_id` links to the host `users` table without a
database-enforced foreign key. That mirrors the host: its 023 and 089
migrations create the table with no FK, and the plugin's DDL is compared
against that host shape by `tests/Unit/LastfmMigrationsParityTest` — an FK
added on the plugin side alone would fork the exact schema the parity guard
pins. (The estate's FK usage is selective rather than absent: identity-domain
tables carry foreign keys; plugin-mirrored integration tables like this one
do not.)

Row removal is therefore owned by code, not the storage engine:

- **Disconnect** deletes the row on both paths — the host's
  `LastfmSessionRepository::delete()` when an admin disconnects the account,
  and the plugin's invalid-session self-heal when Last.fm rejects a stored
  key.
- **User deletion** is the one path that can leave an orphan: the host
  deletes users with a single-table `DELETE FROM users`, so a session row of
  a deleted user may outlive it. The orphan is inert — no read ever consults
  `lastfm_sessions` without a live `user_id` — and sweeping such rows is a
  host-side cleanup duty, not something this plugin does to the host's table.

### Session-key at-rest storage (cipher leg — auto-activation at enable)

`lastfm_sessions.session_key` holds long-lived Last.fm bearer keys, and the
durable retry queue persists the same secret in
`lastfm_scrobble_claim.session_key`. The plugin's repository carries an
OPTIONAL at-rest cipher leg —
the shared v0.60.0 `TokenCipherInterface` SSOT
(`Phlix\Shared\Security\SodiumTokenCipher`): with a cipher wired, writes are
stored under the frozen `v1:` envelope and reads decrypt transparently;
untagged legacy rows pass through the decrypt unchanged, so plaintext and
ciphertext rows coexist across a transition. A recognised-but-failed
envelope reads as "not connected" (re-authorization) rather than handing raw
ciphertext to Last.fm, and a cipher-less read refuses `v1:` rows outright —
a short-plaintext envelope would otherwise slip through the 64-byte
session-field boundary.

**Activation is automatic at enable — no host cooperation.** Whenever the
key ladder below yields a usable key, `onEnable()` rebinds BOTH the session
repository and the durable state store onto the shared cipher before the
scrobbler is built (`src/LastfmPlugin.php`: `resolveTokenCipher()`,
`wireTokenCipher()`, `wireStoreTokenCipher()`). The resolution ladder is
file-first, env-fallback — the same idiom the server's own trakt wiring uses
(`TraktOperatorConfig`):

1. **Host file tier** — the `token_encryption_key` entry of the host's
   `config/scrobblers/trakt.php`, located by a bounded upward probe from
   this plugin's install directory (four candidates deep, covering both the
   `var/plugins` and `vendor/detain` install shapes; a local include of a
   host-owned config file — never DB, never network). The shipped host file
   seeds that entry from the env var below at include time, so
   env-provisioned installs resolve byte-identically while operators who
   hardcoded the file literal are reached too (finding lastfm-017).
2. **Env fallback** — `TRAKT_TOKEN_ENCRYPTION_KEY`.

The verdict is memoized once per enable (one file read, at most one shared
`fromConfig()` billing), and the fail-closed posture holds: absent, empty,
unusable, unreadable or unbindable key material leaves the
container-resolved wiring cipher-less — byte-identical legacy
plaintext-at-rest writes, `v1:` rows refused loudly on read, and the wire
step never queries, never throws, never crashes boot. The cipher-less steady
state is loud, not silent: an enable whose durable store reaches the
scrobbler without a cipher logs exactly one plugin-side operator warning
naming the failed arm (see Troubleshooting; on the unusable-key arm the
shared cipher's own throttle adds a second once-per-channel line, so that
arm shows two).

**This is the Trakt key — shared, and rotation is cross-service.** The env
var and the file entry carry the Trakt plugin's token-encryption key:
sharing one key across the scrobbler token stores is the server's chosen
posture, and S-lastfm-016 kept the sharing (a LASTFM-specific variable would
be an owner decision, not a silent drift). The consequence to plan around is
rotation: `v1:` envelopes are bound to the key that sealed them, so rotating
`TRAKT_TOKEN_ENCRYPTION_KEY` rotates every scrobbler's stored tokens at once.
Session rows sealed under the old key decrypt-fail and read as "not
connected" until an admin runs Connect again; queued durable claims sealed
under the old key refuse at each drain — costing an attempt each time —
until they settle `terminal` or the 24 h TTL makes them invisible. Drain (or
accept the loss of) the durable backlog before a rotation, and reconnect
sessions after it.

**Per-table width truth (both lag legs closed).** The `v1:` envelope needs
column width: the worst case for a 64-byte-capped session key measures 143
bytes (`v1:` + base64 of a 24-byte nonce + 64 bytes of ciphertext + a
16-byte tag).

- `lastfm_sessions.session_key` is VARCHAR(255): the owner widened the live
  host table (proven 2026-12-12) and phlix-server forward migration 145
  mirrors that widening in the server repo (a guarded MODIFY over the 089
  create, whose bytes stay verbatim history), so a real-length `v1:`
  envelope fits on live and fresh boxes alike. The table is host-owned: the
  plugin issues exactly one guarded `MODIFY user_id` against it (the
  023-era `CHAR(36)` repair) and no ALTER against the session-key column
  either way — a legacy host that has not run 145 is a host-side gap. The
  parity guard rosters 145's exact shape (`HOST_LATE_ALTERS`) and carries
  one NEW declared `SHAPE_LAG` on this table: the plugin's create spells
  `session_key` `COLLATE utf8mb4_bin` (binary-safe opaque keys) as a
  create-side lead over the host's case-insensitive default — legacy
  convergence there belongs to a host forward migration, not to a plugin
  ALTER.
- `lastfm_scrobble_claim.session_key` is VARCHAR(255) too — and a legacy
  64-char claim column is repaired **by the plugin itself**, no owner ALTER
  required: the S-lastfm-006 shape-parity batch widens it at the first
  schema-ensure (see Durable retry queue below). Before that leg shipped,
  keying a lagged box was a durability hazard: the 89–143-byte envelope
  INSERT IGNOREd into a 64-char column was silently TRUNCATEd — the
  ciphertext destroyed (never a plaintext leak), the queued scrobble
  stranded until the TTL. That hazard is closed.

A cipher-less wiring leaves today's plaintext shape fully honest either
way: until a key is provisioned, anyone with database read access can read
these session keys — protect the database accordingly, and note that
revoking access on the Last.fm account page invalidates a leaked key (the
plugin's self-heal and the host's reconnect paths delete or replace the
row).

> **Release boundary.** The cipher leg described here is **unreleased**: the
> `1.2.0` tag (2026-11-02) predates it and the manifest still reads `1.2.0`.
> A v1.2.0-tagged consumer has neither the cipher nor the durable queue.
> Both ship with the next owner cut (proposed `1.3.0`); delete this marker
> when that release lands.

### Durable retry queue and playback state (operator truth)

> **Release boundary.** Everything in this section is **unreleased**
> post-`1.2.0` master (proposed cut: `1.3.0`). A v1.2.0-tagged consumer has
> no durable state at all; delete this marker when the release lands.

Two plugin-owned tables back the cross-worker scrobble state, created
lazily on the first playback event by the same deferred schema-ensure that
mirrors `lastfm_sessions` (never at boot):

- `lastfm_playback_start` — the resume offset for an in-progress
  (session, item) play, so a stop landing on a DIFFERENT worker measures
  watched time from the stored offset instead of assuming zero.
- `lastfm_scrobble_claim` — one verdict row per (session, item) pair:
  `queued` (transient failure awaiting replay), `submitting` (a worker owns
  the in-flight submission), `done` (accepted), `terminal` (rejected for
  good). The pair key admits exactly one live row — the cutoff-guarded
  INSERT is the atomic cross-worker dedupe.

**The 24 h claim TTL.** One expiry instant governs every leg of the store:
`CLAIM_TTL_SECONDS = 86400`. A row whose `updated_at` is older than 24 h is
invisible to every read and free to be overwritten by the next listen for
the same pair (the upsert is guarded by the same cutoff — phlix-lastfm-034
closed the window where a dead standing row silently swallowed a new
listen). What that means at the keyboard: a stale `done`/`terminal` verdict
suppresses an identical new listen for up to 24 h, and a row orphaned in
`submitting` by a worker crash is neither replayable (the drain admits only
`queued`) nor replaceable until the same window passes. A throttled sweep
(`SWEEP_THROTTLE_SECONDS = 3600`, at most once per hour per worker) deletes
expired rows to bound the tables between the TTL reads that already make
them invisible.

**The ALTERs the plugin issues itself.** `CREATE TABLE IF NOT EXISTS`
cannot revise a present table, so legacy boxes ride guarded, replay-safe
ALTER legs on the schema-ensure — each latched once per process behind a
named `GET_LOCK`, issued as one grouped statement per deviating table, zero
DDL on a fresh install. The full roster, stated in the repo so it never
again lives only in a side register:

- TTL-sweep index on the claim table (S-lastfm-010):
  `ALTER TABLE lastfm_scrobble_claim ADD KEY idx_claim_updated_at (updated_at)`
- column-shape batch (S-lastfm-006, curing findings lastfm-005 / -031 /
  -032):
  `ALTER TABLE lastfm_playback_start MODIFY session_id VARCHAR(64) COLLATE utf8mb4_bin NOT NULL, MODIFY started_at BIGINT NOT NULL DEFAULT 0`
  and
  `ALTER TABLE lastfm_scrobble_claim MODIFY session_id VARCHAR(64) COLLATE utf8mb4_bin NOT NULL, MODIFY session_key VARCHAR(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '', MODIFY scrobble_timestamp BIGINT NOT NULL DEFAULT 0, MODIFY not_before_at BIGINT NOT NULL DEFAULT 0`
  — the claim `session_key` widening is the cipher-fit leg; the BIGINT moves
  take the three epoch columns off signed INT (the 2038 ceiling); the
  collation revisions put the opaque pair-anchor and key columns on
  binary-safe `utf8mb4_bin` (under the case-insensitive table default, two
  keys differing only by case or accent collapse into the same PK row).
  `utf8mb4_bin`, not `ascii_bin`: narrowing a live column's CHARSET
  converts data and can throw on a corrupt non-ASCII row, poisoning the
  schema-ensure forever.
- The sessions side is the one repair the plugin does **not** issue against
  a present host table beyond its single 023-era `user_id` MODIFY: the
  width leg is host forward migration 145 (see the cipher section above).

Provisioning consequence: the server DB user needs `ALTER` privilege on
legacy installs, not just `CREATE` — without it the ensure throws, the
scrobbler latches a not-ready verdict with a 5-minute backoff, and
scrobbling stays off loudly until the grant is fixed (see Troubleshooting).

**Uninstall inherits these rows.** The host's uninstall path performs zero
table handling, so a reinstall adopts the previous install's durable state;
the enable-time orphan leg detects that and by default keeps the rows and
logs one warning. See "Uninstall and orphaned durable state" under
Development.

## Connect (admin-only Web Auth)

Two preconditions the dialog cannot satisfy on its own:

1. **The legacy overlay must supply the credentials.** The host's handshake
   gate reads only the global overlay — `server_settings` `lastfm.api_key` /
   `lastfm.shared_secret` / `lastfm.enabled`, applied over `config/lastfm.php`
   (`LASTFM_*` env) — never this plugin's dialog. Fill the overlay with the
   same values as the dialog.
2. **Then restart the server.** The overlay and the env are read once, at
   boot, when the Web Auth routes are registered; an overlay filled (or edited)
   without a restart still bounces, because the running gate holds the old
   config.

The link is also **admin-only**: both handshake routes sit behind the host's
`AdminMiddleware` and the only surface that drives them is the admin
**Services** page, so a non-admin member is refused before any auth request is
minted — members cannot connect their own accounts. One Connect run links
**the admin who performed it**, and since the scrobbler submits only for a
user who has a session row, every listener's plays scrobble to that **one**
Last.fm account (a member with no row scrobbles nothing). The per-user
`lastfm_sessions` shape is the schema's capacity for a future member-facing
flow, not a promise of one today.

With the overlay provisioned, the server restarted, and `enabled`, `api_key`
and `shared_secret` configured, the account link is driven entirely by the
**host** — the plugin never touches the handshake, it only consumes the rows
the host persists. The journey:

1. **Authorize** — `GET /api/v1/oauth/lastfm` resolves the callback per the
   allowlist law above, mints a CSRF `state`, and 302s the browser to
   `https://www.last.fm/api/auth/?api_key=…&cb=<resolved-callback>?state=…`.
   If the boot-baked config is unusable — no overlay, or an overlay filled
   without the restart above — or no trusted callback can be derived, the click
   bounces to `/app/admin/services?lastfm=not_configured` **before** any state
   is seeded — that bounce is itself a silent-disable signal (see
   Troubleshooting).
2. **Allow on Last.fm** — the connecting admin approves the connection;
   Last.fm redirects back to the registered callback with `&token=` appended.
3. **Callback** — `GET /api/v1/oauth/lastfm/callback` validates `state`
   first (unknown, expired, or cookie-mismatched states are refused before any
   token exchange happens), then exchanges the token via Last.fm
   `auth.getSession` and upserts one session-key row for **the admin whose
   browser session initiated step 1** into `lastfm_sessions`.
4. **Result** — 302 back to `/app/admin/services?lastfm=connected` on success;
   `?lastfm=error` on a missing/invalid token, a failed exchange, a forged or
   expired `state`, or config that stopped being usable mid-handshake.

A freshly connected admin can take up to 60 seconds to scrobble if this worker
had recently cached their no-session state (`NEGATIVE_SESSION_CACHE_SECONDS`);
the cache self-heals on that TTL. The invalid-session self-heal (the
session-cleared path in Troubleshooting) purges a cached absence immediately;
an admin disconnect only removes the stored row, so any cached absence there
ages out on the same TTL.

## Verify

- **Connection state** — `GET /api/v1/admin/services/lastfm/status` (admin
  auth) answers `{"connected": true, "username": "3f2a9c14-…", "api_key_set":
  true}`. The host stores no Last.fm display name for this flow: `username`
  echoes the operator-set `LASTFM_USERNAME` when one exists and otherwise the
  **UUID of the connected user** — a UUID in that field is the expected
  answer, not a broken lookup. `connected` is keyed to the **requesting**
  admin's own row, and `api_key_set` re-reads the overlay per request, so it
  can report true while the boot-baked Connect gate still bounces until a
  restart. The host's Services page reflects it.
  `POST /api/v1/admin/services/lastfm/disconnect` deletes the stored session
  row.
- **Enable** — a successful enable logs one `info` line, `Last.fm plugin
  enabled`. A boot that logs *nothing at all* from this plugin means the
  config bail below was taken.
- **Now Playing** — start a track; within a few seconds the Last.fm profile
  shows it (`track.updateNowPlaying`).
- **Scrobble** — play a track longer than 30 seconds for more than half its
  length, then stop; the scrobble lands on the profile (subject to the pacing
  and retry windows below). Submissions that fail are logged loudly with the
  Last.fm reason — a silent profile with no log lines means one of the
  silent-disable states in Troubleshooting, not a lost request.

## Limits and pacing

- **Scrobble rule** — Last.fm only credits tracks longer than
  `MIN_DURATION_SECONDS` (30 s) **and** played for more than
  `MIN_PLAYED_FRACTION` (50%) of their length. "Played" is measured from the
  **stored start offset** for this (session, item) pair — resuming a
  half-finished track cannot credit its unplayed beginning — and
  `startedAt` is sent as `now − played`, so a resumed play reports an honest
  shifted timestamp.
- **Per-worker pacing** — every `LastfmApi` instance enforces a minimum
  200 ms gap between dispatches (`DEFAULT_MIN_INTERVAL_SECONDS = 0.2`). That
  floor is **per worker process, not per API key**: a host running N workers
  pointed at the same `api_key`/session can present up to N× the single-worker
  rate to Last.fm's key-level throttle. There is deliberately no
  cross-process pacing coordination; expect key-level throttling at scale,
  which the transient-retry machinery below absorbs.
- **Transient failure class** — a submission is retried only when it is
  transport-level failure (status `0`), HTTP `429`, HTTP `>= 500`, or Last.fm
  envelope error `29` (`RATE_LIMIT_ENVELOPE_CODE`). Everything else —
  including **all** 4xx and any 3xx — is terminal: re-driving a rejection
  burns quota and cannot heal it.
- **Retry-After ceiling** — a numeric `Retry-After` on a throttle response is
  honoured up to `MAX_RETRY_AFTER_SECONDS` (3600 s); hints above the ceiling
  are reported in the log but **not** honoured, and the default
  `DEFAULT_RETRY_BACKOFF_SECONDS` (60 s) backoff applies instead. HTTP-date
  `Retry-After` is deliberately not parsed. Jitter only ever **grows** a wait
  (multiplier in `[1.0, 1.25]`), never shortens it.
- **Queue bounds** — the in-process retry queue holds at most
  `MAX_RETRY_QUEUE_SIZE` (50) entries per worker; overflow drops the **oldest**
  pending submission with a loud warning. Each queued scrobble gets at most
  `MAX_SCROBBLE_ATTEMPTS` (3) submission attempts before it is dropped with a
  warning. Durable queue claims wait in the state store across workers and
  drain with a bounded budget per playback event (at most
  `MAX_DRAIN_PER_EVENT = 8` claims fetched per event, admitted only while
  `MAX_DRAIN_SECONDS = 2.0` of wall time remains — the ceiling-1 era ended
  with S-lastfm-019/020: one admission per event let a sparse-stop host lose
  backlog to the TTL un-replayed) so backlog can never stall the event
  loop. A drain that stops on a full batch logs the durable queue depth
  (`Last.fm durable scrobble queue depth beyond this event's batch`) — if
  that line is routine on your host, replays are waiting longer than the
  24 h TTL tolerates. Since S-lastfm-018 that
  window is enforced as a WALL CLOCK over the replay's own await — the
  transport clamps its timeout to the remaining budget and a dispatch that
  finds it spent is declined — while the event as a whole runs under
  `EVENT_WALL_CLOCK_SECONDS` (the window plus one full request budget plus
  margin), which is wide enough that the clamp never truncates an honest
  scrobble. Durable rows live under
  the 24 h claim TTL (`CLAIM_TTL_SECONDS = 86400`) — see "Durable retry
  queue and playback state" above (unreleased post-`1.2.0` master).
- **Circuit breaker** — `BREAKER_FAILURE_THRESHOLD` (5) consecutive transient
  scrobble failures open a per-process breaker for
  `BREAKER_COOLDOWN_SECONDS` (300 s): dispatch pauses while it is open and
  resumes automatically after the cooldown.

## Troubleshooting (silent-disable map)

The plugin is deliberately boot-safe and fail-soft: none of the states below
throw — each degrades to "no scrobbles" and leaves one exact line in the server
log. If scrobbles stop moving, grep the host log for these messages (all are
quoted verbatim from `src/`):

| Log line (level) | State | Remedy |
|---|---|---|
| `Last.fm plugin not enabled: config incomplete or disabled` (debug) | `enabled` off, or `api_key`/`shared_secret` empty — `LastfmConfig::isUsable()` is false, and `onEnable()` bails before resolving anything | Complete the settings and re-enable; see Settings above |
| `Last.fm plugin not enabled: session storage unavailable (no LastfmSessionRepository binding) — scrobbling stays off until the host provides it` (warning) | The host container cannot serve the session repository the connect flow writes into, so the plugin refuses to half-enable | Host-side wiring/upgrade problem — the host must bind `LastfmSessionRepository`; scrobbling stays off until it does |
| `Last.fm migration runner not registered in container, skipping` (debug) | No DDL runner in the container, so the deferred schema-ensure is skipped entirely — none of the plugin's three tables is ensured here. `lastfm_sessions` exists only if the host's own migrations created it (it is host-mirrored); the plugin-owned pair `lastfm_playback_start` / `lastfm_scrobble_claim` is never created, so the scrobbler degrades to process-local state | Host-side registration problem; register `LastfmMigrationRunner` (or fix the container wiring) before durable scrobbling can activate |
| `Last.fm migration runner failed — schema ensure stays pending for the next event` (warning) | The lazy schema-ensure threw on a playback event. The ensure covers three tables: the host-mirrored `lastfm_sessions` (CREATE only when absent, plus its one guarded `user_id` MODIFY) and the plugin-owned pair `lastfm_playback_start` / `lastfm_scrobble_claim` (CREATE plus the TTL-index and column-shape ALTER legs). Most commonly the server's DB user lacks `CREATE` (fresh install) or `ALTER` (a legacy box running the parity legs) | Grant `CREATE` — and on any install predating the durable/shape legs, `ALTER` — to the server DB user; a throwing run latches a not-ready verdict replayed at most once per 5-minute backoff window, and never blocks boot |
| `Last.fm scrobble refused: start offset unknown — refusing to credit the full playhead` (warning) | A stop arrived with no recorded start for that (session, item) pair — e.g. the server restarted mid-play, the in-process start LRU (`MAX_START_CACHE`, 256 entries) rolled over, or the durable store lost the row | Expected for orphaned stops; a fresh play start re-seeds the offset and scrobbles normally |
| `Last.fm session cleared — the API rejected the stored session key; reconnect required` (warning) | Last.fm returned invalid-session envelope error 9, 17 or 88: the stored key is dead (revoked or out of sync), so the plugin deletes the row and drops that user's queued scrobbles and claims | Have an admin run Connect again — the row is re-minted for whoever initiates the handshake, and the handshake is admin-only (see Connect above); after the reconnect, expect up to the 60 s negative-cache window above |
| `Last.fm INVALID_SIGNATURE — configured API secret pairing is broken; fix config, no reconnect can heal it; stored session NOT purged` (error) | Envelope error 13: the configured `shared_secret` does not pair with `api_key` (or was rotated on Last.fm without updating here). The session is deliberately **not** purged — reconnecting cannot fix a config fault | Re-copy the shared secret from the Last.fm API account page into `shared_secret` |
| `Last.fm scrobble circuit breaker open — dispatch paused after consecutive transient failures` (warning) | 5 consecutive transient failures tripped the per-process breaker; scrobble dispatch is paused for 300 s (skips are logged at debug as `Last.fm scrobble dispatch skipped: circuit breaker open`) | Normally self-heals after the cooldown; if it recurs, check Last.fm status and your aggregate per-key rate (N workers × 0.2 s floor) |
| `Last.fm scrobble retry queue overflow — oldest submission dropped` (warning) | More than 50 failed submissions were pending in one worker's in-process queue | Reduce per-key pressure (fewer workers per Last.fm account, or accept drops); see Limits above |
| `Last.fm queued scrobble dropped after exhausting retries` (warning) | A queued scrobble used all `MAX_SCROBBLE_ATTEMPTS` (3) attempts | Check the preceding `Last.fm queued scrobble attempt failed` lines for the Last.fm reason |
| `Last.fm scrobble state store unavailable — falling back to in-process state` (warning; variants end `— submission skipped`, `— queue entry lost`) | The durable state store (start offsets / cross-worker queue) is unreachable, so behaviour degrades to process-local state and the named action is lost | Check database connectivity; scrobbles in flight during the outage may not survive the worker |
| `Last.fm durable playback state from a previous install detected — rows kept (set cleanup_orphan_state=true to delete them; stale verdicts suppress identical listens until the 24h TTL)` (warning) | A reinstall inherited durable rows from a previous install that can still bite a new listen — settled `done`/`terminal` verdicts inside the 24 h window, plus aged-out start rows (see "Uninstall and orphaned durable state" under Development) | Expected after a reinstall; the 24 h claim TTL (`CLAIM_TTL_SECONDS = 86400`) ages them out on its own — or set `cleanup_orphan_state=true` to have the next enable delete them transactionally |
| `Last.fm durable playback state is active with NO token cipher — session keys persist PLAINTEXT at rest:` (warning; the line names the failed arm and ends `Set TRAKT_TOKEN_ENCRYPTION_KEY or the token_encryption_key entry in the host config/scrobblers/trakt.php to envelope them.`) | The durable store reached the scrobbler without a cipher. The arm it names: `unset` / `empty` / `unreadable` / `missing-class` / `unusable` key material, or `connection-unbound` / `connection-foreign` (a usable key resolved but the host MySQL binding could not take the rebind). Exactly one plugin-side line per enable, with a `cipher_arm` context field; on the `unusable` arm the shared cipher's throttle adds its own once-per-channel line, so that arm shows two | Provision the key — the `token_encryption_key` entry in the host's `config/scrobblers/trakt.php` (file tier) or `TRAKT_TOKEN_ENCRYPTION_KEY` (env fallback) — and re-enable; a missing/foreign `Connection` binding is host wiring. Plaintext at rest is the disclosed steady state until then |
| `Last.fm playback state cipher wiring skipped: no Connection binding for a keyed rebind — the scrobble queue stays cipher-less` (debug) | A usable key resolved, but the host container binds no `Workerman\MySQL\Connection`, so the durable queue could not be rebound onto the cipher | Host-side container wiring; the queue rests keys plaintext meanwhile — the operator warning row above names this arm (`connection-unbound`) |
| `Last.fm playback state cipher wiring skipped: Connection binding is not a Workerman MySQL Connection — the scrobble queue stays cipher-less` (debug) | A usable key resolved, but the host's `Connection` binding is a foreign object, so the durable queue could not be rebound | Host-side container wiring; rides with the operator warning (`connection-foreign`) |
| `Last.fm session repository cipher wiring skipped: no Connection binding for a keyed rebind — sessions stay cipher-less` (debug) | A usable key resolved, but no `Workerman\MySQL\Connection` binding exists, so `lastfm_sessions` writes stay cipher-less | Host-side container wiring; sessions rest plaintext at the same disclosed posture |
| `Last.fm session repository cipher wiring skipped: Connection binding is not a Workerman MySQL Connection — sessions stay cipher-less` (debug) | A usable key resolved, but the host's `Connection` binding is a foreign object, so the repository rebind was refused | Host-side container wiring |

Connect has one **log-free** silent disable: a bounce landing on
`/app/admin/services?lastfm=not_configured` means either the config is not
usable or the host refused to derive a trusted callback — verify the
`PHLIX_DOMAIN` value matches the host you browse to (see the blockquote under
Settings), or set an exact-path `callback_url` in the host's env/config-file
(`LASTFM_CALLBACK_URL`) — it is not a dialog or plugin-settings key. A third
cause is the boot-bake: the overlay is filled but the server has not been
restarted since, so the running handshake still sees the old config (see
Connect above).

## Development

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse
php scripts/security-audit-check.php
```

Static analysis is configured in `phpstan.neon` (level 9 over `src`).

The two cross-repo guard tests — `tests/Unit/LastfmSignatureVectorsTest`
(host-twin signing arm) and `tests/Unit/LastfmMigrationsParityTest` (host
DDL read) — need the `phlix-server` checkout beside this repo; on a
plugin-only CI checkout (what `.github/workflows/test.yml` runs) those
arms mark themselves skipped by name. A plugin-only green run therefore
does not convict host-side signing or DDL drift: the estate/server job is
the enforcement venue for the pinned parity.

`scripts/security-audit-check.php` audits the whole of `composer.lock` — runtime
**and** `require-dev` dependencies — via `composer audit --locked`, and runs in CI
as the blocking `composer-audit` job in `.github/workflows/test.yml`.

The entry class is `Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin` (implements
`Phlix\Shared\Plugin\LifecycleInterface` and
`Phlix\Shared\Plugin\ConfigurableInterface`). It runs inside a Phlix server host,
which provides the playback/library services at runtime. `onEnable()` is
boot-safe — it only wires collaborators and subscribes events (the one
sanctioned exception: the cipher ladder's local include of the host's
`config/scrobblers/trakt.php`, memoized to one read per enable) — so the
plugin schema is ensured lazily on the first playback event, when
`LastfmScrobbler` invokes the deferred `LastfmMigrationRunner` closure.
The runner covers all three tables: the host-mirrored `lastfm_sessions` —
which also reconciles a legacy `CHAR(36)` `user_id` column to the canonical
`VARCHAR(36)` host shape (replay-safe, fires at most once) — and the two
plugin-owned durable tables with their TTL-index and column-shape ALTER
legs (see "Durable retry queue and playback state" above). Only
per-user session keys are persisted; disabling the plugin removes nothing.

#### Uninstall and orphaned durable state

Uninstall truth, stated honestly: the host's uninstall path performs zero
table handling and never invokes the migrations' `down()` legs, so no
plugin table is dropped by uninstall today. `down()` exists for a future
host rollback and drops only the two plugin-owned tables
(`lastfm_playback_start`, `lastfm_scrobble_claim`); the sessions `down()`
is a deliberate no-op because `lastfm_sessions` is host-owned. Because
nothing drops the plugin's durable state, a reinstall can inherit the
previous install's rows, whose stale `done`/`terminal` verdicts suppress
identical new listens until the 24 h TTL ages them out. The enable-time
(orphan) leg detects this and by default keeps the rows and logs one
warning naming the counts; set the `cleanup_orphan_state` setting (off by
default) to have the plugin delete its own durable rows when such orphans
are found. It never touches `lastfm_sessions`. The whole durable surface
in this block is unreleased post-`1.2.0` master — see the release-boundary
marker under "Durable retry queue and playback state".

**What "orphan" means here, precisely (S-lastfm-004 r1).** The leg is a
comparison, not a row count: it reads the host's `plugins.installed_at`
for this plugin as an *install floor* and counts only rows stamped before
that floor **and** still able to bite a new listen — a settled `done` or
`terminal` verdict inside the 24 h window, plus start rows already aged out
of the read window. A normal restart of an active box therefore counts zero
orphans and logs nothing: your own live queue is never misdiagnosed as a
previous install's. Turning the knob on cannot cost you the pending retry
queue or a resume offset mid-play — `queued`/`submitting` rows and
in-window start rows are out of scope by construction — and the two deletes
run in one transaction, so the cleanup is all-or-nothing. If the host row
carries no usable `installed_at` (a foreign schema, an unreadable answer, a
floor the database cannot place in its own past), the leg stands down
instead of guessing.

## License

MIT — see [LICENSE](LICENSE).
