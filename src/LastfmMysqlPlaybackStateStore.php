<?php

/**
 * LastfmMysqlPlaybackStateStore.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm;

use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable;
use Phlix\Shared\Security\TokenCipherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Workerman\MySQL\Connection;

/**
 * MySQL-backed durable playback state (the plugin-owned tables created
 * by {@see CreateLastfmPlaybackStateTable}).
 *
 * Claim atomicity relies on the pair primary key on the submit leg: the
 * write reports exactly one winner across every worker (`query()` returns
 * a non-null insert id only when a row was actually written). What that
 * winner wins AGAINST is the live row, though — `INSERT IGNORE` deferred
 * to any row at all, including one the TTL had already made invisible, so
 * a new identical listen was swallowed by a dead pair key until the sweep
 * happened to run. The submit leg is now a guarded `ON DUPLICATE KEY
 * UPDATE`: an expired standing row is rewritten with the new tuple, a live
 * one has its own values written back, which MySQL counts as zero
 * affected rows and the vendor reports as null. Same one-winner verdict,
 * without the dead-row stranding (phlix-lastfm-034).
 *
 * The row DELETES are state-filtered for the mirror-image reason: a delete
 * that named only the pair (or only the user) destroyed live retry state —
 * a `queued` row on a live backoff, another worker's in-flight
 * `submitting` — in the same breath as the settled verdicts, and a purge
 * that removed a `done` row deleted the memory that a listen had already
 * reached Last.fm, so the identical listen re-submitted after a reconnect
 * with a fresh timestamp. Both legs now name the states they are allowed
 * to remove and leave the rest to the TTL (phlix-lastfm-011,
 * phlix-lastfm-015); recordStart's two writes also share one transaction,
 * so no reader can ever meet half of a new start.
 *
 * The queue leg is atomic the same way but by PREDICATE
 * (phlix-lastfm-009): `dueClaims()` hands a row out only after its own
 * `UPDATE … SET state = 'submitting' … WHERE … AND state = 'queued'`
 * reported that row (the affected-rows select), and every verdict write
 * names the state it is allowed to leave — `submitting` for the
 * accepted/terminal marks and for the re-queue. A write whose predicate
 * no longer matches affects zero rows, so the FIRST settled verdict wins
 * and a slow worker's late answer can never invert a persisted `done`
 * back into the retry queue.
 *
 * Row narrowing follows the {@see LastfmSessionRepository} house idiom:
 * named `:placeholder` binds with associative params arrays — the repo's
 * named-bind law, the one bind shape correct on BOTH roads (the pristine
 * vendor `bind()` prefixes each string key with `:`; the host's
 * `PhlixMySQLConnection` re-keys only LIST arrays to the 1-based offsets
 * PHP 8 demands and passes associative arrays through untouched)
 * (phlix-lastfm-010, S-lastfm-11; this store's conversion is
 * phlix-lastfm-013) — defensive `is_array`/`is_string` guards on
 * every fetched column (emulated prepares can hand back stringified
 * scalars), shaped-array returns.
 *
 * The queue's clock domain is the DATABASE's (phlix-lastfm-014): the due
 * test (`not_before_at <= UNIX_TIMESTAMP()`) and the TTL cutoff
 * (`DATE_SUB(NOW(), …)`) both read mysqld's clock, so every durable
 * MATURITY is composed on that same clock — `markQueued()` writes
 * `UNIX_TIMESTAMP() + :not_before_in` from a caller-supplied DELAY, never
 * an epoch a worker's PHP `time()` computed. Where host PHP and mysqld
 * disagree (this estate's recorded skew case), a PHP-stamped maturity is
 * off the drain's comparison by exactly the difference: parked past its
 * own backoff it strands, read against a lagging PHP clock it early-fires.
 * The listen-time columns (`scrobble_timestamp`, `started_at`) are NOT
 * durability clocks — they are the user-facing epoch Last.fm dedupes on —
 * and stay PHP values by design.
 *
 * The drain's reach is the due set of BOTH in-flight states
 * (phlix-lastfm-020): `dueClaims()` re-claims a `submitting` row once
 * its `updated_at` passes the declared crash window
 * ({@see LastfmPlaybackStateStore::STALE_SUBMITTING_SECONDS}), because
 * a row abandoned mid-flight — a worker killed between the flip and
 * the verdict, or a verdict write that failed while the store was
 * unreachable — was otherwise neither replayable nor clearable:
 * `readClaimState` reported it to every repeat stop as an outstanding
 * submission while nothing on any worker still owed it an answer, and
 * the pair sat suppressed until the 24 h TTL swept it away. The flip
 * predicate keeps the one-winner verdict for that leg too (a second
 * reclaiming drain affects zero rows), and the row's persisted submit
 * tuple makes the replay Last.fm-dedup-identical.
 *
 * At-rest posture of the queued retry row (PLATE2-LASTFM-QUEUE): the
 * session key a claim persists is the SAME secret `lastfm_sessions`
 * holds, so it gets the SAME optional cipher seam. A configured cipher
 * encrypts at enqueue and decrypts at drain; auth-failed envelopes are
 * skipped row-wise (the scrobble strands for re-authorization, never
 * forwards ciphertext). Null cipher — the default and every unmigrated
 * host — stores and reads byte-identically to the pre-seam writer,
 * refusing only `v1:`-tagged rows it could never open (the short-
 * envelope hazard mirrored from {@see LastfmSessionRepository::findByUserId()}).
 * Whichever leg produced the key, both then meet the repo's ONE
 * session-field boundary ({@see LastfmApi::normalizeSessionField()}): a
 * column value that is over-cap or control-bearing — however it got into
 * the table — is terminal-dropped at the read, never forwarded to the
 * signer (phlix-lastfm-016).
 * Activation is host-led through {@see LastfmPlugin::resolvePlaybackState()},
 * which rebinds this store onto the cipher whenever the host carries key
 * material; the shipped column is VARCHAR(255) so envelopes fit — hosts
 * whose table predates the widening need the owner ALTER first, or every
 * keyed enqueue is silently truncated by INSERT IGNORE (see the migration
 * docblock; conviction lives in the real-DB suite).
 *
 * @since 1.3.0
 */
class LastfmMysqlPlaybackStateStore implements LastfmPlaybackStateStore
{
    /**
     * Frozen envelope marker of the shared cipher SSOT
     * ({@see \Phlix\Shared\Security\SodiumTokenCipher} — "v1:"). Mirrored
     * here ONLY so a cipher-less drain can recognise (and refuse) rows a
     * keyed host wrote: a short-plaintext envelope can sit inside the
     * retired 64-char column width, so the width alone would let raw
     * ciphertext flow upstream as a permanently-failing scrobble.
     */
    private const ENVELOPE_PREFIX = 'v1:';

