<?php

/**
 * Database::LastfmMigrationRunner.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm\Database;

/**
 * Runs database migrations for the Last.fm plugin.
 *
 * Issues DDL only when a `SHOW TABLES` pre-check proves the table absent,
 * and the migration itself uses `CREATE TABLE IF NOT EXISTS` as the
 * idempotence backstop, so calling {@see run()} repeatedly is safe. The
 * runner is invoked LAZILY — never at boot:
 * {@see \Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin::onEnable()} does zero
 * I/O, and the migration fires on the FIRST playback event this worker
 * processes, through the deferred schema-ensure closure built by
 * `LastfmPlugin::makeSchemaEnsurer()`. `LastfmBootSafetyTest` pins that
 * `onEnable()` must not run migrations or touch the database.
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm\Database
 * @since 1.1.0
 */
final class LastfmMigrationRunner
{
    /**
     * @param \Workerman\MySQL\Connection $db Workerman MySQL connection.
     */
    public function __construct(
        private readonly \Workerman\MySQL\Connection $db,
    ) {
    }

    /**
     * Ensure the plugin schema is present.
     *
     * Applies the one migration this plugin ships —
     * {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable()}
     * — directly. There is no registry, ordering, or versioning layer:
     * a future second migration means extending this method deliberately.
     *
     * DDL is issued ONLY after a `SHOW TABLES` pre-check proves the table
     * absent (LFM-13 belt). Rationale, kept honest about both layers:
     *  - the pre-check is the cheap, loud one: in the common case (host
     *    already created the mirrored table via its own migration) a
     *    present table means ZERO DDL reaches the server, so ~14 workers
     *    each ensuring on their first event never take metadata locks on
     *    a live table during peak playback;
     *  - `CREATE TABLE IF NOT EXISTS` stays as the correctness backstop:
     *    the check and the create are not atomic, a racing worker may
     *    create the table in between, and any unreadable pre-check shape
     *    (unexpected return) falls THROUGH to the still-idempotent CREATE
     *    rather than skipping it. The pre-check optimises; the IF-NOT-
     *    EXISTS spelling is what guarantees.
     *
     * Table ownership: the plugin keeps shipping this DDL (self-contained
     * installs) while the host's migrations create the identical mirrored
     * shape — the pre-check is what makes the two paths coexist quietly.
     */
    public function run(): void
    {
        if ($this->tableExists()) {
            return;
        }
        $migration = new \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable();
        $migration->up($this->db);
    }

    /**
     * Cheap existence probe for the one table this runner owns.
     *
     * @return bool True only when the probe positively shows a row;
     *               every other shape (empty list, non-array return,
     *               driver quirk) reads as "not proven present" so the
     *               caller proceeds to the idempotent CREATE.
     */
    private function tableExists(): bool
    {
        $rows = $this->db->query("SHOW TABLES LIKE 'lastfm_sessions'");
        return is_array($rows) && $rows !== [];
    }
}
