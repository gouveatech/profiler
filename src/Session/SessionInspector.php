<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Session;

use Closure;
use GouveaTech\Profiler\Redaction\Sanitizer;

/**
 * Reports what a session contains without reading it: whether it is active, how many keys it has and their
 * names. Values and the session id are never read. Sensitive key names (token, csrf, password, ...) and
 * token-like names are masked.
 *
 * @phpstan-import-type SessionInfo from \GouveaTech\Profiler\Profile\Profile
 */
final class SessionInspector
{
    /** @param Closure(): array{active: bool, keys: iterable<mixed>} $source */
    private function __construct(private readonly Closure $source)
    {
    }

    /** Native PHP sessions: reads session_status() and the keys of $_SESSION when a session is active. */
    public static function native(): self
    {
        return new self(static function (): array {
            $active = session_status() === PHP_SESSION_ACTIVE;
            $keys = [];
            if ($active && isset($_SESSION)) {
                $keys = array_keys($_SESSION);
            }

            return ['active' => $active, 'keys' => $keys];
        });
    }

    /**
     * Any other session store: the callback returns the key names of the current session, or null when there is
     * no session. Never return values.
     *
     * @param Closure(): (iterable<mixed>|null) $keys
     */
    public static function fromKeys(Closure $keys): self
    {
        return new self(static function () use ($keys): array {
            $names = $keys();

            return ['active' => $names !== null, 'keys' => $names ?? []];
        });
    }

    /** @return SessionInfo */
    public function inspect(Sanitizer $sanitizer): array
    {
        $state = ($this->source)();
        $count = 0;
        $names = [];
        foreach ($state['keys'] as $key) {
            ++$count;
            if ($count <= 100) {
                $names[] = $key;
            }
        }

        return ['active' => $state['active'], 'count' => $count, 'keys' => $sanitizer->keys($names, 100)];
    }
}