    /**
     * The ONE expiry instant every leg of this store speaks: a row whose
     * `updated_at` is older than this is expired — invisible to every read
     * here, and free to be removed or overwritten by every write here.
     *
     * It used to be spelled inline at each site, which is how
     * phlix-lastfm-034 got in: the READ legs aged a claim out at the cutoff
     * while the submit leg (`INSERT IGNORE`) still deferred to the dead row
     * until the sweep happened to run, so a new identical listen was
     * silently lost for the whole sweep window. One constant, one meaning:
     * `expired` and `invisible` are now the same fact by construction, on
     * both sides of every statement.
     */
    private const TTL_CUTOFF_SQL = 'DATE_SUB(NOW(), INTERVAL ' . self::CLAIM_TTL_SECONDS . ' SECOND)';

    /**
     * The crash-window cutoff of {@see self::dueClaims()}'s reclaim arm:
     * a `submitting` row older than this belongs to a worker that is gone
     * (killed mid-request, or a verdict write that failed while the store
     * was unreachable), and the next drain re-claims and replays it
     * (phlix-lastfm-020). See {@see LastfmPlaybackStateStore::STALE_SUBMITTING_SECONDS}
     * for why 300 s and not the 24 h TTL is the right window.
     *
     * This is deliberately the store's SECOND named interval and the only
     * one: it ages a row out of ORPHANAGE, never out of EXISTENCE — the
     * TTL cutoff above stays the single expiry instant every leg speaks
     * (the -034 law), and the claim-atomicity suite pins both numbers.
     */
    private const STALE_SUBMITTING_CUTOFF_SQL = 'DATE_SUB(NOW(), INTERVAL ' . self::STALE_SUBMITTING_SECONDS . ' SECOND)';

    /**
     * Minimum seconds between TTL sweeps in ONE worker (phlix-lastfm-010).
     * The sweep's job is to bound the tables between the TTL reads that
     * already make expired rows invisible; a day of TTL with an hourly
     * sweep caps garbage at ~25 h of rows while taking the delete pair
     * off the per-event hot path (it used to run on EVERY
     * playback.started). Public: the throttle window is part of the
     * documented law.
     */
    public const SWEEP_THROTTLE_SECONDS = 3600.0;

    /**
     * Monotonic instant ({@see LastfmApi::monotonicSeconds()}) of this
     * process's last issued sweep, or null before the first. Static: the
     * throttle is per worker, not per store instance — the estate's
     * monotonic-clock convention (031) keeps a wall-clock step from
     * cutting the window short or freezing it.
     */
    private static ?float $lastSweepAt = null;

    /**
     * Log seam of {@see self::dueClaims()}'s boundary refusals (see the
     * ctor); every other statement stays silent, as shipped.
     */
    private LoggerInterface $logger;

