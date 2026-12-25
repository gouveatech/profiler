<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Storage;

use GouveaTech\Profiler\Profile\Profile;

/** Keeps finished profiles. Implementations receive redacted data only and must bound what they keep. */
interface ProfileStoreInterface
{
    public function save(Profile $profile): void;

    /** Returns null for unknown, malformed or invalid ids; never throws for a lookup. */
    public function find(string $id): ?Profile;

    /**
     * @param bool $withDetails false returns {@see Profile::compacted()} copies without queries and events, so a
     *                          listing never holds many full profiles in memory at once
     * @return list<Profile> newest first
     */
    public function latest(int $limit = 50, bool $withDetails = true): array;
}
