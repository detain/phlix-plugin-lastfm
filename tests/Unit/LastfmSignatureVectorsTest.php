<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Scrobbler\Lastfm;

use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Golden signature vectors for the Last.fm `api_sig` algorithm (S-lastfm-22).
 *
 * Purpose: pin the algorithm itself with externally-derived literals so the
 * plugin's private `signParams()` (phlix-lastfm-029 sealed it behind the
 * narrower `signatureInputForTests()` seam) and the host twin's public
 * `buildApiSig()` in phlix-server `src/Server/Integrations/Lastfm/LastfmApi.php`
 * are each tested against a shared anchor instead of against each other.
 * Before this file the two implementations could only vouch for one another:
 * a divergence that broke BOTH the same way (e.g. both folding `api_sig`
 * into the input, both forgetting the UTF-8 byte contract) stayed invisible,
 * and the worked-example test's MD5 assertion was vacuous (`md5(X) == md5(X)`).
 *
 * Golden provenance: every `sig` below is the lower-case hex MD5 of the
 * vector's pinned `input` string followed by the secret, computed with the
 * coreutils `md5sum` binary — NOT by either PHP implementation under test.
 * The `input` strings follow the documented Last.fm normalization verbatim:
 * drop `format`, `callback` and any pre-existing `api_sig`, sort the
 * remaining keys alphabetically (`ksort`), concatenate `key . value`.
 *
 * Adoption contract: this fixture is written so phlix-server can lift the
 * exact same VECTORS array verbatim later (owner/architect decision deferred
 * on whether the signer moves into phlix-shared or a cross-repo parity guard
 * lands — see the S-20-style enforcement arms below).
 *
 * Parity-skip posture (declared, phlix-lastfm-040): the host-twin arm below
 * reads the phlix-server checkout beside this repo and `markTestSkipped`s
 * when the twin file or class is absent — the normal state of plugin-only CI
 * (`.github/workflows/test.yml`). A plugin-only green run therefore does NOT
 * prove the host twin still agrees with these goldens: host-side signing
 * drift is convicted only by jobs running from the estate checkout. The skip
 * names its reason; it is never silent.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
#[CoversClass(LastfmApi::class)]
final class LastfmSignatureVectorsTest extends TestCase
{
    /**
     * Each vector: api_key, secret, params, the exact expected signature
     * input (secret-free), and the golden api_sig hex for that input+secret.
     */
    public const VECTORS = [
        // The Last.fm documentation worked example, as already exercised by
        // LastfmApiTest::testBuildApiSigMatchesLastfmWorkedExample — now with
        // a real external golden instead of a self-referential md5() check.
        'docs_worked_example' => [
            'api_key' => 'xxxxxxxxxx',
            'secret'  => 'mysecret',
            'params'  => [
                'method'  => 'auth.getSession',
                'api_key' => 'xxxxxxxxxx',
                'token'   => 'xxxxxxxxxxxxxxx',
            ],
            'input'   => 'api_keyxxxxxxxxxxmethodauth.getSessiontokenxxxxxxxxxxxxxxx',
            'sig'     => '2d0c71677e733871fe2435b259f3afa5',
        ],
        // `format` and `callback` never enter the input; other unknown keys do.
        'format_and_callback_dropped' => [
            'api_key' => 'k',
            'secret'  => 's',
            'params'  => [
                'method'   => 'm',
                'api_key'  => 'k',
                'format'   => 'json',
                'callback' => 'cb',
                'extra'    => 'e',
            ],
            'input'   => 'api_keykextraemethodm',
            'sig'     => 'f3e0ff46da758a3dfbfd83a652f6ef47',
        ],
        // Re-signing must be idempotent: a set that already carries a
        // (bogus) `api_sig` plus `format` folds down to the same input as
        // the plain worked example. This is the arm the server-side docblock
        // text once described incompletely while its code behaved correctly —
        // the exact drift this belt exists to catch in CODE on both hosts.
        'pre_existing_api_sig_replaced' => [
            'api_key' => 'xxxxxxxxxx',
            'secret'  => 'mysecret',
            'params'  => [
                'method'  => 'auth.getSession',
                'api_key' => 'xxxxxxxxxx',
                'token'   => 'xxxxxxxxxxxxxxx',
                'api_sig' => 'deadbeefdeadbeefdeadbeefdeadbeef',
                'format'  => 'json',
            ],
            'input'   => 'api_keyxxxxxxxxxxmethodauth.getSessiontokenxxxxxxxxxxxxxxx',
            'sig'     => '2d0c71677e733871fe2435b259f3afa5',
        ],
        // Scrobble wire shape with album + timestamp; mirrors the literal
        // pinned by LastfmApiTest::testScrobbleIncludesSortedSignatureAndTimestamp.
        'scrobble_wire_shape' => [
            'api_key' => 'K',
            'secret'  => 'S',
            'params'  => [
                'method'    => 'track.scrobble',
                'api_key'   => 'K',
                'sk'        => 'SK',
                'artist'    => 'Artist',
                'album'     => 'Album',
                'timestamp' => '1700000000',
                'track'     => 'Song',
            ],
            'input'   => 'albumAlbumapi_keyKartistArtistmethodtrack.scrobbleskSKtimestamp1700000000trackSong',
            'sig'     => 'a14f4d05877d6289e092f16f74c90049',
        ],
        // The UTF-8 byte contract: MD5 runs over the raw UTF-8 bytes of
        // non-ASCII values, so a host that transcodes or escapes first
        // diverges here while every ASCII vector still passes.
        'utf8_values' => [
            'api_key' => 'xxxxxxxxxx',
            'secret'  => 'mysecret',
            'params'  => [
                'method'    => 'track.scrobble',
                'api_key'   => 'xxxxxxxxxx',
                'sk'        => 'sk123',
                'artist'    => 'Björk',
                'track'     => '山田太郎',
                'timestamp' => '1700000000',
            ],
            'input'   => 'api_keyxxxxxxxxxxartistBjörkmethodtrack.scrobblesksk123timestamp1700000000track山田太郎',
            'sig'     => '2c65d93caa6bf0b94645f1da2bef9a08',
        ],
    ];