    /**
     * @param Connection $db MySQL connection — the pristine `workerman/mysql`
     *     class or the host's `PhlixMySQLConnection` subclass (phlix-server
     *     `src/Common/Database/`), which extends it. Both honour ONE bind
     *     contract, and every statement in this store keeps it (the
     *     phlix-lastfm-013 conversion, following the law
     *     {@see LastfmSessionRepository} carries from phlix-lastfm-010): an
     *     associative params array against named `:placeholders`. The
     *     vendor `bindMore()` → `bind()` path prefixes each string key with
     *     `:` (key `session_id` binds `:session_id`); the pristine LIST
     *     path instead feeds `bindParam()` raw 0-based offsets that a PHP 8
     *     PDOStatement rejects outright (measured 2026-12-12), and the host
     *     override repairs ONLY that shape (re-keying lists to 1-based)
     *     while passing associative arrays through untouched. Named binds
     *     are thus the one form correct on both roads.
     * @param TokenCipherInterface|null $cipher Optional at-rest cipher for
     *     the queued session key (the phlix-shared v0.60.0 SSOT contract,
     *     same seam shape as {@see LastfmSessionRepository}). Null — the
     *     default and the unmigrated-host wiring — stores and reads the
     *     key exactly as the pre-seam plugin did.
     * @param LoggerInterface|null $logger Optional PSR-3 logger for the
     *     boundary-refusal line {@see self::dueClaims()} emits when it
     *     terminal-drops a row whose session key fails
     *     {@see LastfmApi::normalizeSessionField()} (phlix-lastfm-016).
     *     Null keeps the silent test-venue behavior; the terminal drop
     *     itself is unconditional, so an unwired host still forwards
     *     nothing — it just says nothing while refusing.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly ?TokenCipherInterface $cipher = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Record the resume offset for a pair and settle the verdicts a new
     * start supersedes — inside ONE transaction.
     *
     * A new start is authoritative for the offset, and it is the moment the
     * pair's OLD settled verdict stops describing it. It is not the moment
     * a LIVE claim stops describing it, and that distinction is the whole
     * finding (phlix-lastfm-011): the delete used to name the pair alone,
     * so it destroyed a `queued` retry sitting on a live backoff (that
     * listen is never scrobbled again — a silent durability loss, the row
     * was the only copy of the submit tuple) and another worker's
     * in-flight `submitting` row (the pair becomes claimable a second time
     * while a submission for it is on the wire). The delete now names the
     * states a new start really does settle — `done` and `terminal` — plus
     * anything the shared cutoff has already made invisible.
     *
     * The two writes are one transaction because half of them is not a
     * state anyone should be left in: an offset written with the old
     * verdict still standing is a pair whose new listen is suppressed by a
     * stale `done`, and a verdict deleted with no offset written is a pair
     * the stop leg refuses to credit. The transaction opens through the
     * host's own verbs (`beginTrans()`, never a raw `START TRANSACTION`,
     * which leaves the host connection's nesting flag at 0 and hides the
     * window from its lock machinery — see `PhlixMySQLConnection::query()`).
     * A throw between the two statements rolls the pair back and rides the
     * caller's existing store-down containment, which degrades THIS event
     * to in-process state rather than persisting half of it.
     */
    public function recordStart(string $sessionId, string $mediaItemId, string $userId, int $startTicks, int $startedAt): void
    {
        $this->sweepExpired();

        $this->db->beginTrans();
        try {
            $this->db->query(
                'INSERT INTO `' . CreateLastfmPlaybackStateTable::NAME_START . '`
                    (session_id, media_item_id, user_id, start_ticks, started_at)
                 VALUES (:session_id, :media_item_id, :user_id, :start_ticks, :started_at) AS new
                 ON DUPLICATE KEY UPDATE user_id = new.user_id,
                                         start_ticks = new.start_ticks,
                                         started_at = new.started_at',
                [
                    'session_id'    => $sessionId,
                    'media_item_id' => $mediaItemId,
                    'user_id'       => $userId,
                    'start_ticks'   => max(0, $startTicks),
                    'started_at'    => $startedAt,
                ],
            );

            $this->db->query(
                'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
                 WHERE session_id = :session_id AND media_item_id = :media_item_id
                   AND (state IN (\'done\', \'terminal\') OR updated_at < ' . self::TTL_CUTOFF_SQL . ')',
                ['session_id' => $sessionId, 'media_item_id' => $mediaItemId],
            );

            $this->db->commitTrans();
        } catch (\Throwable $t) {
            $this->rollBackQuietly();

            throw $t;
        }
    }

    /**
     * @return array{start_ticks:int, started_at:int}|null The start offset
     *         clamped to zero: {@see self::recordStart()} writes
     *         `max(0, $startTicks)`, but a foreign row (manual SQL, a
     *         pre-cure writer) can still carry a negative one, and the read
     *         clamp keeps such a row from inflating the stop-side
     *         `finalPosition - start` below the floor the write path
     *         guarantees (S-lastfm-025 / phlix-lastfm-039).
     */
    public function lookupStart(string $sessionId, string $mediaItemId): ?array
    {
        $rows = $this->db->query(
            'SELECT start_ticks, started_at FROM `' . CreateLastfmPlaybackStateTable::NAME_START . '`
             WHERE session_id = :session_id AND media_item_id = :media_item_id
               AND updated_at >= ' . self::TTL_CUTOFF_SQL,
            ['session_id' => $sessionId, 'media_item_id' => $mediaItemId],
        );

        if (!is_array($rows) || count($rows) === 0) {
            return null;
        }
        $row = $rows[0];
        if (!is_array($row)) {
            return null;
        }

        /** @var mixed $startTicks */
        $startTicks = $row['start_ticks'] ?? null;
        /** @var mixed $startedAt */
        $startedAt = $row['started_at'] ?? null;
        if (!is_numeric($startTicks) || !is_numeric($startedAt)) {
            return null;
        }

        return [
            'start_ticks' => max(0, (int) $startTicks),
            'started_at'  => (int) $startedAt,
        ];
    }

    public function claimPair(string $sessionId, string $mediaItemId, string $userId, string $sessionKey, string $track, string $artist, ?string $album, int $timestamp): bool
    {
        // The queued replay carries the user's live session key: wrap it
        // when the host cipher is wired (untagged plaintext stays verbatim
        // for every cipher-less writer, byte-identical to the pre-seam
        // behavior), so the retry queue is never the last plaintext home of
        // a secret the sessions table already envelopes.
        $stored = $this->cipher !== null ? $this->cipher->encrypt($sessionKey) : $sessionKey;

        // The pair key admits exactly one LIVE row, and `INSERT IGNORE`
        // alone could only express half of that: it reports the one winner
        // among live claims, but it also deferred to a row the TTL had
        // already made invisible — never read, never drained, not yet
        // swept — so a new identical listen was silently lost for the whole
        // sweep window (phlix-lastfm-034). The fix is an upsert GUARDED BY
        // THE SAME CUTOFF every read uses: an expired standing row is
        // overwritten with the new tuple, a live one has every column
        // written back as its own value.
        //
        // The guard is what preserves the one-winner verdict rather than
        // replacing it: MySQL counts a no-op `ON DUPLICATE KEY UPDATE` as
        // ZERO affected rows, so the vendor `query()` answers null for a
        // live pair exactly as it answered null for the IGNORE-dropped
        // duplicate, and `!== null` still means "this caller won". The row
        // being overwritten reports 2 — and its `updated_at = NOW()` arm is
        // what guarantees the rewrite is never a no-op, so a dead row can
        // never strand a new listen. `updated_at` is assigned LAST: MySQL
        // evaluates these assignments left to right and a column reference
        // sees the value it holds at that point, so every guard above must
        // read the standing row's age, not the fresh one.
        //
        // IGNORE is KEPT, deliberately: the SHAPE_LAG hazard the migration
        // docblock documents rides it (a host whose column predates the
        // widening must go on truncating an over-long envelope into a
        // warning rather than start throwing 1406 out of a telemetry leg).
        // Dropping it here would change that story as a side effect of a
        // dedupe fix, which is not this write's business.
        // The standing row must be named, not implied: a row alias puts TWO
        // tables in the update clause's scope, so a bare `user_id` there is
        // error 1052 (Column … is ambiguous) — measured on a live server.
        // The repo's other row-alias upsert (LastfmSessionRepository::save)
        // never met this only because its arms read `new.x` alone.
        $claim = '`' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`.';
        $expired = $claim . 'updated_at < ' . self::TTL_CUTOFF_SQL;

        return $this->db->query(
            'INSERT IGNORE INTO `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
                (session_id, media_item_id, user_id, state, session_key, track, artist, album, scrobble_timestamp, attempts, not_before_at)
             VALUES (:session_id, :media_item_id, :user_id, \'submitting\', :session_key, :track, :artist, :album, :scrobble_timestamp, 0, 0) AS new
             ON DUPLICATE KEY UPDATE
                 user_id            = IF(' . $expired . ', new.user_id, ' . $claim . 'user_id),
                 state              = IF(' . $expired . ', new.state, ' . $claim . 'state),
                 session_key        = IF(' . $expired . ', new.session_key, ' . $claim . 'session_key),
                 track              = IF(' . $expired . ', new.track, ' . $claim . 'track),
                 artist             = IF(' . $expired . ', new.artist, ' . $claim . 'artist),
                 album              = IF(' . $expired . ', new.album, ' . $claim . 'album),
                 scrobble_timestamp = IF(' . $expired . ', new.scrobble_timestamp, ' . $claim . 'scrobble_timestamp),
                 attempts           = IF(' . $expired . ', new.attempts, ' . $claim . 'attempts),
                 not_before_at      = IF(' . $expired . ', new.not_before_at, ' . $claim . 'not_before_at),
                 updated_at         = IF(' . $expired . ', NOW(), ' . $claim . 'updated_at)',
            [
                'session_id'         => $sessionId,
                'media_item_id'      => $mediaItemId,
                'user_id'            => $userId,
                'session_key'        => $stored,
                'track'              => $track,
                'artist'             => $artist,
                'album'              => $album,
                'scrobble_timestamp' => $timestamp,
            ],
        ) !== null;
    }

    public function readClaimState(string $sessionId, string $mediaItemId): ?string
    {
        $rows = $this->db->query(
            'SELECT state FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
             WHERE session_id = :session_id AND media_item_id = :media_item_id
               AND updated_at >= ' . self::TTL_CUTOFF_SQL,
            ['session_id' => $sessionId, 'media_item_id' => $mediaItemId],
        );

        if (!is_array($rows) || count($rows) === 0) {
            return null;
        }
        $row = $rows[0];
        if (!is_array($row)) {
            return null;
        }

        /** @var mixed $state */
        $state = $row['state'] ?? null;

        return is_string($state) && $state !== '' ? $state : null;
    }

    /**
     * Re-queue a claim this worker OWNS: the write is predicated on
     * `submitting` (phlix-lastfm-009), so a verdict that arrives after the
     * pair already settled elsewhere affects zero rows — a late answer
     * cannot pull a persisted `done` back into the retry set.
     *
     * The maturity is a DELAY and it is stamped SERVER-SIDE
     * (`UNIX_TIMESTAMP() + :not_before_in`, phlix-lastfm-014): the due test
     * in {@see self::dueClaims()} compares the column against the database
     * clock, so the write must live in that same domain. A PHP-side
     * `time() + N` epoch compared against `UNIX_TIMESTAMP()` is off by
     * whatever the host's PHP-vs-mysqld clock skew is — an hour ahead and
     * the row early-fires (a still-down endpoint gets hammered through its
     * whole backoff), an hour behind and it strands, invisible to every
     * drain until the skew elapses. One domain, one truth: the row matures
     * N store-seconds after this write ON THE CLOCK THE DRAIN READS.
     */
    public function markQueued(string $sessionId, string $mediaItemId, int $attempts, int $notBeforeIn): void
    {
        $this->db->query(
            'UPDATE `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
             SET state = \'queued\', attempts = :attempts, not_before_at = UNIX_TIMESTAMP() + :not_before_in
             WHERE session_id = :session_id AND media_item_id = :media_item_id
               AND state = \'submitting\'',
            [
                'attempts'      => $attempts,
                'not_before_in' => max(0, $notBeforeIn),
                'session_id'    => $sessionId,
                'media_item_id' => $mediaItemId,
            ],
        );
    }

    public function markDone(string $sessionId, string $mediaItemId): void
    {
        $this->markState($sessionId, $mediaItemId, 'done');
    }

    public function markTerminal(string $sessionId, string $mediaItemId): void
    {
        $this->markState($sessionId, $mediaItemId, 'terminal');
    }

    public function releaseClaim(string $sessionId, string $mediaItemId): void
    {
        $this->db->query(
            'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '` WHERE session_id = :session_id AND media_item_id = :media_item_id',
            ['session_id' => $sessionId, 'media_item_id' => $mediaItemId],
        );
    }

    /**
     * Claim due queued submissions, oldest first, capped.
     *
     * The claim is the law here (phlix-lastfm-009): a candidate read does
     * not hand out work, an `UPDATE … WHERE state = 'queued'` does. Each
     * row this method returns was flipped to `submitting` by THIS caller
     * and by nobody else — a second worker that read the same candidate
     * sees zero affected rows and skips it. Nothing downstream has to
     * wonder whether the row it is answering for is still its own, and
     * every verdict write (`markQueued`, `markDone`, `markTerminal`)
     * carries the matching `state = 'submitting'` predicate, so a verdict
     * that lands after the pair settled elsewhere writes nothing instead
     * of inverting a persisted `done` back into the retry set.
     *
     * The flip is why a skipped row must be written BACK here at all:
     * the strand legs below hold a claim they are not using, and leaving
     * it `submitting` would hide a recoverable wiring state from every
     * later drain until the stale-`submitting` reclaim window (020) —
     * minutes of dead time per event, where the queue leg could answer
     * now. Handing it back at the maturity it was FOUND at is the
     * mirror-image bug, though (r1 finding): the candidate read orders
     * by `not_before_at` and the drain admits a bounded batch per event,
     * so a row refused at its own maturity takes a slot at the head of
     * every event's batch, starves the claims behind it once the batch
     * is the binding bound, and — because the write refreshes
     * `updated_at` — never ages out through the TTL either. A refusal
     * therefore COSTS the row: one
     * attempt and a {@see LastfmPlaybackStateStore::REFUSAL_BACKOFF_SECONDS}
     * maturity, until {@see LastfmPlaybackStateStore::MAX_CLAIM_REFUSALS}
     * refusals settle it `terminal` (see {@see self::refuseClaim()}).
     *
     * Every key that leaves here has passed
     * {@see LastfmApi::normalizeSessionField()} — the repo's ONE
     * session-field boundary (trim, non-empty, ≤64 bytes, no C0/DEL/C1 or
     * Unicode format character) — on both legs: the cipher-less column
     * bytes and the plaintext a configured cipher opened
     * (phlix-lastfm-016). Callers sign what this returns, so the bound is
     * what keeps a corrupt, truncated or hand-written row out of a signed
     * dispatch.
     *
     * A row whose key fails that boundary is not merely skipped: it is
     * written `terminal` here and logged once, because the same bytes would
     * refuse on every future drain (an auth-failed envelope and a
     * cipher-era `v1:` row met without its cipher keep their
     * strand-for-re-authorization skip — both are wiring states a later
     * drain can legitimately outlive, so they are costed through
     * {@see self::refuseClaim()} and settle `terminal` only once the
     * refusal budget is spent).
     *
     * The candidate set is `queued` PLUS the stale-`submitting` reclaim
     * arm (phlix-lastfm-020): a `submitting` row older than
     * {@see LastfmPlaybackStateStore::STALE_SUBMITTING_SECONDS} belongs
     * to a worker that is gone, and this drain — not the 24 h TTL — is
     * what returns the pair. A LIVE `submitting` row is invisible here
     * by the same window: the flip only wins rows past it, so a worker
     * mid-request cannot have its claim stolen.
     *
     * @return list<array{session_id:string, media_item_id:string, user_id:string, session_key:string, track:string, artist:string, album:?string, timestamp:int, attempts:int}>
     */
    public function dueClaims(int $limit): array
    {
        // Opportunistic housekeeping on the drain leg too (phlix-lastfm-033):
        // the sweep used to ride only `recordStart()`, so a stop-heavy or
        // quiet host — one that plays more than it starts, or sees nothing
        // for hours — accumulated expired rows against the hourly throttle
        // it never reached. Same per-worker throttle, same bounding job;
        // the drain is simply the other event that is already here.
        $this->sweepExpired();

        // Candidates only: nothing here is owned until the flip below, so
        // two workers may read the same row and exactly one of them drains
        // it. `not_before_at` stays in the WHERE/ORDER BY (it is the due
        // window and the queue order) but leaves the payload: a refusal is
        // no longer handed back at the maturity it was found at. The
        // `state` column travels along ONLY so the flip below can pick its
        // predicate — it never reaches the returned tuple.
        $rows = $this->db->query(
            'SELECT session_id, media_item_id, user_id, session_key, track, artist, album, scrobble_timestamp, attempts, state
             FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
             WHERE not_before_at <= UNIX_TIMESTAMP()
               AND updated_at >= ' . self::TTL_CUTOFF_SQL . '
               AND (state = \'queued\' OR (state = \'submitting\' AND updated_at < ' . self::STALE_SUBMITTING_CUTOFF_SQL . '))
             ORDER BY not_before_at ASC
             LIMIT ' . max(1, $limit),
        );

        if (!is_array($rows)) {
            return [];
        }

        $due = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            /** @var mixed $sessionId */
            $sessionId = $row['session_id'] ?? null;
            /** @var mixed $mediaItemId */
            $mediaItemId = $row['media_item_id'] ?? null;
            /** @var mixed $userId */
            $userId = $row['user_id'] ?? null;
            /** @var mixed $sessionKey */
            $sessionKey = $row['session_key'] ?? null;
            /** @var mixed $track */
            $track = $row['track'] ?? null;
            /** @var mixed $artist */
            $artist = $row['artist'] ?? null;
            /** @var mixed $album */
            $album = $row['album'] ?? null;
            /** @var mixed $timestamp */
            $timestamp = $row['scrobble_timestamp'] ?? null;
            /** @var mixed $attempts */
            $attempts = $row['attempts'] ?? null;
            /** @var mixed $rowState */
            $rowState = $row['state'] ?? null;

            if (
                !is_string($sessionId) || $sessionId === ''
                || !is_string($mediaItemId) || $mediaItemId === ''
                || !is_string($track) || $track === ''
                || !is_string($artist) || $artist === ''
                || !is_numeric($timestamp) || !is_numeric($attempts)
            ) {
                continue;
            }

            // The attempt count the row was FOUND at, which a refusal
            // charges one against: the bounded life belongs to the row that
            // was refused, not to some earlier worker's replay. The maturity
            // it was found at is deliberately NOT carried along any more —
            // a refusal no longer hands the row back at it.
            $foundAttempts = (int) $attempts;

            // Flip-and-fetch (phlix-lastfm-009): ownership is bought with
            // the UPDATE, never with the read. A candidate another worker
            // flipped first affects zero rows here and is not ours to
            // dispatch, so no pair can be signed twice by two drains. The
            // predicate names the state THIS candidate was read in — the
            // queued flip or the stale-submitting reclaim (020) — so a
            // row that changed hands between the read and the flip is
            // lost to us either way, never double-owned.
            if (!$this->claimDueRow($sessionId, $mediaItemId, $rowState === 'submitting')) {
                continue;
            }

            // Envelope handling in the repository's order (see
            // LastfmSessionRepository::findByUserId): one shape decision on
            // the stored bytes, the OPENED plaintext is what flows on.
            if (!is_string($sessionKey) || $sessionKey === '') {
                $this->refuseClaim($sessionId, $mediaItemId, $foundAttempts);

                continue;
            }
            if ($this->cipher !== null) {
                $opened = $this->cipher->decrypt($sessionKey);
                if ($opened === null) {
                    // A recognised envelope that failed authentication (key
                    // rotation, corruption, or a lagging 64-char column that
                    // truncated it): strand that one row for
                    // re-authorization — never forward ciphertext to the
                    // signer, never fail the whole drain over one row. The
                    // caller holds the claim it just refused, so the strand
                    // is paid for (see refuseClaim): a row handed back at its
                    // own maturity re-takes the single drain slot forever.
                    $this->refuseClaim($sessionId, $mediaItemId, $foundAttempts);

                    continue;
                }
                $sessionKey = $opened;
            } elseif (str_starts_with($sessionKey, self::ENVELOPE_PREFIX)) {
                // A cipher-era row met by a store WITHOUT its cipher (a
                // mid-migration wiring mismatch): refuse outright rather
                // than hand raw `v1:` bytes upstream (finding -043 class).
                // A wiring state a keyed rebind can outlive, so the row
                // returns to the queue — costed, not where it stood.
                $this->refuseClaim($sessionId, $mediaItemId, $foundAttempts);

                continue;
            }

            // One boundary, both roads (phlix-lastfm-016): the SAME parse
            // the wire answer gets in LastfmApi::getSession() and a session
            // row gets in LastfmSessionRepository::findByUserId() now guards
            // the durable replay leg, so the 64-byte/control-char ceiling
            // holds on the cipher-less column bytes AND on whatever the
            // cipher opened — a truncated, tampered or hand-written value
            // can never reach signing (LastfmScrobbler::drainDurableClaims()
            // dispatches exactly this string). A refusal is terminal for
            // that pair: the same bytes would refuse on every future drain,
            // so the row takes the repo's terminal verdict (the TTL ages it
            // out, per the -019 law) and the drop is logged ONCE here rather
            // than re-logged by every event that skips it.
            $bounded = LastfmApi::normalizeSessionField($sessionKey);
            if ($bounded === null) {
                $this->markTerminal($sessionId, $mediaItemId);
                $this->logger->warning('Last.fm durable claim dropped: session key refused at the session-field boundary', [
                    'user_id'       => is_string($userId) ? $userId : '',
                    'session_id'    => $sessionId,
                    'media_item_id' => $mediaItemId,
                    // Length only — never the key bytes. An over-cap number
                    // names the truncation/tamper leg; an in-cap one is the
                    // control/format leg.
                    'key_bytes'     => strlen($sessionKey),
                ]);

                continue;
            }
            $sessionKey = $bounded;

            $due[] = [
                'session_id'     => $sessionId,
                'media_item_id'  => $mediaItemId,
                'user_id'        => is_string($userId) ? $userId : '',
                'session_key'    => $sessionKey,
                'track'          => $track,
                'artist'         => $artist,
                'album'          => is_string($album) ? $album : null,
                'timestamp'      => (int) $timestamp,
                'attempts'       => (int) $attempts,
            ];
        }

        return $due;
    }

    /**
     * Drop a purged user's PENDING claims — and keep their verdicts.
     *
     * The leg used to name `user_id` alone, which threw out the dedupe
     * memory with the doomed replays (phlix-lastfm-015). A `done` row is
     * the record that this listen already reached Last.fm, and a session
     * purge does not un-scrobble it: after a reconnect the identical
     * listen re-submitted with a FRESH timestamp — the one shape of
     * duplicate history Last.fm's own same-timestamp dedupe cannot catch.
     * What a dead credential does lose is its pending work, so the delete
     * names the states whose submit tuple carries the now-useless session
     * key (`queued`, `submitting`) plus anything past the shared cutoff,
     * which reads absent anyway. A kept verdict ages out on the TTL like
     * every other one — the lifetime the -019 law gives it.
     */
    public function deleteClaimsForUser(string $userId): void
    {
        $this->db->query(
            'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
             WHERE user_id = :user_id
               AND (state IN (\'queued\', \'submitting\') OR updated_at < ' . self::TTL_CUTOFF_SQL . ')',
            ['user_id' => $userId],
        );
    }

    /**
     * Depth of the DUE set — exactly what {@see self::dueClaims()} could
     * hand out right now, not every `queued` row ever written
     * (phlix-lastfm-033).
     *
     * The count used to name `state = 'queued'` alone, which overstated
     * the queue two ways: rows still on a backoff (future
     * `not_before_at`) and rows the TTL had already made invisible were
     * both reported as pending work that no drain would actually take.
     * The statement now composes the drain's OWN predicate — maturity,
     * shared cutoff, `queued` plus the stale-`submitting` reclaim arm —
     * so the disable-path disclosure and the drain's depth gauge read
     * the same number the next event could act on. One predicate, two
     * readers, no drift: the shape is pinned against the candidate read
     * in the binding suite.
     */
    public function queuedClaimCount(): int
    {
        $rows = $this->db->query(
            'SELECT COUNT(*) AS n FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
             WHERE not_before_at <= UNIX_TIMESTAMP()
               AND updated_at >= ' . self::TTL_CUTOFF_SQL . '
               AND (state = \'queued\' OR (state = \'submitting\' AND updated_at < ' . self::STALE_SUBMITTING_CUTOFF_SQL . '))',
        );

        if (!is_array($rows) || count($rows) === 0) {
            return 0;
        }
        $row = $rows[0];
        if (!is_array($row)) {
            return 0;
        }

        /** @var mixed $n */
        $n = $row['n'] ?? null;

        return is_numeric($n) ? (int) $n : 0;
    }

    /**
     * The install floor of the host install standing NOW — the instant
     * before which this install cannot have written a durable row — or
     * null when no provable floor exists.
     *
     * Why a floor is needed (S-lastfm-004 r1, criticals 1 + major 1): the
     * acceptance rule asks for rows "from a previous install", and a row
     * COUNT cannot answer that. The host's uninstall deletes its
     * `plugins` row and a reinstall mints a new one with a fresh
     * `installed_at` (phlix-server src/Plugins/PluginLoader.php::uninstall()
     * + Repository/PluginRepository.php::upsert(), whose conflict arm keeps
     * the ORIGINAL `installed_at` across an over-install — so the value
     * moves exactly when an install generation is minted, not on every
     * re-install of the files). That column is therefore the estate's
     * install-generation marker: a durable row stamped before it was
     * written by an install that no longer exists, and a row stamped after
     * it belongs to the install standing now. Without the comparison,
     * every restart of an active box misdiagnosed its own live queue as an
     * orphan.
     *
     * Clock axis: `plugins.installed_at` is a php-minted, UTC-normalized
     * DATETIME (phlix-server src/Common/Time/StampClock.php — "Stamps are
     * UTC-normalized so the php-minted axis equals the DB-clock axis"),
     * and these tables' `updated_at` is MySQL `CURRENT_TIMESTAMP` on that
     * same DB-clock axis, so the two compare honestly. The comparison
     * itself is done server-side in {@see self::orphanDurableStateCounts()}
     * and {@see self::clearOrphanDurableState()} — this method only reads
     * the marker and refuses an unusable one.
     *
     * Fail-closed by construction: no row, an unreadable shape, or a floor
     * the database cannot place strictly in its own past all answer null,
     * and the caller must then count nothing and delete nothing. A host
     * that does not expose `plugins` (a foreign connection, a schema-less
     * test venue) reads as "no floor", never as "no orphans".
     *
     * Read-only: this is the ONE statement here, it names no plugin table,
     * and the row key is bound.
     */
    public function installFloorAt(string $pluginRowName): ?string
    {
        $rows = $this->db->query(
            'SELECT installed_at AS install_floor, NOW() AS db_now FROM `plugins` WHERE name = :name LIMIT 1',
            ['name' => $pluginRowName],
        );

        if (!is_array($rows) || $rows === [] || !is_array($rows[0])) {
            return null;
        }

        /** @var mixed $floor */
        $floor = $rows[0]['install_floor'] ?? null;
        /** @var mixed $dbNow */
        $dbNow = $rows[0]['db_now'] ?? null;
        if (!is_string($floor) || $floor === '' || !is_string($dbNow) || $dbNow === '') {
            return null;
        }

        // Belt, and the reason NOW() travels with the marker: a floor the
        // database cannot place in its own past is not an install marker,
        // it is a clock disagreement (a session time zone away from the
        // UTC axis StampClock mints on, or a host row written by a
        // different clock). Comparing against such a floor reads this
        // install's LIVE rows as orphans and deletes them behind the
        // opt-in — the exact damage this leg exists not to do — so an
        // out-of-place floor stands the whole leg down instead. Both
        // values are the same zero-padded `Y-m-d H:i:s` grammar, so the
        // comparison is chronological, not merely lexical.
        if ($floor >= $dbNow) {
            return null;
        }

        return $floor;
    }

    /**
     * Census of the durable rows this install provably cannot own AND that
     * still bite — the two halves of that conjunction are the whole cure
     * for the r1 finding that a plain COUNT is not an orphan test.
     *
     *  - *provably cannot own*: `updated_at` older than the install floor
     *    from {@see self::installFloorAt()}. A row this install wrote can
     *    never match, so a normal restart of an active box counts 0 and
     *    the caller stays silent.
     *  - *still bites*: for a claim, a SETTLED verdict (`done`/
     *    `terminal`) that is inside the TTL window — the only state that
     *    can suppress a new identical listen. A `queued`/`submitting` row
     *    is undelivered work that survives restarts by contract (see the
     *    class docblock and LastfmScrobbler), so it is never an orphan to
     *    remove even below the floor; an already-expired verdict is
     *    invisible to every read and belongs to the TTL sweep, not here.
     *    For a start row, the complement: only one the read window has
     *    ALREADY aged out is countable, because an in-window offset can
     *    belong to a play that straddled the reinstall.
     *
     * The host-owned `lastfm_sessions` table is never counted here,
     * mirroring the down() ownership rule.
     *
     * @param string $installFloorAt floor from {@see self::installFloorAt()}.
     *
     * @return array{claim: int, start: int} rows per plugin-owned table;
     *     an unreadable driver answer counts as 0.
     */
    public function orphanDurableStateCounts(string $installFloorAt): array
    {
        $count = static function (mixed $rows): int {
            if (!is_array($rows) || $rows === [] || !is_array($rows[0])) {
                return 0;
            }

            $n = reset($rows[0]);

            return is_numeric($n) ? (int) $n : 0;
        };

        return [
            'claim' => $count($this->db->query(
                'SELECT COUNT(*) AS n FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '` '
                    . self::orphanClaimPredicateSql(),
                ['install_floor' => $installFloorAt],
            )),
            'start' => $count($this->db->query(
                'SELECT COUNT(*) AS n FROM `' . CreateLastfmPlaybackStateTable::NAME_START . '` '
                    . self::orphanStartPredicateSql(),
                ['install_floor' => $installFloorAt],
            )),
        ];
    }

