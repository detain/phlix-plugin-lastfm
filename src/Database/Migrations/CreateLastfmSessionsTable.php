<?php

/**
 * Database::Migrations::CreateLastfmSessionsTable.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations;

use Workerman\MySQL\Connection;

/**
 * Create the `lastfm_sessions` table.
 *
 * This table stores per-user Last.fm session keys. Each row ties one Phlix
 * `user_id` to one Last.fm `session_key` and the moment access connected.
 *
 * `expires_at` is a RESERVED column, deliberately neither read nor written:
 * Last.fm session keys never expire on the API side — the only loss of
 * validity is user revocation, which this plugin handles by DELETING the row
 * (invalid-session self-heal) and the host by replacing it on reconnect.
 * The column exists for cross-repo schema parity with the host's
 * `lastfm_sessions` shape (phlix-server migration 089 creates the same
 * column) and its NULL == "does not expire" semantics; dropping it here
 * would fork the mirrored schema for zero benefit.
 *
 * The former display-name column and its index are retired from this
 * DDL: no live path ever populated them. The host's write inserts only
 * `user_id`, `session_key` and `connected_at`, and the plugin's reference
 * save mirrors that; rows created before this retirement keep the column at
 * its `''` default. Host migration 089 still carries the column on
 * host-owned tables — retiring it there is a host-side change, not this
 * migration's to make.
 *
 * `user_id` keeps the canonical host shape, VARCHAR(36). A 023-era
 * host-owned table can still hold CHAR(36) — 089's `CREATE TABLE IF NOT
 * EXISTS` cannot revise a present table — so {@see self::ensureUserIdParity()}
 * closes exactly that gap. Charset/collation are pinned to the host's 089
 * (utf8mb4 / utf8mb4_unicode_ci).
 *
 * `session_key` is VARCHAR(255). The owner widened the live host table
 * from the original 089 shape with a dated ALTER (proven live 2026-12-12:
 * `MODIFY COLUMN session_key VARCHAR(255) NOT NULL COMMENT 'Last.fm
 * session key from auth.getSession (v1: cipher envelope once the host
 * cipher leg is wired)'`), and this create matches the LIVE shape so a
 * fresh install no longer forks the schema. The extra width carries the
 * shared SSOT's `v1:` sodium envelope (mark + base64 nonce/ciphertext/tag
 * — a captured host-era envelope runs ~130 bytes, over the old 64-char
 * ceiling); the plaintext domain bound stays `LastfmApi::MAX_SESSION_FIELD_BYTES`
 * = 64, which is a shape rule on the KEY, not the column. The server repo
 * landed the mirror as forward migration 145 (a guarded MODIFY widening
 * session_key to VARCHAR(255) — 089's frozen bytes are never edited), so
 * the parity guard (`tests/Unit/LastfmMigrationsParityTest`) now rosters
 * exactly that leg's shape (`HOST_LATE_ALTERS`) and no lag is declared:
 * the guard's own staleness law convicted the leftover SHAPE_LAG entry
 * when 145 landed, and the entry retired per its documented ritual.
 * This migration stays create-only: the host's table is host-owned and the
 * plugin issues no ALTER against it (finding phlix-lastfm-007).
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations
 *
 * @internal  Called by {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\LastfmMigrationRunner}.
 * @since 1.1.0
 */
final class CreateLastfmSessionsTable implements MigrationInterface
{
    /** @var string Human-readable migration name; the runner dispatches by class and does not consult it. */
    public const NAME = 'create_lastfm_sessions';

    /**
     * Apply the migration using the given Workerman MySQL connection.
     *
     * Creates the new honest shape (no display-name column or index).
     * Idempotent via `IF NOT EXISTS`; a present table is left untouched
     * — column revisions are the separate, replay-safe
     * {@see self::ensureUserIdParity()} leg.
     *
     * @param Connection $db Workerman MySQL connection.
     */
    public function up(Connection $db): void
    {
        $db->query("
            CREATE TABLE IF NOT EXISTS `lastfm_sessions` (
                `user_id`       VARCHAR(36)  NOT NULL COMMENT 'Phlix user UUID',
                `session_key`   VARCHAR(255) NOT NULL COMMENT 'Last.fm session key from auth.getSession (v1: cipher envelope once the host cipher leg is wired)',
                `connected_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the user authorized access',
                `expires_at`    DATETIME     NULL COMMENT 'When the session expires (null = does not expire)',
                PRIMARY KEY (`user_id`),
                KEY `idx_lastfm_sessions_connected_at` (`connected_at`)
            )
            ENGINE=InnoDB
            DEFAULT CHARSET=utf8mb4
            COLLATE=utf8mb4_unicode_ci
        ");
    }

    /**
     * Revise a 023-era host-owned `user_id` column to the canonical
     * VARCHAR(36) shape.
     *
     * Host migration 023 created `user_id` as CHAR(36); 089 spells it
     * VARCHAR(36) but its `CREATE TABLE IF NOT EXISTS` is inert against a
     * present table, and it carries no MODIFY of that column — so a
     * 023-era table stays CHAR(36) on the host forever. This column-type
     * probe fills that gap from the plugin side.
     *
     * Replay-safe: once the column reads `varchar(36)` the probe skips
     * the ALTER, so repeated schema-ensures (the ~14-worker first-event
     * pattern) never double-run it. Every unreadable probe shape (empty
     * list, non-array return, missing key) falls THROUGH to the ALTER —
     * the same optimise-vs-guarantee doctrine as the runner's existence
     * pre-check — and `MODIFY` to the identical definition is a no-op
     * DDL, so a redundant execution is harmless.
     */
    public function ensureUserIdParity(Connection $db): void
    {
        $rows = $db->query("
            SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'lastfm_sessions'
               AND COLUMN_NAME = 'user_id'
        ");

        $columnType = is_array($rows) && $rows !== [] && is_array($rows[0]) ? ($rows[0]['COLUMN_TYPE'] ?? null) : null;
        if (is_string($columnType) && strtolower($columnType) === 'varchar(36)') {
            return;
        }

        $db->query("ALTER TABLE `lastfm_sessions` MODIFY `user_id` VARCHAR(36) NOT NULL COMMENT 'Phlix user UUID'");
    }

    /**
     * Reverse the migration: drop the table.
     *
     * This is the uninstall leg — replay-safe via `IF EXISTS`. It is
     * invoked only by the host's uninstall rollback (the S-35 host-side
     * removal path) and by tests; plugin runtime never drops the table:
     * `onDisable()` releases memory only, because the host mirrors this
     * shape and enable/disable toggles must not destroy session rows.
     */
    public function down(Connection $db): void
    {
        $db->query('DROP TABLE IF EXISTS `lastfm_sessions`');
    }
}
