<?php

/**
 * Unit::LastfmApiDefaultHttpTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmPlugin;

/**
 * Shape pins for the blocking default HTTP runner in {@see LastfmApi}.
 *
 * This callable is NOT the production transport. workerman/http-client is a
 * runtime require as of phlix-lastfm-006 (S-lastfm-14) — the old require-dev
 * placement made this blocking runner the accidental default on every
 * `--no-dev` host install, and the "production transport whenever
 * workerman/http-client is absent" framing that used to headline this file
 * is retired with that placement. The blocking leg keeps exactly the venues
 * its own contract names: CLI scripts and tests (the executable wire tests
 * live in tests/CLI, driven against a scripted loopback socket), plus the
 * documented degraded arm of the context gate when a dispatch lands outside
 * a coroutine ({@see LastfmPlugin::contextGatedRunner()}).
 *
 * What is pinned here is the SHAPE those venues rely on: the callable
 * signature, the static-closure form, and the explicit strict-TLS context
 * flags in parity with the async client — so neither transport can drift
 * weaker than the other. Wire behavior (status parsing, the ignore_errors
 * envelope cure, zero-status on refusal) is executed, not asserted by
 * reflection, in the CLI suite; no test in either file leaves 127.0.0.1.
 *
 * @package Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm
 * @since 0.15.0
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmApi::class)]
final class LastfmApiDefaultHttpTest extends TestCase
{
    /**
     * Test that defaultHttp() returns a callable with the correct signature.
     * We verify this via reflection without making actual network calls.
     */
    public function testDefaultHttpReturnsCallableWithCorrectSignature(): void
    {
        $callable = LastfmApi::defaultHttp();

        $this->assertIsCallable($callable);

        $reflection = new \ReflectionFunction($callable);
        $params = $reflection->getParameters();

        $this->assertSame('url', $params[0]->getName());
        $this->assertSame('body', $params[1]->getName());
        $this->assertSame('headers', $params[2]->getName());

        $returnType = $reflection->getReturnType();
        $this->assertNotNull($returnType);
        $this->assertSame('array', $returnType->getName());
    }

    /**
     * Test that the callable returned by defaultHttp() handles headers correctly.
     * We verify the internal structure by checking that the closure has the
     * expected use variables and behavior patterns.
     */
    public function testDefaultHttpReturnedCallableIsStaticClosure(): void
    {
        $callable = LastfmApi::defaultHttp();

        $reflection = new \ReflectionFunction($callable);

        // The closure should be static (doesn't capture $this)
        $this->assertTrue($reflection->isStatic());
    }

    /**
     * Context-shape pin: the blocking fallback states its TLS policy
     * explicitly — verify_peer/verify_peer_name on, self-signed refused —
     * rather than inheriting whatever the stream defaults happen to be, and
     * the HTTP leg keeps the transport settings the runner depends on.
     */
    public function testDefaultHttpContextStatesStrictTlsFlags(): void
    {
        $options = LastfmApi::defaultHttpContextOptions("X-Test: 1\r\n", 'body=x');

        $this->assertSame(
            ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
            $options['ssl'],
        );
        $this->assertSame('POST', $options['http']['method']);
        $this->assertSame("X-Test: 1\r\n", $options['http']['header']);
        $this->assertSame('body=x', $options['http']['content']);
        $this->assertSame(10, $options['http']['timeout']);
        $this->assertTrue($options['http']['ignore_errors']);
    }

    /**
     * Parity pin: the blocking fallback and the async client carry the same
     * three TLS verification flags, so neither transport can drift weaker
     * than the other. (`peer_name` is async-only: the vendor pool loses its
     * auto-extracted host, while the stream wrapper derives it from the URL.)
     */
    public function testDefaultHttpTlsFlagsMatchAsyncStrictSubtree(): void
    {
        $asyncSsl = LastfmPlugin::asyncClientOptions()['context']['ssl'];
        unset($asyncSsl['peer_name']);

        $this->assertSame($asyncSsl, LastfmApi::defaultHttpContextOptions('', '')['ssl']);
    }

    /**
     * S-lastfm-018 (phlix-lastfm-019): the blocking fallback is the arm that
     * actually blocks a worker, so it MUST take the drain's wall clock. The
     * runner closure declares the optional monotonic deadline as its fourth
     * parameter, and the timeout it dials with is the smaller of the transfer
     * constant and the remaining budget — pinned here through the seam the
     * closure composes its context from, so an edit that drops the parameter
     * (silently un-bounding the degraded path) reddens this instead of the
     * suite simply stopping to cover it.
     */
    public function testDefaultHttpRunnerDeclaresTheDeadlineParameter(): void
    {
        $runner = LastfmApi::defaultHttp();
        $params = (new \ReflectionFunction($runner))->getParameters();

        $this::assertCount(4, $params, 'the stream runner carries the wall-clock deadline');
        $this->assertSame('deadlineAt', $params[3]->getName());
        $this->assertTrue($params[3]->isOptional(), 'an unbounded call stays legal (CLI, host mirrors)');
        $this->assertNull($params[3]->getDefaultValue());

        // The dial the closure composes from honours the same clamp.
        $this->assertSame(
            LastfmApi::HTTP_TRANSFER_TIMEOUT_SECONDS,
            LastfmApi::defaultHttpContextOptions('', '')['http']['timeout'],
            'the unbounded timeout is the shared constant, not a stray literal',
        );
        $this->assertLessThan(
            LastfmApi::HTTP_TRANSFER_TIMEOUT_SECONDS,
            LastfmApi::defaultHttpContextOptions('', '', LastfmApi::monotonicSeconds() + 1.0)['http']['timeout'],
            'a one-second budget dials with a one-second timeout',
        );
    }
}
