<?php

/**
 * LastfmSessionRepository.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm;

use Phlix\Shared\Security\TokenCipherInterface;
use Workerman\MySQL\Connection;

/**
 * DB-backed store for per-user Last.fm session keys.
 *
 * Each row in `lastfm_sessions` ties one Phlix `user_id` to one Last.fm
 * `session_key` and the timestamp the user authorized access. Session
 * keys do not expire on the Last.fm side unless the user revokes them
 * from their account settings — which is exactly why the table's
 * `expires_at` column is reserved-but-unused (see
 * {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable});
 * the plugin only ever reads `user_id`, `session_key`, and `connected_at`.
 *
 * At-rest posture (finding phlix-lastfm-007, S-lastfm-18 plugin-side leg):
 * an OPTIONAL {@see TokenCipherInterface} leg — the phlix-shared v0.60.0
 * cipher SSOT (the promoted trakt-shape contract; the server family
 * delegated onto the same SSOT at phlix-server 65c17f7e6) — encrypts the
 * session key before it lands in the column and decrypts it on read. The
 * shared cipher's `v1:` tag is the per-row shape detection: untagged
 * legacy plaintext rows pass through unchanged, so enabling a cipher over
 * an existing table is drop-in, and mixed plaintext+envelope rows both
 * read correctly. A recognised envelope that fails authentication makes
 * the row read as "not connected" (re-authorization needed) rather than
 * handing a raw `v1:` string to Last.fm (finding -043 idiom, host mirror).
 *
 * Null cipher — the default, and what every unmigrated host gets: store
 * and read exactly as before (the boundary of
 * {@see LastfmApi::normalizeSessionField()} still guards the read; the
 * only addition is the refusal of `v1:`-tagged rows, which a cipher-less
 * reader can never open — see {@see self::ENVELOPE_PREFIX}). Activation
 * is host-led: the cipher is injected (or omitted) by the wiring that
 * resolves this class, and enabling it against the still-unwidened
 * VARCHAR(64) column is reserved for the owner-host ALTER leg of the
 * S-lastfm-18b family move (plugin DDL and host 089 parity stay pinned;
 * see the migration docblock).
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm
 * @since 1.1.0
 */
class LastfmSessionRepository
{
    /**
     * Frozen envelope marker of the shared cipher SSOT
     * ({@see \Phlix\Shared\Security\SodiumTokenCipher} — "v1:"). Mirrored
     * here ONLY so a cipher-less read can recognise (and refuse) rows a
     * future host cipher wrote: a short-plaintext envelope can sit inside
     * the 64-byte session-field cap, so the boundary alone would let raw
     * ciphertext flow upstream as a permanently-401ing bearer token.
     */
    private const ENVELOPE_PREFIX = 'v1:';

    /**
     * @param Connection $db MySQL connection — the pristine `workerman/mysql`
     *     class or the host's `PhlixMySQLConnection` subclass (phlix-server
     *     `src/Common/Database/`), which extends it. Both honour ONE bind
     *     contract, and every query below keeps it: an associative params
     *     array against named `:placeholders`. The vendor `bindMore()` →
     *     `bind()` path prefixes each string key with `:` (key `user_id`
     *     binds `:user_id`); the pristine LIST path instead feeds
     *     `bindParam()` raw 0-based offsets that a PHP 8 PDOStatement
     *     rejects outright, and the host override only repairs THAT shape
     *     (re-keying lists to 1-based) while passing associative arrays
     *     through untouched. Named binds are thus the one form correct on
     *     both roads (finding phlix-lastfm-010, S-lastfm-11).
     * @param TokenCipherInterface|null $cipher Optional at-rest cipher for
     *     the session key (the phlix-shared v0.60.0 SSOT contract). Null —
     *     the default and the unmigrated-host wiring — stores and reads the
     *     key exactly as the pre-seam plugin did, preserving the legacy
     *     behavior for every existing caller.
     */
    public function __construct(
        private readonly Connection $db,
        private readonly ?TokenCipherInterface $cipher = null,
    ) {
    }

