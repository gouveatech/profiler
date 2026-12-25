<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Storage;

use GouveaTech\Profiler\Profile\Profile;
use InvalidArgumentException;

/** Bounded in-process store, for tests and long-running workers that do not want files. */
final class InMemoryProfileStore implements ProfileStoreInterface
{
    /** @var array<string, Profile> */
    private array $profiles = [];

    public function __construct(private readonly int $maxProfiles = 50)
    {
        if ($maxProfiles < 1 || $maxProfiles > 1000) {
            throw new InvalidArgumentException('maxProfiles must be between 1 and 1000.');
        }
    }

    public function save(Profile $profile): void
    {
        unset($this->profiles[$profile->id]);
        $this->profiles[$profile->id] = $profile;
        while (count($this->profiles) > $this->maxProfiles) {
            unset($this->profiles[array_key_first($this->profiles)]);
        }
    }

    public function find(string $id): ?Profile
    {
        return preg_match(Profile::ID_PATTERN, $id) === 1 ? ($this->profiles[$id] ?? null) : null;
    }

    public function latest(int $limit = 50, bool $withDetails = true): array
    {
        $profiles = array_slice(array_reverse(array_values($this->profiles)), 0, max(0, $limit));

        return $withDetails ? $profiles : array_map(static fn (Profile $profile): Profile => $profile->compacted(0, 0), $profiles);
    }
}
