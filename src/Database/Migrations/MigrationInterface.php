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
     * The uninstall leg: it must never be invoked by plugin runtime —
     * enable/disable must not destroy data. State the caller honestly
     * (S-lastfm-004, finding phlix-lastfm-003): the host's current
     * uninstall path performs zero table handling and invokes no down()
     * at all, so today implementations are reached only by tests. An
     * implementation drops NOTHING that it does not own: a table whose
     * provenance is host-owned (mirrored shape) is a documented no-op
     * leg, and only plugin-owned tables may be dropped. Implementations
     * must be replay-safe (e.g. `IF EXISTS` spelling).
     *
     * @param \Workerman\MySQL\Connection $db
     */
    public function down(\Workerman\MySQL\Connection $db): void;
}