    public function testGoldenVectorsAreReproducibleFromTheSpecAlone(): void
    {
        foreach (self::VECTORS as $name => $vector) {
            // Independent re-statement of the documented Last.fm algorithm,
            // written here rather than calling either implementation: the
            // golden literals must survive even if BOTH PHP signers rot.
            $filtered = $vector['params'];
            unset($filtered['format'], $filtered['callback'], $filtered['api_sig']);
            ksort($filtered);

            $input = '';
            foreach ($filtered as $key => $value) {
                $input .= $key . $value;
            }

            self::assertSame(
                $vector['input'],
                $input,
                "vector '{$name}': pinned input must equal the ksort-concat of its params"
            );
            self::assertSame(
                $vector['sig'],
                md5($input . $vector['secret']),
                "vector '{$name}': golden api_sig must equal md5(input . secret)"
            );
        }
    }

    public function testPluginSigningSeamAgreesWithEveryGoldenVector(): void
    {
        foreach (self::VECTORS as $name => $vector) {
            $api = new LastfmApi($vector['api_key'], $vector['secret']);

            self::assertSame(
                $vector['input'],
                $api->signatureInputForTests($vector['params']),
                "vector '{$name}': plugin normalization must produce the pinned input"
            );
            // md5(seam . secret) is exactly what the private signParams()
            // returns (phlix-lastfm-029); the seam keeps the secret private.
            self::assertSame(
                $vector['sig'],
                md5($api->signatureInputForTests($vector['params']) . $vector['secret']),
                "vector '{$name}': plugin signature must equal the golden api_sig"
            );
        }
    }

    public function testHostTwinBuildApiSigAgreesWithEveryGoldenVector(): void
    {
        // S-20-style cross-repo read with the skip-on-CI idiom: inside the
        // estate checkout this pins the phlix-server twin against the same
        // goldens; on a plugin-only CI checkout the twin file is absent and
        // the arm honestly skips instead of failing.
        $twin = dirname(__DIR__, 3) . '/phlix-server/src/Server/Integrations/Lastfm/LastfmApi.php';
        if (!is_file($twin)) {
            $this->markTestSkipped('host twin absent — plugin-only CI checkout');
        }

        require_once $twin;
        $twinClass = 'Phlix\\Server\\Integrations\\Lastfm\\LastfmApi';
        if (!class_exists($twinClass)) {
            $this->markTestSkipped("host twin class {$twinClass} absent — skipped instead of failing");
        }

        foreach (self::VECTORS as $name => $vector) {
            $twinApi = new $twinClass($vector['api_key'], $vector['secret']);

            self::assertSame(
                $vector['sig'],
                $twinApi->buildApiSig($vector['params']),
                "vector '{$name}': host twin buildApiSig() must equal the golden api_sig"
            );
        }
    }
}