    /**
     * Opt-in orphan cleanup (S-lastfm-004, finding phlix-lastfm-003):
     * remove the rows {@see self::orphanDurableStateCounts()} counted and
     * NOTHING ELSE, reporting per-table how many rows were deleted.
     *
     * This is the plugin half of the reinstall hazard the finding names:
     * the host's uninstall path performs zero table handling (no down()
     * is ever invoked — see the migration docblocks), so a
     * uninstall→reinstall leaves the previous install's
     * `lastfm_playback_start` / `lastfm_scrobble_claim` rows standing, and
     * a stale `done`/`terminal` verdict then suppresses a new identical
     * listen's claim for up to the 24 h TTL, silently. The enable-time
     * detector in {@see \Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin::handleOrphanDurableState()}
     * warns by default and calls THIS only behind the explicit
     * `cleanup_orphan_state` opt-in; nothing else ever does.
     *
     * The r1 verdict convicted the first cut of this method for deleting
     * WHOLE tables: with `CLAIM_TTL_SECONDS = 86400` any box that played
     * anything in the last day has rows, so a WHERE-less pair fired at
     * every restart behind an opt-in the operator was told was safe —
     * destroying the durable retry queue (a deleted `queued` row is a lost
     * listen with no re-admission path) and the resume offsets mid-play.
     * Both deletes now carry the census's own predicate, so what the
     * warning counts is exactly what the cleanup removes, and neither can
     * ever name a live row.
     *
     * The two statements share ONE transaction (the `recordStart()`
     * idiom, through the host's own `beginTrans()` verbs): an operator
     * commanding a cleanup is entitled to all of it or none of it, never
     * half — a claim table cleared against a start table still standing
     * would leave the offsets whose verdicts were removed. A throw between
     * them rolls back and re-throws into the caller's containment.
     *
     * Un-throttled (the sweep throttle bounds routine housekeeping, not an
     * operator-commanded cleanup) and scoped to the two plugin-owned
     * tables — the host-owned `lastfm_sessions` table is never named by
     * this statement pair, mirroring the down() ownership rule.
     *
     * @param string $installFloorAt floor from {@see self::installFloorAt()}.
     *
     * @return array{claim: int, start: int} rows deleted per table; an
     *     unreadable driver answer counts as 0 deleted rows.
     */
    public function clearOrphanDurableState(string $installFloorAt): array
    {
        // vendor workerman/mysql: a DELETE answers with rowCount() — the
        // affected-rows count — never with a row set (the same readback
        // shape claimDueRow() relies on).
        $removed = ['claim' => 0, 'start' => 0];

        $this->db->beginTrans();
        try {
            $claims = $this->db->query(
                'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '` ' . self::orphanClaimPredicateSql(),
                ['install_floor' => $installFloorAt],
            );
            if (is_numeric($claims)) {
                $removed['claim'] = (int) $claims;
            }

            $starts = $this->db->query(
                'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_START . '` ' . self::orphanStartPredicateSql(),
                ['install_floor' => $installFloorAt],
            );
            if (is_numeric($starts)) {
                $removed['start'] = (int) $starts;
            }

            $this->db->commitTrans();
        } catch (\Throwable $t) {
            $this->rollBackQuietly();

            throw $t;
        }

        return $removed;
    }

