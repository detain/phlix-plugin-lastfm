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
 * @package Phlix\Plugins\Scrobbler\Lastfm
 * @since 1.1.0
 */
class LastfmSessionRepository
{
    /**
     * @param Connection $db Workerman MySQL connection (positional params).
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
     *         Session row or null when the user has not connected Last.fm.
     */
    public function findByUserId(string $userId): ?array
    {
        $rows = $this->db->query(
            'SELECT user_id, session_key, connected_at FROM lastfm_sessions WHERE user_id = ?',
            [$userId]
        );
        if (!is_array($rows) || count($rows) === 0) {
            return null;
        }
        $row = $rows[0];
        if (is_array($row) === false) {
            return null;
        }
        $userIdVal = $row['user_id'] ?? null;
        $sessionKey = $row['session_key'] ?? null;
        $connectedAt = $row['connected_at'] ?? null;
        if (!is_string($userIdVal) || !is_string($sessionKey) || $sessionKey === '' || !is_string($connectedAt)) {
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
             VALUES (?, ?, NOW()) AS new
             ON DUPLICATE KEY UPDATE session_key = new.session_key,
                                      connected_at = new.connected_at',
            [$userId, $sessionKey]
        );
    }

    /**
     * Remove a user's Last.fm session — used when the user disconnects and
     * by the scrobbler's invalid-session self-heal.
     *
     * @param string $userId Phlix user UUID.
     */
    public function delete(string $userId): void
    {
        $this->db->query('DELETE FROM lastfm_sessions WHERE user_id = ?', [$userId]);
    }
}
