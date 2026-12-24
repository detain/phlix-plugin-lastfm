<?php

/**
 * Unit::LastfmOrphanDurableStateTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PDO;
use Phlix\Plugins\Scrobbler\Lastfm\Database\LastfmMigrationRunner;
use Phlix\Plugins\Scrobbler\Lastfm\Database\Migrations\CreateLastfmPlaybackStateTable;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmConfig;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmMysqlPlaybackStateStore;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use Workerman\MySQL\Connection;

/**
 * S-lastfm-004 (findings phlix-lastfm-003, phlix-lastfm-028) — the
 * enable-time orphan leg.
 *
 * The host's uninstall performs zero table handling, so a box that
 * uninstalled and reinstalled this plugin wakes up holding the previous
 * install's durable playback-state rows. Those rows are not inert: a
 * stale `done`/`terminal` verdict makes the scrobbler refuse the
 * identical listen, silently, until the 24 h TTL ages it out.
 *
 * The acceptance rule this file pins is a posture, not just a mechanism:
 *  - law 1: DEFAULT KEEP + WARN. Detection alone must never delete, and
 *    the warning must name the counts so the operator sees the condition
 *    instead of its symptom.
 *  - law 2: rows are deleted ONLY behind the explicit
 *    `cleanup_orphan_state` opt-in.
 *  - law 3: the leg is scoped to the plugin's OWN two tables — the
 *    host-owned `lastfm_sessions` is never named (the same ownership rule
 *    the down() docblocks carry).
 *  - law 4: a clean box is silent — no warning, no delete.
 *  - law 5: the leg is contained. A throw inside it is logged and
 *    swallowed, because re-throwing would reset the scrobbler's one-shot
 *    schema guard and replay the DDL legs on the next event.
 *
 * The venue is the deferred schema-ensure closure itself (reflected out
 * of the plugin), driven through a container with no migration runner —
 * the repo's "schema managed elsewhere" arm, which is precisely where an
 * orphan census is legal to run.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 */
#[CoversClass(LastfmPlugin::class)]
#[CoversClass(LastfmMysqlPlaybackStateStore::class)]
#[AllowMockObjectsWithoutExpectations]
final class LastfmOrphanDurableStateTest extends TestCase
{
    /**
     * Law 1: orphans found, opt-in NOT set — the rows are KEPT and one
     * warning names both counts and the knob that would clear them.
     */
    public function testOrphansAreKeptAndWarnedWithoutTheOptIn(): void
    {
        $db = new OrphanVenueConnection(claimRows: 3, startRows: 1);
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: false);

        $this->runDeferredEnsure($plugin, $db);