    /**
     * The ONE orphan predicate for the claim table, shared by the census
     * and the cleanup so the two cannot drift: the warning an operator
     * acts on must describe exactly what the opt-in removes.
     */
    private static function orphanClaimPredicateSql(): string
    {
        return "WHERE updated_at < :install_floor\n                  AND state IN ('done', 'terminal')\n                  AND updated_at >= " . self::TTL_CUTOFF_SQL;
    }

    /**
     * The ONE orphan predicate for the start table, shared by the census
     * and the cleanup. Deliberately the *aged-out* half of the window: a
     * resume offset the reads can still see is left standing even below
     * the install floor, because a play that straddled the reinstall is
     * being measured by it right now.
     */
    private static function orphanStartPredicateSql(): string
    {
        return "WHERE updated_at < :install_floor\n                  AND updated_at < " . self::TTL_CUTOFF_SQL;
    }

    /**
     * Take ownership of one due row by PREDICATE (phlix-lastfm-009).
     *
     * `UPDATE … WHERE state = 'queued'` is the whole claim: MySQL reports
     * one affected row for the worker that made the flip and zero for
     * every worker that was too late, which is the same one-winner verdict
     * `INSERT IGNORE` gives the submit leg — the pair key for a row that
     * does not exist yet, the state predicate for one that does. The
     * affected-rows count is the selection: no read of this row can hand
     * out work, so the window in which two drains could sign the same
     * listen is closed at the moment of the claim, not at the verdict.
     *
     * The reclaim leg (phlix-lastfm-020) is the same law on the other
     * in-flight state: `WHERE state = 'submitting' AND updated_at <
     * crash-window` wins a row whose worker is gone, reports zero for a
     * row a live worker still holds (its `updated_at` has not aged into
     * the window, and the SELECT already refused it), and reports zero
     * for the second of two drains racing over the same stale row — the
     * winner's flip moves `updated_at`, so the loser's predicate no
     * longer matches.
     *
     * Moving `updated_at` is something this leg must do EXPLICITLY
     * (r1 critical 1): MySQL reports an UPDATE that sets every column to
     * the value it already holds as ZERO affected rows, and the shipped
     * column's `ON UPDATE CURRENT_TIMESTAMP` fires only when some OTHER
     * column's value changes — and here none does, the flip writes
     * `submitting` over `submitting`. A bare `SET state = 'submitting'`
     * was therefore a no-op that could never win the row its SELECT had
     * already found stale. The arm carries `updated_at = NOW()`, which
     * the WHERE guarantees is a real change (the row is at least the
     * crash window old), so the affected-rows count again IS the
     * one-winner verdict the docblock speaks.
     */
    private function claimDueRow(string $sessionId, string $mediaItemId, bool $staleSubmitting): bool
    {
        // vendor workerman/mysql: an UPDATE answers with rowCount() — the
        // affected-rows count — never with a row set. The reclaim arm
        // must change a column value to be counted as a change at all
        // (see the docblock): `updated_at = NOW()` is that change.
        $affected = $staleSubmitting
            ? $this->db->query(
                'UPDATE `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
                 SET state = \'submitting\', updated_at = NOW()
                 WHERE session_id = :session_id AND media_item_id = :media_item_id
                   AND state = \'submitting\' AND updated_at < ' . self::STALE_SUBMITTING_CUTOFF_SQL,
                ['session_id' => $sessionId, 'media_item_id' => $mediaItemId],
            )
            : $this->db->query(
                'UPDATE `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
                 SET state = \'submitting\'
                 WHERE session_id = :session_id AND media_item_id = :media_item_id
                   AND state = \'queued\'',
                ['session_id' => $sessionId, 'media_item_id' => $mediaItemId],
            );

        return is_numeric($affected) && (int) $affected === 1;
    }

