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
     */
    public function __construct(
        private readonly Connection $db,
        private readonly ?TokenCipherInterface $cipher = null,
    ) {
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
     * older than the TTL. Runs on writes only (a cheap indexed range
     * delete) so the tables bound themselves without a cron.
     */
    private function sweepExpired(): void
    {
        $cutoff = 'DATE_SUB(NOW(), INTERVAL ' . self::CLAIM_TTL_SECONDS . ' SECOND)';

        $this->db->query(
            'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '` WHERE updated_at < ' . $cutoff,
        );
        $this->db->query(
            'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_START . '` WHERE updated_at < ' . $cutoff,
        );
    }
}
