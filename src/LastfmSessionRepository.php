<?php

/**
 * LastfmSessionRepository.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm;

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
 * At-rest posture (finding phlix-lastfm-007, S-lastfm-18): every row holds
 * its `session_key` exactly as written — plaintext today, because neither
 * the host's live writer nor this plugin's mirror encrypts at rest.
 * At-rest encryption is a follow-the-host seam (S-lastfm-18b): the host
 * owns the table and the live writer, and the cipher leg the host could
 * wire is server-internal (trakt's `SodiumTokenCipher` shape) with no
 * phlix-shared interface yet — a plugin cannot depend on either directly.
 * This repository performs NO decryption: a well-formed stored value is
 * read back as stored (subject only to the shared session-field boundary
 * of {@see LastfmApi::normalizeSessionField()} — trim, byte cap, and
 * control/format rejection, phlix-lastfm-028), so callers must not point
 * it at rows written by a future host cipher until that seam lands.
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm
 * @since 1.1.0
 */
class LastfmSessionRepository
{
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
     */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Look up the persisted Last.fm session for a Phlix user.
     *
     * @param string $userId Phlix user UUID.
     *
     * @return array{user_id: string, session_key: string, connected_at: string}|null
     *         Session row or null when the user has not connected Last.fm —
     *         or when the stored `session_key` fails the shared
     *         session-field boundary {@see LastfmApi::normalizeSessionField()}
     *         (phlix-lastfm-028: a malformed stored row refuses to load,
     *         so scrobbling goes inert instead of feeding a corrupt key
     *         into signed dispatch). There is still NO decrypt leg here:
     *         a well-formed stored value is returned as stored, subject to
     *         the same trim the wire path applies (see the class
     *         docblock's at-rest posture).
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
        // One boundary, both roads: the SAME parse the wire answer gets in
        // LastfmApi::getSession() guards the read path here, so the DB is
        // never trusted more loosely than the API response (phlix-lastfm-028).
        $sessionKey = LastfmApi::normalizeSessionField($row['session_key'] ?? null);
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
     * The mirror stores the key in plaintext because that is exactly what
     * the host writes today (see the class docblock's at-rest posture —
     * finding phlix-lastfm-007). The host repo already carries an OPTIONAL
     * at-rest cipher leg (`?TokenCipher`) in its own lastfm repository but
     * constructs it without a cipher at both call sites, so live rows are
     * plaintext; and the cipher classes are server-internal. Widening to
     * ciphertext is the host-led S-lastfm-18b seam (shared cipher interface
     * or host read API + column ALTER) — no unilateral plugin fix; this
     * docblock is the honest pointer until that seam closes.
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
        $this->db->query(
            'INSERT INTO lastfm_sessions (user_id, session_key, connected_at)
             VALUES (:user_id, :session_key, NOW()) AS new
             ON DUPLICATE KEY UPDATE session_key = new.session_key,
                                      connected_at = new.connected_at',
            ['user_id' => $userId, 'session_key' => $sessionKey]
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

        $this->db->query(
            'DELETE FROM lastfm_sessions WHERE user_id = :user_id AND session_key = :session_key',
            ['user_id' => $userId, 'session_key' => $sessionKey]
        );
    }
}
