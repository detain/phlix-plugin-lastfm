<?php

/**
 * Legacy blocking stream-runner arm for {@see LastfmApi::defaultHttp()} —
 * the PHP < 8.5 platform arm.
 *
 * PHP 8.5 deprecated the predefined locally scoped `$http_response_header`
 * variable in favour of `http_get_last_response_headers()`, and the notice
 * is emitted at COMPILE time: merely including a file whose code reads the
 * literal name fires it on 8.5, even from a branch that never executes
 * (measured on 8.5.14). That is why this arm is its own file:
 * `LastfmApi::defaultHttp()` requires it only when
 * `http_get_last_response_headers()` is absent (PHP 8.3/8.4), so on 8.5
 * this file is never loaded and never compiled.
 *
 * The wire contract is NOT duplicated here: the context is dialed through
 * `LastfmApi::streamContextFor()` and the {status, body, headers} verdict
 * assembled through `LastfmApi::streamResponseResult()`, exactly as the
 * modern arm does. This file's only platform-specific job is harvesting
 * the raw header lines from the locally scoped variable.
 *
 * @return callable(string $url, string $body, array<string, string> $headers, ?float $deadlineAt): array{status: int, body: string, headers: array<string, string>}
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 *
 * @since 1.3.0
 */

declare(strict_types=1);

use Phlix\Plugins\Scrobbler\Lastfm\LastfmApi;

return static function (string $url, string $body, array $headers, ?float $deadlineAt = null): array {
    $response = @file_get_contents($url, false, LastfmApi::streamContextFor($headers, $body, $deadlineAt));
    /** @var list<string> $rawHeaders */
    $rawHeaders = isset($http_response_header[0]) ? $http_response_header : [];

    return LastfmApi::streamResponseResult($response, $rawHeaders);
};
