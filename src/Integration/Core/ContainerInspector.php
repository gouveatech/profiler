<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Integration\Core;

use GouveaTech\Core\Container\Container;
use GouveaTech\Profiler\Redaction\Sanitizer;

/**
 * Container statistics from the public Core Container::inspect() contract: definition and alias counts, counts
 * by kind and lifetime, the frozen flag, active execution scopes and up to 100 service ids. Services are never
 * resolved and instances are never touched.
 *
 * @phpstan-import-type ContainerStats from \GouveaTech\Profiler\Profile\Profile
 */
final class ContainerInspector
{
    private const MAX_IDS = 100;

    public function __construct(private readonly Container $container)
    {
    }

    /** @return ContainerStats */
    public function inspect(Sanitizer $sanitizer): array
    {
        $definitions = 0;
        $aliases = 0;
        $kinds = [];
        $lifetimes = [];
        $ids = [];
        foreach ($this->container->inspect() as $id => $entry) {
            if ($entry['kind'] === 'alias') {
                ++$aliases;
            } else {
                ++$definitions;
                $kind = $sanitizer->text($entry['kind'], 32);
                $lifetime = $sanitizer->text($entry['lifetime'], 32);
                $kinds[$kind] = ($kinds[$kind] ?? 0) + 1;
                $lifetimes[$lifetime] = ($lifetimes[$lifetime] ?? 0) + 1;
            }
            if (count($ids) < self::MAX_IDS) {
                $ids[] = $sanitizer->text($id, 256);
            }
        }
        ksort($kinds);
        ksort($lifetimes);

        return [
            'definitions' => $definitions,
            'aliases' => $aliases,
            'by_kind' => $kinds,
            'by_lifetime' => $lifetimes,
            'frozen' => $this->container->isFrozen(),
            'active_scopes' => $this->container->activeScopeCount(),
            'ids' => $ids,
        ];
    }
}
