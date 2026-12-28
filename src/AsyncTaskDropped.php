<?php

/**
 * AsyncTaskDropped.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Scrobbler\Lastfm;

/**
 * The settle signal for a deferred submission its generation token dropped
 * before the request was ever made ({@see AsyncGeneration}).
 *
 * It is a `Throwable` because the completion contract is
 * `callable(?\Throwable, ?LastfmOutcome): void` and a drop is precisely "no
 * outcome" — but it carries its own type so the handlers can tell a
 * deliberate drop apart from a transport failure. That distinction is the
 * whole point: the transient arm credits the circuit breaker, warns, and
 * re-queues, all of which are wrong for a submission the plugin itself
 * invalidated on purpose. The law it rides is the one
 * {@see LastfmPlugin::buildDeferredDispatch()} already states for a declined
 * spawn — declining to schedule is not a transport failure and earns no
 * breaker credit.
 *
 * The message names only the leg and the reason, never a session key or
 * track title, so it is safe to hand to
 * {@see LogSafety::boundedMessage()} from a log line.
 *
 * @package Phlix\Plugins\Scrobbler\Lastfm
 * @since 1.3.0
 */
final class AsyncTaskDropped extends \RuntimeException
{
    public function __construct(string $method, string $reason = 'generation superseded')
    {
        parent::__construct(sprintf(
            'Last.fm deferred %s submission dropped before dispatch: %s',
            $method,
            $reason,
        ));
    }
}