    /**
     * Look up the persisted Last.fm session for a Phlix user.
     *
     * @param string $userId Phlix user UUID.
     *
     * @return array{user_id: string, session_key: string, connected_at: string}|null
     *         Session row — the stored `session_key` decrypted when a cipher
     *         is configured, and legacy untagged plaintext read unchanged in
     *         that mode (drop-in upgrade path) — or null when the user has
     *         not connected Last.fm, the credential cannot be loaded, or a
     *         recognised envelope fails authentication / a cipher-less read
     *         meets one (each case strands the row for re-authorization
     *         rather than shipping ciphertext upstream). In every admitted
     *         case the value still passes the shared session-field boundary
     *         {@see LastfmApi::normalizeSessionField()} (phlix-lastfm-028:
     *         a malformed stored row refuses to load, so scrobbling goes
     *         inert instead of feeding a corrupt key into signed dispatch —
     *         see the class docblock's at-rest posture for the decrypt
     *         ordering: decrypt first, then ONE boundary on the plaintext).
     */
    public function findByUserId(string $userId): ?array
    {
        $rows = $this->db->query(
            'SELECT user_id, session_key, connected_at FROM lastfm_sessions WHERE user_id = :user_id',
            ['user_id' => $userId]
        );
        if (!is_array($rows) || count($rows) === 0) {
            return null;
        }
        $row = $rows[0];
        if (is_array($row) === false) {
            return null;
        }
        $userIdVal = $row['user_id'] ?? null;
        $connectedAt = $row['connected_at'] ?? null;
        if (!is_string($userIdVal) || !is_string($connectedAt)) {
            return null;
        }
        $storedKey = $row['session_key'] ?? null;
        if ($this->cipher !== null) {
            if (!is_string($storedKey)) {
                return null;
            }
            $plain = $this->cipher->decrypt($storedKey);
            if ($plain === null) {
                // Recognised envelope, failed authentication (key rotation
                // or corruption): read as "not connected" so the UI prompts
                // re-authorization, instead of handing a raw `v1:` string to
                // Last.fm (finding -043 idiom, host mirror).
                return null;
            }
            $storedKey = $plain;
        } elseif (is_string($storedKey) && str_starts_with($storedKey, self::ENVELOPE_PREFIX)) {
            // A cipher-era row met by a repository WITHOUT its cipher (a
            // mid-migration wiring mismatch): refuse outright. A
            // short-plaintext envelope can sit inside the 64-byte
            // normalizeSessionField cap, so the boundary alone would flow
            // the raw ciphertext into signed dispatch — the exact -043
            // silent-permanent-401 hazard this leg exists to kill.
            return null;
        }
        // One boundary, both roads: the SAME parse the wire answer gets in
        // LastfmApi::getSession() guards the read path here, so the DB is
        // never trusted more loosely than the API response (phlix-lastfm-028).
        $sessionKey = LastfmApi::normalizeSessionField($storedKey);
        if ($sessionKey === null) {
            return null;
        }
        return [
            'user_id'      => $userIdVal,
            'session_key'  => $sessionKey,
            'connected_at' => $connectedAt,
        ];
    }

