<?php

/**
 * Last.fm scrobbler plugin — durable playback-state migration.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations;

use Workerman\MySQL\Connection;

/**
 * Creates the plugin's durable scrobble-state tables.
 *
 * Two tables, one migration (they are one logical unit: the pair key
 * joins them):
 *
 *  - `lastfm_playback_start`  — the resume offset for the in-progress
 *    play of a (session, item) pair, plus the wall-clock moment the
 *    start was recorded. Persisted so a stop event landing on a
 *    DIFFERENT worker measures watched time from the stored offset
 *    instead of assuming zero (a resumed-at-90 % play must not credit
 *    the unplayed beginning).
 *  - `lastfm_scrobble_claim`  — one row per (session, item) pair
 *    recording the scrobble verdict: 'submitting' (a worker owns the
 *    in-flight submission), 'queued' (transient failure awaiting
 *    replay, submit tuple persisted), 'done' (accepted), 'terminal'
 *    (rejected for good). INSERT IGNORE on the primary key is the
 *    atomic cross-worker dedupe: exactly one worker wins the claim,
 *    and the verdict survives worker restarts, so a doomed track is
 *    never re-dispatched while a queued one still can be.
 *
 * Both are CREATE IF NOT EXISTS (replay-safe) behind the runner's
 * SHOW TABLES pre-check. There is NO host mirror of either table —
 * they are plugin-owned state, registered as non-mirrored in
 * LastfmMigrationsParityTest's roster. down() drops both: these two are
 * exactly the plugin-only tables the uninstall leg may remove (see the
 * ownership rule restated on {@see self::down()}). The claim is also
 * honest about its caller: the host's current uninstall path performs
 * zero table handling and invokes no down() at all (finding
 * phlix-lastfm-003), so today only tests reach this method — plugin
 * runtime never does, since `onDisable()` releases memory only.
 *
 * The claim table carries `idx_claim_updated_at (updated_at)` (phlix-
 * lastfm-010): the TTL sweep in {@see \Phlix\Plugins\Scrobbler\Lastfm\LastfmMysqlPlaybackStateStore::sweepExpired()}
 * deletes `WHERE updated_at < cutoff` on this hottest write table, and
 * without a range-accessible index that delete is a full scan from every
 * worker. CREATE IF NOT EXISTS cannot revise a present table, so boxes
 * installed before this index ship through the guarded parity leg
 * {@see self::ensureClaimUpdatedAtParity()} — the one ALTER this
 * migration issues, latched once per process and serialized across
 * racing first-ensures with a named GET_LOCK (the S-lastfm-012 idiom).
 *
 * SHAPE_LAG (PLATE2-LASTFM-QUEUE, 2026-12-12): the claim table's
 * `session_key` widened 64 -> 255 to carry a cipher envelope, exactly as
 * the owner widened the live `lastfm_sessions` column (both ceiling:
 * worst-case envelope for a 64-byte-capped session key measures 143
 * bytes = 'v1:' + base64(24-byte nonce + 64 + 16-byte tag)). No plugin-
 * side ALTER repairs THAT widening (the only ALTER this class ships is
 * the index parity leg above, which adds a key and revises no column),
 * so hosts whose claim table was created by the RETIRED 64-char DDL
 * need the owner ALTER BEFORE keyed enqueues
 * go live — the paste-ready statement ships in the lane register.
 * HAZARD if keying reaches a lagged host: claimPair's INSERT IGNORE
 * silences the data-too-long into a warning and MySQL TRUNCATES the
 * envelope to 64 chars (measured live: no exception, a 64-byte chopped
 * ciphertext lands). The row never leaks plaintext — the truncation
 * destroys the ciphertext and the drain refuses the unopenable envelope
 * row-wise — but the queued scrobble is silently stranded: a durability
 * loss, not a security loss, and the reason the widening lands as one
 * coherent change with the cipher leg. Hosts where the table does not
 * exist yet (lazily created on first playback event) simply get the
 * widened shape.
 *
 * @since 1.3.0
 */
