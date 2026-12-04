<?php

/**
 * Unit::LastfmSessionRepositoryBindingTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository;
use Workerman\MySQL\Connection;

/**
 * Shared black-box recorder behind the PDO fakes below. Every value the
 * vendor {@see Connection} passes to `prepare()`, `bindParam()` and
 * `execute()` is captured here so the test can assert on the full
 * binding path, not just the repository's call site.
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmSessionRepository::class)]
final class LastfmBindingRecorder
{
    /** @var list<string> SQL strings handed to PDO::prepare(), in order. */
    public array $prepareCalls = [];

    /** @var list<array{0: int|string, 1: mixed}> [which, value] per bindParam(). */
    public array $binds = [];

    public int $executeCount = 0;

    /** @var list<array<string, mixed>> Scripted fetchAll() rows. */
    public array $rows = [];

    public int $affectedRows = 1;
}

/**
 * Stand-in for PDOStatement. Deliberately NOT a PDOStatement subclass:
 * the vendor reaches the statement only through the untyped `$sQuery`
 * property, so a duck-typed fake keeps the probe socket-free.
 */
final class LastfmFakePdoStatement
{
    public function __construct(
        private readonly LastfmBindingRecorder $recorder,
        private readonly string $preparedSql,
    ) {
        $this->recorder->prepareCalls[] = $preparedSql;
    }

    /**
     * Mirrors the real signature loosely (the vendor calls it with two
     * positional arguments only). Disclosure rider from W-min52, updated
     * by S-lastfm-11: the vendor's LIST-argument path binds 0-based
     * offsets which a real PDOStatement rejects with a ValueError — the
     * repository now binds by NAME (associative params arrays), so every
     * `which` recorded here is a `:placeholder` string that a real
     * PDOStatement accepts under either prepare mode.
     */
    public function bindParam(mixed $which, mixed $value): bool
    {
        $this->recorder->binds[] = [$which, $value];

        return true;
    }

    public function execute(): bool
    {
        $this->recorder->executeCount++;

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function fetchAll(int $mode = 2): array
    {
        return $this->recorder->rows;
    }

    public function fetch(int $mode = 2): mixed
    {
        return false;
    }

    public function rowCount(): int
    {
        return $this->recorder->affectedRows;
    }
}

/** Stand-in for PDO: records prepare() and hands back the scripted statement. */
final class LastfmFakePdo
{
    public function __construct(private readonly LastfmBindingRecorder $recorder)
    {
    }

    public function prepare(string $query): LastfmFakePdoStatement
    {
        return new LastfmFakePdoStatement($this->recorder, $query);
    }

    public function lastInsertId(): string
    {
        return '7';
    }
}

/**
 * Socket-free probe: skips the vendor constructor (which would open a
 * real PDO connection) and overrides `connect()` so the inherited
 * prepare/bind/execute path runs untouched against {@see LastfmFakePdo}.
 * This is the piece that lets the test exercise the REAL vendor binding
 * code rather than a mocked `query()` — the exact gap [review lastfm
 * minors M-10] names.
 */
final class LastfmBindingProbeConnection extends Connection
{
    public function __construct(private readonly LastfmFakePdo $fakePdo)
    {
        // Intentionally no parent::__construct(): the vendor constructor
        // calls connect() against a live MySQL socket. The property
        // initializers still run, and every query flows through the
        // inherited execute()/bindMore() implementation under test.
    }

    protected function connect(): void
    {
        $this->pdo = $this->fakePdo;
    }
}

/**
 * W-min52 M-10 [review lastfm minors W-min52] — pin that the session
 * repository's values reach MySQL as prepared-statement parameters,
 * never as interpolated SQL text, verified against the real
 * workerman/mysql binding path (the sibling suites mock `query()` and
 * therefore cannot see it).
 *
 * S-lastfm-11 (findings phlix-lastfm-010, phlix-lastfm-011): the
 * repository now binds named `:placeholders` with associative params
 * arrays — the one shape correct on BOTH binding roads (pristine vendor
 * and the host's PhlixMySQLConnection override) — and the prepare-model
 * claim is stated as composed truth (vendor native default, host emulated
 * override for coroutine safety) instead of asserting native prepares as
 * the binding contract.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 * @since 1.2.0
 */
final class LastfmSessionRepositoryBindingTest extends TestCase
{
    /**
     * A hostile user id must appear exactly once — in the bind log — and
     * never inside the string handed to PDO::prepare().
     */
    public function testFindByUserIdPreparesPlaceholderSqlAndBindsValueNotInterpolates(): void
    {
        $recorder = new LastfmBindingRecorder();
        $repository = new LastfmSessionRepository(
            new LastfmBindingProbeConnection(new LastfmFakePdo($recorder))
        );
        $hostile = "evil'; DROP TABLE lastfm_sessions; --";
        $recorder->rows = [[
            'user_id'      => $hostile,
            'session_key'  => 'SK',
            'connected_at' => '2026-01-01 00:00:00',
        ]];

        $row = $repository->findByUserId($hostile);

        $this->assertSame([
            'SELECT user_id, session_key, connected_at FROM lastfm_sessions WHERE user_id = :user_id',
        ], $recorder->prepareCalls, 'the prepared statement must be the constant named-placeholder SQL');
        $this->assertStringNotContainsString('DROP TABLE', $recorder->prepareCalls[0]);
        $this->assertStringNotContainsString($hostile, $recorder->prepareCalls[0]);
        // S-lastfm-11 (phlix-lastfm-010): named shape, zero positional slots.
        $this->assertSame(0, substr_count($recorder->prepareCalls[0], '?'));
        $this->assertStringContainsString('= :user_id', $recorder->prepareCalls[0]);
        // The vendor bind() prefixes the string array key, so the hostile
        // value reaches bindParam() as `:user_id` — the name-correct shape
        // both binding roads honour. The value travelled through the bind
        // log, never through the SQL text.
        $this->assertSame([[':user_id', $hostile]], $recorder->binds);
        $this->assertSame(1, $recorder->executeCount);
        $this->assertIsArray($row);
        $this->assertSame('SK', $row['session_key']);
    }