    /**
     * Persist (or refresh) a user's Last.fm session key.
     *
     * Uses an `INSERT ... ON DUPLICATE KEY UPDATE` so reconnecting silently
     * replaces the previous key.
     *
     * Reference implementation only: session rows are written by the
     * **host** after its OAuth callback, never from plugin runtime (no src
     * callers) — this method mirrors the host's live insert, column for
     * column (`phlix-server` `LastfmSessionRepository::save()` writes only
     * `user_id`, `session_key`, `connected_at`), and is pinned by unit
     * tests. The retired display-name parameter was never populated by any
     * live path and has no surviving column in this plugin's DDL.
     * {@see self::delete()} is the plugin-side live write, used by the
     * scrobbler's invalid-session self-heal and disconnect.
     *
     * When a cipher is configured the key is encrypted before it lands in
     * the column (the finding -013 posture, host-mirrored): the shared
     * v0.60.0 SSOT emits the frozen `v1:` envelope, so plugin-written and
     * host-written ciphertext read in either repository. Without one — the
     * default, and every wiring until the host cipher leg of the
     * S-lastfm-18b family lands — the key is stored verbatim, exactly what
     * the host writes today. Care: envelope bytes exceed the VARCHAR(64)
     * column shape this DDL family is parity-pinned to, so cipher-bearing
     * writes assume the owner-host column-widening ALTER has landed (see
     * the migration docblock; the plugin never ALTERs the host-owned table
     * itself — that leg is deliberately owner-gated, not hidden).
     *
     * Uses the row-alias upsert form (`... AS new`, MySQL 8.0.19+); the
     * `VALUES()` spelling inside `ON DUPLICATE KEY UPDATE` is deprecated
     * since 8.0.20.
     *
     * @param string $userId     Phlix user UUID.
     * @param string $sessionKey Session key returned by `auth.getSession`.
     */
    public function save(string $userId, string $sessionKey): void
    {
        $stored = $this->cipher !== null ? $this->cipher->encrypt($sessionKey) : $sessionKey;
        $this->db->query(
            'INSERT INTO lastfm_sessions (user_id, session_key, connected_at)
             VALUES (:user_id, :session_key, NOW()) AS new
             ON DUPLICATE KEY UPDATE session_key = new.session_key,
                                      connected_at = new.connected_at',
            ['user_id' => $userId, 'session_key' => $stored]
        );
    }

    /**
     * Remove a user's Last.fm session — used when the user disconnects and
     * by the scrobbler's invalid-session self-heal.
     *
     * Two arms (phlix-lastfm-015): with a $sessionKey, the delete is
     * key-qualified and removes ONLY that stale credential — a session
     * rotated during the API round-trip (reconnect mid-request) survives,
     * and a stale-key delete degrades to a harmless no-op instead of
     * destroying the fresh credential. Without one (explicit disconnect),
     * the user's stored session is removed unconditionally by user_id.
     *
     * Under a configured cipher the caller holds the PLAINTEXT key while
     * the row may store a nonce-random `v1:` envelope — a value-equality
     * DELETE could never match it, and matching by any other means would
     * break the 015 rotation guard. So the keyed arm re-qualifies: read
     * the stored bytes, decrypt, compare, and issue the DELETE bound to
     * the EXACT stored envelope value. The final statement stays a single
     * atomic value-equality, so a rotation landing between the scan and
     * the delete makes it a no-op — the same guarantee the plaintext form
     * gives. A stored envelope that fails authentication decrypts to null
     * and deletes nothing (the row is already unreadable; disconnect's
     * unkeyed arm is its exit). Legacy plaintext rows under a cipher pass
     * the decrypt as-is and behave exactly as before. Without a cipher
     * the keyed arm remains the original single statement, byte-identical.
     *
     * @param string      $userId     Phlix user UUID.
     * @param string|null $sessionKey Stale session key to qualify the delete;
     *                                null deletes by user_id alone.
     */
    public function delete(string $userId, ?string $sessionKey = null): void
    {
        if ($sessionKey === null) {
            $this->db->query(
                'DELETE FROM lastfm_sessions WHERE user_id = :user_id',
                ['user_id' => $userId]
            );
            return;
        }

        $stored = $sessionKey;
        if ($this->cipher !== null) {
            $rows = $this->db->query(
                'SELECT session_key FROM lastfm_sessions WHERE user_id = :user_id',
                ['user_id' => $userId]
            );
            if (!is_array($rows) || count($rows) === 0 || !is_array($rows[0])) {
                return;
            }
            $raw = $rows[0]['session_key'] ?? null;
            if (!is_string($raw)) {
                return;
            }
            if ($this->cipher->decrypt($raw) !== $sessionKey) {
                // Rotated, unreadable, or simply a different credential: the
                // 015 guard declines (no-op), never destroys the live row.
                return;
            }
            $stored = $raw;
        }

        $this->db->query(
            'DELETE FROM lastfm_sessions WHERE user_id = :user_id AND session_key = :session_key',
            ['user_id' => $userId, 'session_key' => $stored]
        );
    }
}
