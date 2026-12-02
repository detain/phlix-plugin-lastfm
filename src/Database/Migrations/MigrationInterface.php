<?php

/**
 * Database::Migrations::MigrationInterface.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations;

/**
 * Minimum interface that all Last.fm plugin migrations must implement.
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations
 * @since 1.1.0
 */
interface MigrationInterface
{
    /**
     * Apply the migration using the given Workerman MySQL connection.
     *
     * @param \Workerman\MySQL\Connection $db
     */
    public function up(\Workerman\MySQL\Connection $db): void;

    /**
     * Reverse the migration using the given Workerman MySQL connection.
     *
     * The uninstall leg: invoked by the host's rollback path (and tests),
     * never by plugin runtime — enable/disable must not destroy data.
     * Implementations must be replay-safe (e.g. `IF EXISTS` spelling).
     *
     * @param \Workerman\MySQL\Connection $db
     */
    public function down(\Workerman\MySQL\Connection $db): void;
}
