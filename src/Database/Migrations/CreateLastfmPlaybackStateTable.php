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
 * LastfmMigrationsParityTest's roster. down() drops both; that is the
 * uninstall leg the host invokes and nothing else ever calls it.
 *
 * SHAPE_LAG (PLATE2-LASTFM-QUEUE, 2026-12-12): the claim table's
 * `session_key` widened 64 -> 255 to carry a cipher envelope, exactly as
 * the owner widened the live `lastfm_sessions` column (both ceiling:
 * worst-case envelope for a 64-byte-capped session key measures 143
 * bytes = 'v1:' + base64(24-byte nonce + 64 + 16-byte tag)). Migrations
 * never ALTER an existing table, so hosts whose claim table was created
 * by the RETIRED 64-char DDL need the owner ALTER BEFORE keyed enqueues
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
     * Create both durable-state tables.
     *
     * No foreign keys and no CHECK constraints: pair lifetime is managed
     * by the scrobbler itself (claim released on re-arm, rows pruned),
     * and the estate's MySQL versions vary on constraint enforcement —
     * a plain relational shape is what the runner doctrine expects.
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
                KEY `idx_lastfm_scrobble_claim_due` (`state`, `not_before_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /**
     * Drop both tables (uninstall leg only, replay-safe).
     */
    public function down(Connection $db): void
    {
        $db->query('DROP TABLE IF EXISTS `' . self::NAME_START . '`');
        $db->query('DROP TABLE IF EXISTS `' . self::NAME_CLAIM . '`');
    }
}