final class CreateLastfmPlaybackStateTable implements MigrationInterface
{
    /**
     * Table name for the durable resume-offset rows.
     */
    public const NAME_START = 'lastfm_playback_start';

    /**
     * Table name for the durable scrobble-claim rows.
     */
    public const NAME_CLAIM = 'lastfm_scrobble_claim';

    /**
     * Name of the claim table's TTL-sweep range index (phlix-lastfm-010).
     */
    public const CLAIM_UPDATED_AT_INDEX = 'idx_claim_updated_at';

    /**
     * @var string MySQL named-lock label for the claim-index parity leg;
     *     the lock SELECT scopes it per schema with DATABASE().
     */
    private const PARITY_LOCK_NAME = 'phlix_lastfm_claim_updated_at_parity';

    /**
     * @var int Seconds the parity leg waits for the named lock before
     *     standing down to the next ensure.
     */
    private const PARITY_LOCK_TIMEOUT = 10;

    /**
     * Once-per-process latch for the claim-index parity leg (the
     * S-lastfm-012 idiom): after one completed evaluation (skip-probe or
     * ALTER), the leg issues zero queries for the rest of the worker's
     * life. Reset by tests through reflection (the repo's static-state
     * test seam).
     */
    private static bool $claimUpdatedAtParityDone = false;

