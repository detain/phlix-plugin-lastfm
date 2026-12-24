<?php

/**
 * Database::LastfmMigrationRunner.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm\Database;

use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable;

/**
 * Runs database migrations for the Last.fm plugin.
 *
 * Issues DDL only when a `SHOW TABLES` pre-check proves the table absent,
 * and the migration itself uses `CREATE TABLE IF NOT EXISTS` as the
 * idempotence backstop, so calling {@see run()} repeatedly is safe. Three
 * second, always-on legs — {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable::ensureUserIdParity()},
 * {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::ensureClaimUpdatedAtParity()}
 * and {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable::ensureColumnShapeParity()}
 * — reconcile present tables to the canonical shape (a 023-era `CHAR(36)`
 * `user_id` column to `VARCHAR(36)`; a claim table predating the TTL-sweep
 * index to the indexed one; legacy plugin-column shapes — the pre-cipher
 * 64-char `session_key`, the signed-INT epoch columns, the case-insensitive
 * key collation — to the S-lastfm-006 batch); each is replay-safe by its
 * own probe, so the ALTER fires at most once per table. All three ride
 * once-per-process latches and named GET_LOCKs (S-lastfm-012). The
 * runner is invoked LAZILY — never at boot:
 * {@see \Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin::onEnable()} does zero
 * I/O, and the migration fires on the FIRST playback event this worker
 * processes, through the deferred schema-ensure closure built by
 * `LastfmPlugin::makeSchemaEnsurer()`. A run that throws is latched by the
 * scrobbler as a not-ready verdict for one backoff window
 * (`LastfmScrobbler::SCHEMA_RETRY_BACKOFF_SECONDS`, lastfm-026): under a
 * persistent DDL denial the legs replay at most once per window, not once
 * per event. `LastfmBootSafetyTest` pins that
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
     * Applies the migrations this plugin ships directly: the
     * host-mirrored {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable()}
     * (with its `user_id` parity leg), then the plugin-owned
     * {@see CreateLastfmPlaybackStateTable()} pair that carries the durable
     * scrobble state (start offsets + submission claims) with its claim-index
     * parity leg (phlix-lastfm-010). There is no
     * registry, ordering, or versioning layer: the legs run in the order
     * written, and a future third migration means extending this method
     * deliberately.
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
     *
     * The playback-state duo (`lastfm_playback_start`,
     * `lastfm_scrobble_claim`) has NO host mirror by design — the tables
     * exist only for this plugin's own cross-worker dedupe and durable
     * replay, and are declared in the parity guard's
     * `NON_MIRRORED_TABLES` roster so the discovery arm keeps its teeth for
     * any future table.
     */
    public function run(): void
    {
        $migration = new \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable();
        if (!$this->has()) {
            $migration->up($this->db);
        }
        $migration->ensureUserIdParity($this->db);

        // The durable state pair is gated as ONE leg: both tables ship in a
        // single migration, and a half-created duo (a crash between the two
        // CREATEs) must heal on the next ensure — the IF-NOT-EXISTS backstop
        // skips whichever table already survived. The positive-probe law is
        // the same as has(): any non-positive shape falls through to the
        // idempotent CREATE.
        if (!$this->hasPlaybackState()) {
            (new CreateLastfmPlaybackStateTable())->up($this->db);
        }
        // The claim table's TTL-sweep index parity leg (phlix-lastfm-010)
        // runs on every ensure like the sessions leg above: fresh installs
        // get the index in the CREATE and the probe settles it at zero
        // DDL; legacy boxes get the one-shot ADD KEY. Latched once per
        // process, serialized across workers by its named GET_LOCK.
        (new CreateLastfmPlaybackStateTable())->ensureClaimUpdatedAtParity($this->db);
        // The S-lastfm-006 column-shape batch (findings phlix-lastfm-005 /
        // -031 / -032) rides the same doctrine: one COLUMNS probe over both
        // plugin tables, one grouped MODIFY ALTER per deviating table,
        // latched once per process behind its own named GET_LOCK. Fresh
        // installs are settled by the probe at zero DDL; a legacy box is
        // widened (64-char claim key -> 255), moved off signed-INT 2038
        // epochs and onto the binary-safe key collation without any
        // owner-side ALTER.
        (new CreateLastfmPlaybackStateTable())->ensureColumnShapeParity($this->db);
    }

    /**
     * Cheap existence probe for the host-mirrored sessions table; the
     * plugin-owned playback pair has its own probe,
     * {@see self::hasPlaybackState()}.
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

    /**
     * Positive-probe pair for the two plugin-owned playback-state tables.
     *
     * @return bool True only when BOTH probes positively show their table;
     *               anything else reads as "not proven present" so the
     *               caller runs the idempotent CREATE pair.
     */
    private function hasPlaybackState(): bool
    {
        $start = $this->db->query('SHOW TABLES LIKE \'' . CreateLastfmPlaybackStateTable::NAME_START . '\'');
        $claim = $this->db->query('SHOW TABLES LIKE \'' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '\'');

        return is_array($start) && $start !== []
            && is_array($claim) && $claim !== [];
    }
}
