<?php

/**
 * LastfmConfig.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm;

/**
 * Typed wrapper over the plugin's persisted settings.
 *
 * The settings arrive exclusively via {@see LastfmPlugin::configure()} —
 * the host hydrates them from the DB `plugins.settings_json` column (the
 * manifest's `settings` key-set: `enabled`, `api_key`, `shared_secret`).
 * There is deliberately no config-file path: earlier revisions shipped a
 * bundled `config/lastfm.php` that no code ever loaded (the settings are
 * per-installation DB state, not files), and it was removed as a ghost
 * setup path.
 *
 * Centralises the read of the Last.fm settings slice so other classes do
 * not duplicate the `is_string()`/`is_bool()` ladder.
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm
 * @since 1.1.0
 */
final class LastfmConfig
{
    /**
     * @param string $apiKey       Last.fm API key.
     * @param string $sharedSecret Shared secret used for `api_sig`.
     * @param bool   $enabled      Whether the plugin is enabled.
     * @param bool   $cleanupOrphanState S-lastfm-004 opt-in: when true, an
     *        enable that finds durable playback-state rows left behind by a
     *        previous install DELETES them; the default false keeps them and
     *        only warns. The host's uninstall path drops no plugin tables,
     *        so a reinstall otherwise adopts stale rows whose `done`/
     *        `terminal` verdicts silently suppress new identical listens
     *        until the 24 h TTL sweep.
     */
    public function __construct(
        public readonly string $apiKey,
        public readonly string $sharedSecret,
        public readonly bool $enabled = false,
        public readonly bool $cleanupOrphanState = false,
    ) {
    }

    /**
     * Build a {@see LastfmConfig} from a raw config array.
     *
     * Values are parsed at this boundary into the declared types — strings
     * default to `''`, and `enabled` accepts a real bool or a canonical
     * boolean-ish scalar ('1', 'true', 'on', 'yes' and their false
     * counterparts, case-insensitively) via strict filter_var parsing. Any
     * other value (junk strings, arrays, null) parses to `false`: the old
     * loose `== true` comparison treated every non-empty string, arrays
     * included, as enabling, which the host's schema can persist.
     *
     * @param array<string, mixed> $config Raw settings slice as delivered by
     *                                     the host to
     *                                     `LastfmPlugin::configure()`.
     */
    public static function fromArray(array $config): self
    {
        return new self(
            apiKey: self::credential($config['api_key'] ?? null, LastfmApi::MAX_API_KEY_BYTES),
            sharedSecret: self::credential($config['shared_secret'] ?? null, LastfmApi::MAX_SHARED_SECRET_BYTES),
            enabled: self::parseEnabled($config['enabled'] ?? false),
            cleanupOrphanState: self::parseEnabled($config['cleanup_orphan_state'] ?? false),
        );
    }

    /**
     * A credential read from persisted settings, refused to `''` unless it
     * is a string within its byte ceiling (S-lastfm-025 / phlix-lastfm-039):
     * an overlong stored `api_key`/`shared_secret` cannot be a credential
     * the host ever meant to hand over, and empty is the existing
     * refuse-at-the-boundary shape every other bad value already takes —
     * `isUsable()` then reports false and the plugin stays off rather than
     * signing (and logging) with junk. The ceiling constant lives with the
     * client that consumes the values ({@see LastfmApi::MAX_API_KEY_BYTES}).
     */
    private static function credential(mixed $raw, int $maxBytes): string
    {
        if (!is_string($raw) || strlen($raw) > $maxBytes) {
            return '';
        }

        return $raw;
    }

    /**
     * Parse a raw boolean setting (`enabled`, `cleanup_orphan_state`) into
     * a bool without loose comparison.
     *
     * A bool passes through; scalars go through
     * {@see filter_var()} with FILTER_VALIDATE_BOOLEAN (so 'true'/'1'/'on'/'yes'
     * enable and 'false'/'0'/'off'/'no'/'' disable); anything else — arrays,
     * objects, null — is not a switch and parses to false.
     */
    private static function parseEnabled(mixed $raw): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }

        if (!is_scalar($raw)) {
            return false;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * True when the plugin is enabled and both api credentials are present.
     */
    public function isUsable(): bool
    {
        return $this->enabled && $this->apiKey !== '' && $this->sharedSecret !== '';
    }
}
