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
 * the parity guard (`tests/Unit/LastfmMigrationsParityTest`) rosters
 * exactly that leg's shape (`HOST_LATE_ALTERS`); the guard's own staleness
 * law convicted the leftover width-lag entry when 145 landed, and it
 * retired per its documented ritual.
 *
 * S-lastfm-006 (finding phlix-lastfm-032) adds the key's COLLATION: this
 * create spells `session_key` `COLLATE utf8mb4_bin`, because an opaque
 * base64 key on the case- and accent-insensitive table default can
 * collapse two distinct keys into one PK row. That makes the plugin the
 * LEADING side of a NEW declared divergence — the guard's `SHAPE_LAG`
 * roster carries the exact pair — and it stays a create-side lead on
 * purpose: `lastfm_sessions` is HOST-owned, and the ownership law this
 * class already states below (finding phlix-lastfm-007) permits exactly
 * ONE plugin-side MODIFY here (the 023-era `user_id` repair S-lastfm-012
 * shipped); a second ALTER against host-owned columns is over-reach, not
 * schema hygiene. The legacy-box convergence for this table is therefore
 * a host forward migration restating `COLLATE utf8mb4_bin` on the 145
 * shape, recorded as a report for the owner. Fresh installs and the
 * plugin-owned claim tables (which the S-lastfm-006 shape batch DOES
 * repair in place) are binary-safe from day one.
 * Ownership, stated honestly (finding phlix-lastfm-007; docblock truth per
 * S-lastfm-012): the host's table is host-owned and the CREATE leg is
 * create-only, but this migration is NOT ALTER-free — {@see
 * self::ensureUserIdParity()} issues exactly one guarded `MODIFY user_id`
 * against a present host-owned table to close the 023-era CHAR(36) gap 089
 * cannot revise. That ALTER is latched once per process behind a static
 * flag and serialized across racing first-ensures with a named GET_LOCK,
 * so the table is revised at most once per process and never concurrently.
 * The alternative — routing this repair through the host migration channel
 * (the forward-145 precedent, which widened `session_key` server-side) —
 * is recorded as a report for the owner, not done here.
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

    /** @var string MySQL named-lock label for the parity repair; the lock SELECT scopes it per schema with DATABASE(). */
    private const PARITY_LOCK_NAME = 'phlix_lastfm_user_id_parity';

    /** @var int Seconds the parity leg waits for the named lock before standing down to the next ensure. */
    private const PARITY_LOCK_TIMEOUT = 10;

    /**
     * S-lastfm-012 once-per-process latch for the parity leg: after one
     * completed evaluation (skip-probe or ALTER), the leg issues zero
     * queries for the rest of the worker's life. Reset by tests through
     * reflection (the repo's static-state test seam).
     */
    private static bool $userIdParityDone = false;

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
                `session_key`   VARCHAR(255) COLLATE utf8mb4_bin NOT NULL COMMENT 'Last.fm session key from auth.getSession (v1: cipher envelope once the host cipher leg is wired)',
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
     * Once-per-process (S-lastfm-012): the whole leg rides a static
     * latch — the first completed evaluation settles it and every later
     * ensure short-circuits at zero queries, so the ~14-worker
     * first-event pattern stops re-probing this column inside one
     * worker.
     *
     * Cross-process: the probe/ALTER window is serialized with a named
     * `GET_LOCK` scoped to the current schema, so racing first-ensures
     * in different workers never take concurrent metadata locks on the
     * live table. A worker that cannot take the lock STANDS DOWN without
     * latching — the repair is best-effort schema hygiene (reads and
     * writes work on either spelling), and its next ensure retries the
     * leg; the winner's ALTER is what makes that retry answer
     * `varchar(36)` and settle. The lock is released in a `finally`, so
     * a failed probe or ALTER can never strand it on a long-lived
     * worker connection.
     *
     * Replay-safe: once the column reads `varchar(36)` the probe skips
     * the ALTER. Every unreadable probe shape (empty list, non-array
     * return, missing key) falls THROUGH to the ALTER — the same
     * optimise-vs-guarantee doctrine as the runner's existence
     * pre-check — and `MODIFY` to the identical definition is a no-op
     * DDL, so a redundant execution is harmless.
     */
    public function ensureUserIdParity(Connection $db): void
    {
        if (self::$userIdParityDone) {
            return;
        }

        if (self::lockValue($db->query('SELECT GET_LOCK(CONCAT(DATABASE(), \'.' . self::PARITY_LOCK_NAME . '\'), ' . self::PARITY_LOCK_TIMEOUT . ')')) !== 1) {
            // Another worker holds the repair right now. Stand down
            // un-latched: the next ensure takes the leg again, and by
            // then the holder's ALTER has landed or the lock is free.
            return;
        }

        try {
            $rows = $db->query("
                SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'lastfm_sessions'
                   AND COLUMN_NAME = 'user_id'
            ");

            $columnType = is_array($rows) && $rows !== [] && is_array($rows[0]) ? ($rows[0]['COLUMN_TYPE'] ?? null) : null;
            if (is_string($columnType) && strtolower($columnType) === 'varchar(36)') {
                self::$userIdParityDone = true;

                return;
            }

            $db->query("ALTER TABLE `lastfm_sessions` MODIFY `user_id` VARCHAR(36) NOT NULL COMMENT 'Phlix user UUID'");
            self::$userIdParityDone = true;
        } finally {
            $db->query('SELECT RELEASE_LOCK(CONCAT(DATABASE(), \'.' . self::PARITY_LOCK_NAME . '\'))');
        }
    }

    /**
     * First scalar of the first row of a lock-function SELECT, in the
     * repo's defensive read shape: every unreadable return (non-array,
     * empty list, non-array row, non-numeric scalar) reads as `null`,
     * which the caller treats as "lock not held".
     *
     * @param mixed $rows driver return for the GET_LOCK/RELEASE_LOCK SELECT.
     */
    private static function lockValue(mixed $rows): ?int
    {
        if (!is_array($rows) || $rows === [] || !is_array($rows[0])) {
            return null;
        }

        $first = reset($rows[0]);

        return is_int($first) || is_string($first) ? (int) $first : null;
    }

    /**
     * Reverse the migration: intentionally drops NOTHING (S-lastfm-004,
     * finding phlix-lastfm-028).
     *
     * Ownership rule, stated on both down() legs: `lastfm_sessions` is
     * HOST-owned — server migration 089 creates it and the host's own
     * writers own its rows; this plugin's `up()` only mirrors the shape
     * for self-contained installs. A plugin-side `DROP TABLE` here would
     * destroy non-plugin data the moment the host ever wires uninstall
     * to the migration legs, so this method is a documented no-op. The
     * plugin-owned tables (`lastfm_playback_start`,
     * `lastfm_scrobble_claim`) are the ones the uninstall leg may drop,
     * and they are dropped ONLY by
     * {@see CreateLastfmPlaybackStateTable::down()}.
     *
     * Caller truth, stated honestly (finding phlix-lastfm-003): the
     * host's current uninstall path performs zero table handling and
     * does not invoke any down() — today only tests call this method.
     * If the host later wires uninstall to these legs (the host-side
     * half of the finding, routed out of this plugin's scope), this
     * no-op is what keeps members' session keys alive across a plugin
     * uninstall. Plugin runtime never drops anything either:
     * `onDisable()` releases memory only.
     */
    public function down(Connection $db): void
    {
        // No DROP by design: the table this migration mirrors is
        // host-owned. See the ownership rule above.
    }
}
