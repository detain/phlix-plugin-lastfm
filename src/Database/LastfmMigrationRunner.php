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
 * idempotence backstop, so calling {@see run()} repeatedly is safe. A
 * second, always-on leg — {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable::ensureUserIdParity()}
 * — reconciles a present 023-era `CHAR(36)` `user_id` column to the
 * canonical `VARCHAR(36)` shape; it is replay-safe by column-type probe,
 * so the ALTER fires at most once per table. The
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
     * Ensure the plugin schema is present and in the canonical shape.
     *
     * Applies the one migration this plugin ships —
     * {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable()}
     * — directly. There is no registry, ordering, or versioning layer:
     * a future second migration means extending this method deliberately.
     *
     * CREATE DDL is issued ONLY after a `SHOW TABLES` pre-check proves the
     * table absent (LFM-13 belt). Rationale, kept honest about both layers:
     *  - the pre-check is the cheap, loud one: in the common case (host
     *    already created the mirrored table via its own migration) a
     *    present table means ZERO CREATE reaches the server, so ~14 workers
     *    each ensuring on their first event never take metadata locks on
     *    a live table during peak playback;
     *  - `CREATE TABLE IF NOT EXISTS` stays as the correctness backstop:
     *    the check and the create are not atomic, a racing worker may
     *    create the table in between, and any unreadable pre-check shape
     *    (unexpected return) falls THROUGH to the still-idempotent CREATE
     *    rather than skipping it. The pre-check optimises; the IF-NOT-
     *    EXISTS spelling is what guarantees.
     *
     * The `user_id` parity leg then runs on every ensure. It is a plain
     * `information_schema` read followed by a conditional one-shot ALTER,
     * so it carries none of the CREATE's metadata-lock concern on healthy
     * canonical tables (the probe answers `varchar(36)` and zero DDL
     * follows), and it never double-runs: once repaired, the probe skips.
     *
     * Table ownership: the plugin keeps shipping this DDL (self-contained
     * installs) while the host's migrations create the mirrored shape —
     * the pre-check is what makes the two paths coexist quietly, and
     * `tests/Unit/LastfmMigrationsParityTest` is the executable guard that
     * keeps the mirrored shape honest: it replays every shipped migration's
     * `up()` through a recording connection and compares the DDL the plugin
     * would actually issue — shared column definitions, the primary key,
     * secondary-index shapes, and ENGINE/CHARSET/COLLATE — against the
     * host's latest create for each mirrored table, with the host-only
     * `username` divergence on an explicit allow-list. (S-lastfm-19 did
     * that cross-check by hand and deferred the pin; this guard-test is the
     * deferred leg, so the parity claim can never rot silently.)
     *
     * User-link integrity: `user_id` carries no database-enforced foreign
     * key, by decision — the host's 023/089 DDL declares none, and one
     * bolted onto the plugin copy would fork exactly the schema the parity
     * guard pins. Disconnect deletes the row on both code paths (the host's
     * `LastfmSessionRepository::delete()` on admin disconnect; the plugin's
     * invalid-session self-heal on API rejection), so orphan rows arise
     * only from host-side user deletion; they are inert — nothing reads a
     * session row without a live `user_id` lookup — and their cleanup is a
     * host-side duty. README's "Session-row lifecycle" carries the
     * operator-facing statement of this posture.
     */
    public function run(): void
    {
        $migration = new \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable();
        if (!$this->has()) {
            $migration->up($this->db);
        }
        $migration->ensureUserIdParity($this->db);
    }

    /**
     * Cheap existence probe for the one table this runner owns.
     *
     * @return bool True only when the probe positively shows a row;
     *               every other shape (empty list, non-array return,
     *               driver quirk) reads as "not proven present" so the
     *               caller proceeds to the idempotent CREATE.
     */
    private function has(): bool
    {
        $rows = $this->db->query("SHOW TABLES LIKE 'lastfm_sessions'");
        return is_array($rows) && $rows !== [];
    }
}