    /**
     * Create both durable-state tables.
     *
     * No foreign keys and no CHECK constraints: pair lifetime is managed
     * by the scrobbler itself (claim released on re-arm, rows pruned),
     * and the estate's MySQL versions vary on constraint enforcement —
     * a plain relational shape is what the runner doctrine expects.
     *
     * A present table is NOT revised here — the claim table's
     * {@see self::CLAIM_UPDATED_AT_INDEX} on a legacy install is the
     * separate, replay-safe {@see self::ensureClaimUpdatedAtParity()} leg.
     */
    public function up(Connection $db): void
    {
        $db->query(
            'CREATE TABLE IF NOT EXISTS `' . self::NAME_START . '` (
                `session_id` VARCHAR(64) NOT NULL,
                `media_item_id` VARCHAR(36) NOT NULL,
                `user_id` VARCHAR(36) NOT NULL,
                `start_ticks` BIGINT NOT NULL DEFAULT 0,
                `started_at` INT NOT NULL DEFAULT 0,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`session_id`, `media_item_id`),
                KEY `idx_lastfm_playback_start_user` (`user_id`),
                KEY `idx_lastfm_playback_start_updated_at` (`updated_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $db->query(
            'CREATE TABLE IF NOT EXISTS `' . self::NAME_CLAIM . '` (
                `session_id` VARCHAR(64) NOT NULL,
                `media_item_id` VARCHAR(36) NOT NULL,
                `user_id` VARCHAR(36) NOT NULL,
                `state` VARCHAR(16) NOT NULL,
                `session_key` VARCHAR(255) NOT NULL DEFAULT \'\',
                `track` VARCHAR(255) DEFAULT NULL,
                `artist` VARCHAR(255) DEFAULT NULL,
                `album` VARCHAR(255) DEFAULT NULL,
                `scrobble_timestamp` INT NOT NULL DEFAULT 0,
                `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `not_before_at` INT NOT NULL DEFAULT 0,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`session_id`, `media_item_id`),
                KEY `idx_lastfm_scrobble_claim_user` (`user_id`),
                KEY `idx_lastfm_scrobble_claim_due` (`state`, `not_before_at`),
                KEY `' . self::CLAIM_UPDATED_AT_INDEX . '` (`updated_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /**
     * Add the claim table's TTL-sweep index to a box installed before it
     * shipped (phlix-lastfm-010).
     *
     * `CREATE TABLE IF NOT EXISTS` is inert against a present table, so
     * every legacy claim table lacks the index and the sweep's
     * `DELETE ... WHERE updated_at < cutoff` range scans the hottest
     * write table on every pass. This leg closes that gap: an
     * `information_schema.STATISTICS` probe answers whether the index
     * exists, and only a proven-absent index gets the one-shot
     * `ADD KEY` ALTER.
     *
     * Once-per-process (the S-lastfm-012 doctrine this repo already
     * ships for the sessions `user_id` leg): the whole leg rides a
     * static latch — the first completed evaluation settles it and
     * every later ensure short-circuits at zero queries. Cross-process:
     * the probe/ALTER window is serialized with a named `GET_LOCK`
     * scoped to the current schema, so racing first-ensures never take
     * concurrent metadata locks. A worker that cannot take the lock
     * STANDS DOWN without latching — the repair is best-effort schema
     * hygiene (the sweep is correct, merely slow, without the index)
     * and its next ensure retries the leg; the release rides a
     * `finally`, so a failed probe or ALTER can never strand it.
     *
     * Replay-safe: once the index exists the probe skips the ALTER.
     * Unlike the sessions MODIFY (a no-op DDL when already canonical),
     * a redundant `ADD KEY` is MySQL error 1061 — so the ALTER fires
     * ONLY on a probe that positively reports the index absent, and an
     * unreadable probe shape (driver quirk) is settled as "skip": the
     * sweep is correct without the index, merely slower, while a
     * throwing leg would latch the whole schema-ensure not-ready on a
     * healthy box every backoff window. A denial on the proven-absent
     * leg leaves the latch unset and rides the scrobbler's schema-ensure
     * backoff (lastfm-026), retried once the DDL is permitted again.
     */
    public function ensureClaimUpdatedAtParity(Connection $db): void
    {
        if (self::$claimUpdatedAtParityDone) {
            return;
        }

        if (self::lockValue($db->query('SELECT GET_LOCK(CONCAT(DATABASE(), \'.' . self::PARITY_LOCK_NAME . '\'), ' . self::PARITY_LOCK_TIMEOUT . ')')) !== 1) {
            // Another worker holds the repair right now. Stand down
            // un-latched: the next ensure takes the leg again, and by
            // then the holder's ALTER has landed or the lock is free.
            return;
        }

        try {
            $rows = $db->query('
                SELECT COUNT(*) AS n FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = \'' . self::NAME_CLAIM . '\'
                   AND INDEX_NAME = \'' . self::CLAIM_UPDATED_AT_INDEX . '\'
            ');

            $count = is_array($rows) && $rows !== [] && is_array($rows[0]) ? ($rows[0]['n'] ?? null) : null;
            if (!is_numeric($count) || (int) $count > 0) {
                // Proven present, or unreadable (see the docblock: an
                // unreadable shape must not gamble on a throwing
                // ADD KEY): settle the leg at zero DDL.
                self::$claimUpdatedAtParityDone = true;

                return;
            }

            $db->query('ALTER TABLE `' . self::NAME_CLAIM . '` ADD KEY `' . self::CLAIM_UPDATED_AT_INDEX . '` (`updated_at`)');
            self::$claimUpdatedAtParityDone = true;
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
     * Drop both tables (uninstall leg only, replay-safe).
     *
     * Ownership rule, stated on both down() legs (S-lastfm-004, finding
     * phlix-lastfm-028): these two tables are PLUGIN-owned — there is no
     * host mirror of either — so they are the only tables a plugin
     * uninstall leg may drop. The host-owned `lastfm_sessions` table is
     * never dropped here, and
     * {@see \Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmSessionsTable::down()}
     * is a no-op for exactly that reason.
     *
     * Caller truth, stated honestly (finding phlix-lastfm-003): the
     * host's current uninstall path performs zero table handling and
     * invokes no down() at all; today only tests reach this method. If
     * the host later wires uninstall to these legs (the host-side half
     * of the finding), this is the leg that removes the plugin's own
     * durable state. Plugin runtime never drops anything: `onDisable()`
     * releases memory only.
     */
    public function down(Connection $db): void
    {
        $db->query('DROP TABLE IF EXISTS `' . self::NAME_START . '`');
        $db->query('DROP TABLE IF EXISTS `' . self::NAME_CLAIM . '`');
    }
}
