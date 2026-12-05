<?php

/**
 * CLI::LastfmApiDefaultHttpTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\CLI\Plugins\Scrobbler\Lastfm;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;

/**
 * CLI-venue wire tests for the blocking default HTTP runner in
 * {@see LastfmApi} (phlix-lastfm-006 / S-lastfm-14).
 *
 * The runner is EXECUTED here against a scripted loopback socket server.
 * This is the runner's legal venue: workerman/http-client is a runtime
 * require now, so a spec-compliant install reaches the blocking leg only as
 * the documented degraded arm of the context gate (dispatch outside a
 * coroutine) or from CLI scripts and tests — never as "the production
 * default" the old dev-only manifest shape accidentally made it. The shape
 * promises (signature, static closure, strict-TLS context flags, async
 * parity) stay pinned in the Unit suite; what is verified HERE is wire
 * behavior only a real exchange can prove.
 *
 * Because the runner blocks its caller by contract, the dialing side runs in
 * a one-shot child process while the test process serves the socket: the two
 * halves of a synchronous HTTP exchange cannot share one thread — which is
 * precisely why this class of test belongs to the CLI venue.
 *
 * The fixture never leaves 127.0.0.1: no test in this suite reaches Last.fm
 * (or the internet at large).
 *
 * @package Phlix\Tests\CLI\Plugins\Scrobbler\Lastfm
 * @since 0.16.0
 */
#[CoversClass(\Phlix\Plugins\Scrobbler\Lastfm\LastfmApi::class)]
final class LastfmApiDefaultHttpTest extends TestCase
{
    /**
     * Executed happy path: a scripted 200 is returned with its status parsed
     * from the status line, its body intact, and its headers folded into the
     * associative shape the retry classifier reads.
     */
    public function testRunnerExecutesAgainstLocalhostAndReturnsScripted200(): void
    {
        $body = '{"status":"ok"}';
        $result = $this->exchangeWithScriptedResponse(
            "HTTP/1.1 200 OK\r\n"
            . "Content-Type: application/json\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n"
            . "Connection: close\r\n\r\n"
            . $body
        );

        $this->assertSame(200, $result['status']);
        $this->assertSame($body, $result['body']);
        $this->assertSame('application/json', $result['headers']['Content-Type']);
    }

    /**
     * The ignore_errors cure: Last.fm serves its JSON error envelope on 4xx
     * (a 403 carrying code 29 is the rate-limit/disabled anchor). Without
     * `ignore_errors` in the stream context, file_get_contents() reports the
     * >= 400 status as a failed read and returns false — the envelope body
     * collapses to the empty string and the classifier loses its verdict.
     * Pinned against a scripted 403-with-body: the status, the envelope, and
     * the Retry-After header all have to survive to the caller.
     */
    public function testRunnerReturnsTheErrorEnvelopeOn4xx(): void
    {
        $envelope = '{"error":29,"message":"Application request limit reached"}';
        $result = $this->exchangeWithScriptedResponse(
            "HTTP/1.1 403 Forbidden\r\n"
            . "Content-Type: application/json\r\n"
            . 'Retry-After: 7' . "\r\n"
            . 'Content-Length: ' . strlen($envelope) . "\r\n"
            . "Connection: close\r\n\r\n"
            . $envelope
        );

        $this->assertSame(403, $result['status']);
        $this->assertSame($envelope, $result['body'], 'the 4xx envelope must reach the decoder (ignore_errors)');

        $decoded = json_decode($result['body'], true);
        $this->assertIsArray($decoded);
        $this->assertSame(29, $decoded['error']);
        $this->assertSame('7', $result['headers']['Retry-After']);
    }

    /**
     * Transport failure shape: nothing listens on the dialed port, so the
     * runner reports the zero status the outcome classifier reads as a
     * transient transport drop (never a fabricated HTTP code, never a throw).
     */
    public function testRunnerReportsZeroStatusWhenConnectionIsRefused(): void
    {
        $url = $this->closedLoopbackUrl();
        $child = $this->startRunnerChild($url);
        $result = $this->collectRunnerChild($child);

        $this->assertSame(0, $result['status']);
        $this->assertSame('', $result['body']);
        $this->assertSame([], $result['headers']);
    }

    /**
     * Drive the production runner from a child process against a scripted
     * one-shot loopback server and return its normalized result shape.
     *
     * @param string $scriptedResponse Full raw HTTP response bytes to write.
     *
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function exchangeWithScriptedResponse(string $scriptedResponse): array
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($server, "loopback fixture could not bind: {$errstr}");

        $address = (string) stream_socket_get_name($server, false);
        $this->assertMatchesRegularExpression('/^127\.0\.0\.1:\d+$/', $address);

        $child = $this->startRunnerChild('http://' . $address . '/');
        try {
            $client = @stream_socket_accept($server, 10.0, $peer);
            $this->assertIsResource(
                $client,
                'the runner never reached the loopback fixture (fixture bug, not a cure failure)',
            );

            // Drain the request head so the child is parked awaiting a response.
            stream_set_timeout($client, 5);
            while (false !== ($line = fgets($client)) && $line !== "\r\n") {
                // Headers are irrelevant to the assertion; consume until blank.
            }

            fwrite($client, $scriptedResponse);
            fclose($client);
        } finally {
            fclose($server);
        }

        return $this->collectRunnerChild($child);
    }

    /**
     * A loopback URL whose port is guaranteed unlistened (bound, then
     * released) — the refused-connection fixture.
     */
    private function closedLoopbackUrl(): string
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($server, "loopback fixture could not bind: {$errstr}");
        $address = (string) stream_socket_get_name($server, false);
        fclose($server);

        return 'http://' . $address . '/';
    }

    /**
     * Launch the child process that executes the real runner. It starts
     * dialing immediately; the caller serves the listening socket.
     *
     * @return resource The stdout pipe of the child.
     */
    private function startRunnerChild(string $url)
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $script = 'require ' . $autoload . ';'
            . ' $result = (Phlix\Plugins\Scrobbler\Lastfm\LastfmApi::defaultHttp())(' . var_export($url, true) . ', "body=x", ['
            . "'Content-Type' => 'application/x-www-form-urlencoded']);"
            . ' echo json_encode($result);';

        $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>/dev/null';
        $child = popen($command, 'r');
        $this->assertIsResource($child, 'the runner child process could not start');

        return $child;
    }

    /**
     * @param resource $child
     *
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function collectRunnerChild($child): array
    {
        $stdout = '';
        stream_set_timeout($child, 15);
        while (!feof($child)) {
            $chunk = fread($child, 8192);
            if ($chunk === false) {
                break;
            }
            $stdout .= $chunk;
        }
        pclose($child);

        $this->assertNotSame('', $stdout, 'the runner child produced no result');
        /** @var array{status: int, body: string, headers: array<string, string>} $decoded */
        $decoded = json_decode($stdout, true);
        $this->assertIsArray($decoded, 'the runner child result was not JSON: ' . $stdout);

        return $decoded;
    }
}
