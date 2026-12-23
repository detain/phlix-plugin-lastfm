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
 * Claim atomicity relies on the pair primary key: `INSERT IGNORE`
 * reports exactly one winner across every worker (`query()` returns a
 * non-null insert id only when a row was actually written). Verdicts
 * are plain `UPDATE`s — reading one requires the row to exist, which
 * only a successful claim (or an active queue entry) can produce.
 *
 * Row narrowing follows the {@see LastfmSessionRepository} house idiom:
 * positional `?` binds, defensive `is_array`/`is_string` guards on
 * every fetched column (emulated prepares can hand back stringified
 * scalars), shaped-array returns.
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
     * @param Connection $db MySQL connection. The store's SQL is positional
     *     `?`-bound by shipped design, which only the host's
     *     `PhlixMySQLConnection` road can execute (its override re-keys
     *     bind lists to the 1-based offsets PHP 8 demands; the pristine
     *     vendor class feeds raw 0-based offsets that PDOStatement
     *     rejects — measured 2026-12-12). Production stores only ever
     *     meet that repaired binding.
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

    public function recordStart(string $sessionId, string $mediaItemId, string $userId, int $startTicks, int $startedAt): void
    {
        $this->sweepExpired();

        $this->db->query(
            'INSERT INTO `' . CreateLastfmPlaybackStateTable::NAME_START . '`
                (session_id, media_item_id, user_id, start_ticks, started_at)
             VALUES (?, ?, ?, ?, ?) AS new
             ON DUPLICATE KEY UPDATE user_id = new.user_id,
                                     start_ticks = new.start_ticks,
                                     started_at = new.started_at',
            [$sessionId, $mediaItemId, $userId, max(0, $startTicks), $startedAt],
        );

        $this->db->query(
            'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
             WHERE session_id = ? AND media_item_id = ?',
            [$sessionId, $mediaItemId],
        );
    }

    /**
     * @return array{start_ticks:int, started_at:int}|null
     */
    public function lookupStart(string $sessionId, string $mediaItemId): ?array
    {
        $rows = $this->db->query(
            'SELECT start_ticks, started_at FROM `' . CreateLastfmPlaybackStateTable::NAME_START . '`
             WHERE session_id = ? AND media_item_id = ?
               AND updated_at >= DATE_SUB(NOW(), INTERVAL ' . self::CLAIM_TTL_SECONDS . ' SECOND)',
            [$sessionId, $mediaItemId],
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
            'start_ticks' => (int) $startTicks,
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

        // vendor workerman/mysql: an INSERT that writes a row returns
        // the auto-increment id (never null — the tables have no AI
        // column, so lastInsertId() is 0 which is still non-null); the
        // IGNORE-dropped duplicate falls through to null.
        return $this->db->query(
            'INSERT IGNORE INTO `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
                (session_id, media_item_id, user_id, state, session_key, track, artist, album, scrobble_timestamp, attempts, not_before_at)
             VALUES (?, ?, ?, \'submitting\', ?, ?, ?, ?, ?, 0, 0)',
            [$sessionId, $mediaItemId, $userId, $stored, $track, $artist, $album, $timestamp],
        ) !== null;
    }

    public function readClaimState(string $sessionId, string $mediaItemId): ?string
    {
        $rows = $this->db->query(
            'SELECT state FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
             WHERE session_id = ? AND media_item_id = ?
               AND updated_at >= DATE_SUB(NOW(), INTERVAL ' . self::CLAIM_TTL_SECONDS . ' SECOND)',
            [$sessionId, $mediaItemId],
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

    public function markQueued(string $sessionId, string $mediaItemId, int $attempts, int $notBeforeAt): void
    {
        $this->db->query(
            'UPDATE `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
             SET state = \'queued\', attempts = ?, not_before_at = ?
             WHERE session_id = ? AND media_item_id = ?',
            [$attempts, $notBeforeAt, $sessionId, $mediaItemId],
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
            'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '` WHERE session_id = ? AND media_item_id = ?',
            [$sessionId, $mediaItemId],
        );
    }

    /**
     * Due queued submissions, oldest first, capped.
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
     * cipher-era `v1:` row met without its cipher keep their existing
     * strand-for-re-authorization skip — both are wiring states a later
     * drain can legitimately outlive).
     *
     * @return list<array{session_id:string, media_item_id:string, user_id:string, session_key:string, track:string, artist:string, album:?string, timestamp:int, attempts:int}>
     */
    public function dueClaims(int $limit): array
    {
        $rows = $this->db->query(
            'SELECT session_id, media_item_id, user_id, session_key, track, artist, album, scrobble_timestamp, attempts
             FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
             WHERE state = \'queued\'
               AND not_before_at <= UNIX_TIMESTAMP()
               AND updated_at >= DATE_SUB(NOW(), INTERVAL ' . self::CLAIM_TTL_SECONDS . ' SECOND)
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

            if (
                !is_string($sessionId) || $sessionId === ''
                || !is_string($mediaItemId) || $mediaItemId === ''
                || !is_string($track) || $track === ''
                || !is_string($artist) || $artist === ''
                || !is_numeric($timestamp) || !is_numeric($attempts)
            ) {
                continue;
            }

            // Envelope handling in the repository's order (see
            // LastfmSessionRepository::findByUserId): one shape decision on
            // the stored bytes, the OPENED plaintext is what flows on.
            if (!is_string($sessionKey) || $sessionKey === '') {
                continue;
            }
            if ($this->cipher !== null) {
                $opened = $this->cipher->decrypt($sessionKey);
                if ($opened === null) {
                    // A recognised envelope that failed authentication (key
                    // rotation, corruption, or a lagging 64-char column that
                    // truncated it): strand that one row for
                    // re-authorization — never forward ciphertext to the
                    // signer, never fail the whole drain over one row.
                    continue;
                }
                $sessionKey = $opened;
            } elseif (str_starts_with($sessionKey, self::ENVELOPE_PREFIX)) {
                // A cipher-era row met by a store WITHOUT its cipher (a
                // mid-migration wiring mismatch): refuse outright rather
                // than hand raw `v1:` bytes upstream (finding -043 class).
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

    public function deleteClaimsForUser(string $userId): void
    {
        $this->db->query(
            'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '` WHERE user_id = ?',
            [$userId],
        );
    }

    public function queuedClaimCount(): int
    {
        $rows = $this->db->query(
            'SELECT COUNT(*) AS n FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
             WHERE state = \'queued\'',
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

    private function markState(string $sessionId, string $mediaItemId, string $state): void
    {
        $this->db->query(
            'UPDATE `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`
             SET state = ?, not_before_at = 0
             WHERE session_id = ? AND media_item_id = ?',
            [$state, $sessionId, $mediaItemId],
        );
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

        $cutoff = 'DATE_SUB(NOW(), INTERVAL ' . self::CLAIM_TTL_SECONDS . ' SECOND)';

        $this->db->query(
            'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '` WHERE updated_at < ' . $cutoff,
        );
        $this->db->query(
            'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_START . '` WHERE updated_at < ' . $cutoff,
        );
    }
}