        $this->assertSame(
            [],
            $db->deletes(),
            'detection alone never deletes — the default posture is keep + warn [lastfm-003]',
        );
        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning'));
        $this->assertCount(1, $warnings, 'exactly one operator warning on an orphaned box');
        $this->assertStringContainsString('previous install', $warnings[0]['message']);
        $this->assertStringContainsString('cleanup_orphan_state', $warnings[0]['message'], 'the warning names the opt-in that would clear the rows');
        $this->assertSame(3, $warnings[0]['context']['claim_rows'] ?? null, 'the claim count is stated, not hand-waved');
        $this->assertSame(1, $warnings[0]['context']['start_rows'] ?? null, 'and so is the start count');
    }

    /**
     * Law 2 + law 3: opt-in SET — the plugin deletes its own two tables
     * and reports what it removed. No statement names the host-owned
     * sessions table.
     */
    public function testTheOptInDeletesOnlyThePluginOwnedTables(): void
    {
        $db = new OrphanVenueConnection(claimRows: 2, startRows: 5);
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $this->runDeferredEnsure($plugin, $db);

        $deletes = $db->deletes();
        $this->assertSame(
            [
                'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`',
                'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_START . '`',
            ],
            $deletes,
            'the opt-in cleanup empties exactly the two plugin-owned tables, in that order [lastfm-003]',
        );
        foreach ($db->statements as $sql) {
            $this->assertStringNotContainsString('lastfm_sessions', $sql, 'the host-owned table is out of scope for a plugin cleanup [lastfm-028]');
        }

        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning'));
        $this->assertCount(1, $warnings, 'the cleanup is loud about what it did');
        $this->assertStringContainsString('cleanup_orphan_state', $warnings[0]['message']);
        $this->assertSame(7, $warnings[0]['context']['rows_deleted'] ?? null, 'the deleted-row count is reported');
    }

    /**
     * Law 4: a clean box is silent — no warning, no delete. The leg must
     * cost an ordinary enable nothing it did not need.
     */
    public function testACleanBoxLogsNothingAndDeletesNothing(): void
    {
        $db = new OrphanVenueConnection(claimRows: 0, startRows: 0);
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $this->runDeferredEnsure($plugin, $db);

        $this->assertSame([], $db->deletes(), 'nothing to clean means no DELETE at all, even with the opt-in set');
        $this->assertSame([], array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning')), 'a healthy enable draws no warning');
    }

    /**
     * Law 5: the leg is contained. A census that throws must not escape
     * the ensure — an escaped throw would reset the scrobbler's one-shot
     * schema guard and replay the DDL legs on every following event.
     */
    public function testAFailingOrphanLegNeverUnwindsASucceededSchemaEnsure(): void
    {
        $db = new OrphanVenueConnection(claimRows: 1, startRows: 0, failOnCensus: true);
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $this->runDeferredEnsure($plugin, $db);

        $this->assertSame([], $db->deletes(), 'a box it cannot read is a box it must not delete');
        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning'));
        $this->assertNotCount(0, $warnings, 'the failed leg is logged, never swallowed in silence');
        $this->assertStringContainsString('orphan-state leg failed', $warnings[0]['message']);
    }

    /**
     * A process-local host (no durable store at all) has nothing to
     * detect: the leg stands down without issuing a single query.
     */
    public function testAHostWithNoDurableStoreRunsNoOrphanQueries(): void
    {
        $db = new OrphanVenueConnection(claimRows: 1, startRows: 1);
        $logger = new OrphanRecorderLogger();
        $plugin = $this->plugin($logger, cleanupOptIn: true);

        $ensure = $this->ensureClosure($plugin, null);
        $ensure();

        $this->assertSame([], $db->statements, 'the no-store arm issues zero queries');
        $this->assertSame(
            [],
            array_values(array_filter($logger->records, static fn (array $r): bool => $r['level'] === 'warning')),
            'and logs no orphan warning — there is no durable vocabulary to speak',
        );
    }

    /**
     * Build a plugin configured for a usable enable, with or without the
     * opt-in flag.
     */
    private function plugin(\Psr\Log\LoggerInterface $logger, bool $cleanupOptIn): LastfmPlugin
    {
        $plugin = new LastfmPlugin(
            LastfmConfig::fromArray([
                'enabled'              => true,
                'api_key'              => 'API_KEY',
                'shared_secret'        => 'SECRET',
                'cleanup_orphan_state' => $cleanupOptIn,
            ]),
            $logger,
        );

        return $plugin;
    }

    /**
     * Reflect the deferred ensure closure out of the plugin and run it
     * against a container with no migration runner registered — the
     * "schema managed elsewhere" arm, where the orphan leg still runs.
     */
    private function runDeferredEnsure(LastfmPlugin $plugin, Connection $db): void
    {
        $store = new LastfmMysqlPlaybackStateStore($db);
        $ensure = $this->ensureClosure($plugin, $store);
        $ensure();
    }

    /**
     * @return callable(): void
     */
    private function ensureClosure(LastfmPlugin $plugin, ?LastfmMysqlPlaybackStateStore $store): callable
    {
        $method = new \ReflectionMethod($plugin, 'makeSchemaEnsurer');
        $method->setAccessible(true);

        /** @var callable(): void $ensure */
        $ensure = $method->invoke($plugin, new NoRunnerContainer(), $store);

        return $ensure;
    }
}

/**
 * Container that registers no migration runner: the closure takes the
 * "schema managed elsewhere" branch, which is the arm the orphan leg
 * rides in this venue.
 */
final class NoRunnerContainer implements ContainerInterface
{
    public function get(string $id): mixed
    {
        throw new class ('not bound') extends \RuntimeException implements \Psr\Container\NotFoundExceptionInterface {
        };
    }

    public function has(string $id): bool
    {
        return $id !== LastfmMigrationRunner::class;
    }
}

/**
 * Census-and-cleanup venue: answers the two COUNT probes with the seeded
 * row counts and records every DELETE. Writes are counted, not applied —
 * this file's laws are about WHICH statements arrive and how many rows
 * they report, and the row-level delete semantics are convicted in
 * {@see LastfmPlaybackStateClaimLifecycleTest}.
 */
final class OrphanVenueConnection extends Connection
{
    /** @var list<string> every statement, whitespace-normalised */
    public array $statements = [];

    /** @var list<string> every DELETE, in arrival order */
    public array $deleteStatements = [];

    public function __construct(
        private readonly int $claimRows,
        private readonly int $startRows,
        private readonly bool $failOnCensus = false,
    ) {
        // Deliberately skip the parent ctor: no PDO handle is ever opened.
    }

    /** @return list<string> */
    public function deletes(): array
    {
        return $this->deleteStatements;
    }

    public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
    {
        $sql = (string) preg_replace('/\s+/', ' ', trim((string) $query));
        $this->statements[] = $sql;

        if (str_starts_with($sql, 'DELETE')) {
            $this->deleteStatements[] = $sql;

            // Mirror MySQL's rowCount for a WHERE-less delete: the whole
            // table's census. The store sums these to report what it
            // removed, so the venue must answer the count it would really
            // affect — not the 0 a no-op would return.
            if ($sql === 'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_CLAIM . '`') {
                return $this->claimRows;
            }
            if ($sql === 'DELETE FROM `' . CreateLastfmPlaybackStateTable::NAME_START . '`') {
                return $this->startRows;
            }

            return 0;
        }

        if (preg_match('/^SELECT COUNT\(\*\) AS n FROM `([^`]+)`$/', $sql, $m) === 1) {
            if ($this->failOnCensus) {
                throw new \RuntimeException('census denied');
            }

            return [['n' => $m[1] === CreateLastfmPlaybackStateTable::NAME_CLAIM ? $this->claimRows : $this->startRows]];
        }

        return [];
    }
}

/**
 * PSR-3 recorder: every line kept as {level, message, context} so a law
 * about LOUDNESS can count warnings rather than read a transcript.
 */
final class OrphanRecorderLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [
            'level'   => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