    /**
     * Hand back a claim this caller took and then refused to use (r1 cure).
     *
     * The refusal legs in {@see self::dueClaims()} hold a row they flipped
     * to `submitting` and will not dispatch — a wiring state a later drain
     * can outlive (a `v1:` row met without its cipher, an envelope that
     * fails authentication, an empty key). Releasing it back to `queued`
     * at the maturity it was FOUND at is what wedges the queue (r1 major 1):
     * the candidate read is `ORDER BY not_before_at ASC` and the drain
     * admits a bounded batch per event, so a row refused at its own
     * maturity takes a head-of-batch slot on every event and starves the
     * claims behind it once the batch bound binds; the write also
     * refreshes `updated_at`, so the row stays
     * inside the TTL window it would otherwise age out of, and because the
     * attempt count was handed back verbatim it could never reach
     * `MAX_SCROBBLE_ATTEMPTS` either.
     *
     * The cure is that a refusal COSTS the row, exactly like a wire failure
     * costs it: one attempt spent and a maturity a full
     * {@see LastfmPlaybackStateStore::REFUSAL_BACKOFF_SECONDS} ahead, which
     * moves it off the head of the queue so the next event admits someone
     * else. Once it has spent {@see LastfmPlaybackStateStore::MAX_CLAIM_REFUSALS}
     * refusals the row settles `terminal` instead of re-queuing — the same
     * bounded life the transient-retry path gives a doomed pair — so a
     * wiring state that never heals cannot live in the table forever.
     *
     * Both writes are predicated on `submitting` (phlix-lastfm-009): the
     * caller owns the row it is costing, and a row another worker already
     * settled is left at that verdict.
     */
    private function refuseClaim(string $sessionId, string $mediaItemId, int $foundAttempts): void
    {
        $refusals = $foundAttempts + 1;

        if ($refusals >= self::MAX_CLAIM_REFUSALS) {
            $this->markTerminal($sessionId, $mediaItemId);

            return;
        }

        $this->markQueued(
            $sessionId,
            $mediaItemId,
            $refusals,
            self::REFUSAL_BACKOFF_SECONDS,
        );
    }

