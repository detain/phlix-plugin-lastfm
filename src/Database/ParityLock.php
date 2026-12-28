<?php

/**
 * ParityLock.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm\Database;

/**
 * The one naming law for the plugin's advisory schema-repair locks.
 *
 * Both migration classes serialize their cross-process repair windows with a
 * MySQL user-level lock (`GET_LOCK` / `RELEASE_LOCK`) whose name combines the
 * current schema with the leg's marker, so racing first-ensures in different
 * workers never take concurrent metadata locks on the same live table.
 *
 * The name has to be built inside SQL, not in PHP: `DATABASE()` is the only
 * authoritative source of the schema the repair targets (the plugin receives a
 * host-bound {@see \Workerman\MySQL\Connection} and does not choose its
 * database name). That leaves one server-side constraint to respect, and the
 * composition the migrations used before S-lastfm-017 did not:
 *
 *   MySQL caps a user-level lock name at {@see self::MAX_NAME_LENGTH}
 *   characters. A name over the cap is not a warning — the statement fails
 *   outright (measured on the live venue: `SQLSTATE[42000] 4163 User-level
 *   lock name '…' should not exceed 64 characters`).
 *
 * With `CONCAT(DATABASE(), '.phlix_lastfm_claim_updated_at_parity')` the
 * marker alone costs 37 of the 64, so ANY host whose database name reaches 28
 * characters fails every parity leg's lock take — and because the failure is
 * an exception out of the migration, it strands the whole schema-ensure, not
 * just the hygiene repair. The plugin's own integration scratch names
 * (`phlix_exec_l001_<12 hex>`, 28 characters) sit exactly on that boundary,
 * which is how the venue exposed it: the S-lastfm-017 run cleared the two
 * recorded baseline reds and the suite walked, for the first time, into this
 * statement.
 *
 * The bound is structural rather than a budget anyone has to re-check when
 * adding a marker: the schema enters the name as a fixed-width digest of
 * {@see self::SCHEMA_TOKEN_LENGTH} hex characters, and the whole composition is
 * wrapped in `LEFT(…, 64)`, so the result cannot exceed the cap for any
 * database name and any marker length.
 * Determinism is what makes the lock a lock, and both halves are pure
 * functions of (schema, marker), so every worker computes the identical name.
 *
 * Two consequences worth stating plainly:
 *  - The name is no longer human-readable in `performance_schema`, only
 *    derivable. The marker still rides the emitted SQL text (the tests match it
 *    there), so the intent stays legible at the call site.
 *  - An upgrade that mixes an old-code worker (pre-cap name) with a new-code
 *    worker briefly lets the two hold *different* locks for the same repair.
 *    Every repair leg is idempotent and probe-guarded (a redundant MODIFY is a
 *    no-op DDL; an `ADD KEY` fires only on a probe that positively reports the
 *    index absent, and its 1061 rides the documented stand-down-and-retry
 *    path), so the worst case is one retried ensure — never corruption.
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm\Database
 * @since 1.3.0
 */
final class ParityLock
{
    /**
     * MySQL's ceiling on a user-level lock name, in characters.
     */
    public const MAX_NAME_LENGTH = 64;

    /**
     * How many digest characters identify the schema inside the name. 16 hex
     * digits (64 bits) is collision-free for the handful of schemas one server
     * hosts, and it leaves the whole rest of the cap for the marker: the
     * longest shipped marker is 37 characters, so 16 + 1 + 37 = 54 fits inside
     * {@see self::MAX_NAME_LENGTH} and no leg's marker is ever truncated into
     * another's.
     */
    public const SCHEMA_TOKEN_LENGTH = 16;

    /**
     * The name expression, as SQL text — the single place the cap is honored.
     *
     * @param string $marker The repair leg's identifier (a class constant).
     *
     * @throws \InvalidArgumentException on a marker that is not a bare
     *         identifier, because it is interpolated into SQL text.
     */
    public static function nameExpr(string $marker): string
    {
        if (preg_match('/^[A-Za-z0-9_.]{1,64}$/', $marker) !== 1) {
            throw new \InvalidArgumentException('Parity lock markers must be bare identifiers (letters, digits, underscore, dot).');
        }

        // SHA2() rather than SHA1()/MD5(): the legacy spellings are GONE from
        // MySQL 9.x (measured on the live 9.7.4 venue — error 1305 "FUNCTION
        // …SHA1 does not exist"), and a lock-naming kernel that throws 1305 is
        // exactly the stranding this class exists to prevent. SHA2 has been
        // present since MySQL 5.6 / MariaDB 10.0, so it covers every estate
        // venue. The digest is truncated to a fixed width, and LEFT(..., 64)
        // makes the ceiling structural, so a long marker simply loses its tail
        // rather than erroring the statement. Both halves are pure functions of
        // (schema, marker), which is what keeps two racing workers on the SAME
        // lock.
        return 'LEFT(CONCAT(LEFT(SHA2(DATABASE(), 256), ' . self::SCHEMA_TOKEN_LENGTH . '), \'.' . $marker . '\'), ' . self::MAX_NAME_LENGTH . ')';
    }

    /**
     * `SELECT GET_LOCK(<bounded name>, <timeout>)` — 1 acquired, 0 timed out,
     * NULL on error; every unreadable read means "not held" to the callers.
     */
    public static function acquireSql(string $marker, int $timeoutSeconds): string
    {
        return 'SELECT GET_LOCK(' . self::nameExpr($marker) . ', ' . $timeoutSeconds . ')';
    }

    /**
     * The matching release. It must recompute the identical name, which is why
     * both statements are built here rather than inlined at the call sites.
     */
    public static function releaseSql(string $marker): string
    {
        return 'SELECT RELEASE_LOCK(' . self::nameExpr($marker) . ')';
    }
}