    /**
     * save() carries the user id and session key as two ordered bind
     * parameters; neither may leak into the prepared text.
     */
    public function testSaveCarriesBothValuesThroughBindParametersNeverSqlText(): void
    {
        $recorder = new LastfmBindingRecorder();
        $repository = new LastfmSessionRepository(
            new LastfmBindingProbeConnection(new LastfmFakePdo($recorder))
        );
        $hostile = "x'; INSERT INTO lastfm_sessions VALUES ('pwned'); --";

        $repository->save('user-1', $hostile);

        $this->assertCount(1, $recorder->prepareCalls);
        $sql = $recorder->prepareCalls[0];
        $this->assertStringStartsWith('INSERT INTO lastfm_sessions', $sql);
        // S-lastfm-11: two named slots, no positional placeholder anywhere.
        $this->assertSame(0, substr_count($sql, '?'), 'zero ? slots remain in the upsert text');
        $this->assertStringContainsString('VALUES (:user_id, :session_key, NOW())', $sql);
        $this->assertStringNotContainsString($hostile, $sql);
        $this->assertSame([[':user_id', 'user-1'], [':session_key', $hostile]], $recorder->binds);
        $this->assertSame(1, $recorder->executeCount);
    }

    /** delete() binds the user id rather than concatenating it. */
    public function testDeleteBindsUserIdAgainstPreparedStatement(): void
    {
        $recorder = new LastfmBindingRecorder();
        $repository = new LastfmSessionRepository(
            new LastfmBindingProbeConnection(new LastfmFakePdo($recorder))
        );
        $hostile = "evil' OR '1'='1";

        $repository->delete($hostile);

        $this->assertSame(
            ['DELETE FROM lastfm_sessions WHERE user_id = :user_id'],
            $recorder->prepareCalls
        );
        $this->assertStringNotContainsString($hostile, $recorder->prepareCalls[0]);
        $this->assertSame([[':user_id', $hostile]], $recorder->binds);
        $this->assertSame(1, $recorder->executeCount);
    }

    /** The key-qualified arm (phlix-lastfm-015) binds BOTH values by name. */
    public function testDeleteKeyQualifiedArmBindsBothValuesByName(): void
    {
        $recorder = new LastfmBindingRecorder();
        $repository = new LastfmSessionRepository(
            new LastfmBindingProbeConnection(new LastfmFakePdo($recorder))
        );
        $hostileKey = "sk'; DELETE FROM lastfm_sessions; --";

        $repository->delete('user-1', $hostileKey);

        $this->assertSame(
            ['DELETE FROM lastfm_sessions WHERE user_id = :user_id AND session_key = :session_key'],
            $recorder->prepareCalls
        );
        $this->assertStringNotContainsString($hostileKey, $recorder->prepareCalls[0]);
        $this->assertSame(
            [[':user_id', 'user-1'], [':session_key', $hostileKey]],
            $recorder->binds
        );
        $this->assertSame(1, $recorder->executeCount);
    }

    /**
     * Prepare-model truth, stated COMPOSED (S-lastfm-11, finding
     * phlix-lastfm-011). The pristine vendor connect() defaults to NATIVE
     * prepares — pinned below against the vendored source bytes (hermetic:
     * composer.lock pins the package). The deployed road is NOT that
     * default: the host's PhlixMySQLConnection (phlix-server
     * src/Common/Database/) re-connects through the vendor path and then
     * forces ATTR_EMULATE_PREPARES=true, because under the Swoole
     * coroutine runtime native per-statement server state on the shared
     * socket leaks across yields and wedges the connection. Asserting
     * "native prepares are the binding contract" was therefore false to
     * the composed system. What keeps values out of SQL text is
     * bindParam(), which both modes use — and the second pin below
     * anchors the exact vendor line that turns an associative key into a
     * `:name` bind, the shape this suite pins and the host override
     * passes through untouched.
     */
    public function testVendorNativeDefaultAndHostEmulatedOverrideBothBindByParam(): void
    {
        $source = file_get_contents(
            \dirname(__DIR__, 2) . '/vendor/workerman/mysql/src/Connection.php'
        );

        $this->assertIsString($source, 'the vendored workerman/mysql Connection must be present');
        $this->assertStringContainsString(
            'setAttribute(PDO::ATTR_EMULATE_PREPARES, false)',
            $source,
            'the pristine vendor default is native prepares — documented as a default, '
            . 'not as this repository\'s safety contract (the host subclass overrides it to emulated)'
        );
        $this->assertStringContainsString(
            'array(":" . $para, $value)',
            $source,
            'the named-bind road: vendor bind() prefixes string params keys with ":" before bindParam()'
        );
    }
}