    /**
     * Settle a claim this worker owns.
     *
     * The `state = 'submitting'` predicate is the point (phlix-lastfm-009):
     * a verdict is written onto a claim, and a claim that already settled
     * (or already went back to the queue) is not this caller's to rewrite.
     * A late answer therefore affects zero rows — the first settled verdict
     * stands, and `done` can never be inverted back to `queued` and
     * re-submitted until the TTL ages the pair out.
     */
    private function markState(string $sessionId, string $mediaItemId, string $state): void
    {
        $this->db->query(
            'UPDATE `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
             SET state = :state, not_before_at = 0
             WHERE session_id = :session_id AND media_item_id = :media_item_id
               AND state = \'submitting\'',
            ['state' => $state, 'session_id' => $sessionId, 'media_item_id' => $mediaItemId],
        );
    }

    /**
     * Close an open transaction leg without letting the cleanup mask the
     * failure that caused it. A ROLLBACK can itself throw (the connection
     * is gone, and then there is nothing left to roll back); the caller's
     * own containment is what degrades the event, and it must ride the
     * ORIGINAL exception, not this one.
     */
    private function rollBackQuietly(): void
    {
        try {
            $this->db->rollBackTrans();
        } catch (\Throwable) {
            // Deliberately silent: see the docblock.
        }
    }

    /**
     * Opportunistic TTL sweep: discard verdicts and abandoned starts
     * older than the TTL. Runs on writes only, throttled per worker to
     * at most one issued sweep per {@see self::SWEEP_THROTTLE_SECONDS}
     * window (phlix-lastfm-010): the stamp is set before the deletes,
     * so a sweep that throws is throttled exactly like one that lands —
     * the sweep is a bounding housekeeping leg, never a correctness
     * gate (reads already ignore expired rows). A stamp AHEAD of now
     * (the corrupt-stamp belt LastfmApi::pace() carries) reads as
     * spent, never as a held window that would wedge the throttle open
     * for the life of the worker. Both deletes are true
     * indexed range deletes: the claim table's `idx_claim_updated_at`
     * (shipped in the CREATE DDL, backfilled on legacy boxes by
     * CreateLastfmPlaybackStateTable::ensureClaimUpdatedAtParity()) and
     * the start table's `idx_lastfm_playback_start_updated_at`.
     */
    private function sweepExpired(): void
    {
        $now = LastfmApi::monotonicSeconds();
        $last = self::$lastSweepAt;
        if ($last !== null && $last <= $now && $now - $last < self::SWEEP_THROTTLE_SECONDS) {
            return;
        }
        self::$lastSweepAt = $now;

        $cutoff = self::TTL_CUTOFF_SQL;

        $this->db->query(
            'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '` WHERE updated_at < ' . $cutoff,
        );
        $this->db->query(
            'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_START . '` WHERE updated_at < ' . $cutoff,
        );
    }
}
