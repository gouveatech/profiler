<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Storage;

use GouveaTech\Profiler\Exception\ProfileStorageException;
use GouveaTech\Profiler\Profile\Profile;
use JsonException;
use Throwable;

/**
 * Stores each profile as one JSON file in a private directory.
 *
 * - The directory is created on the first write only (mode 0700 where the platform honours it).
 * - Files are written to a temporary name and renamed, so readers never see a partial profile.
 * - File names are "<sortable timestamp>-<id>.json"; ids are validated hex, so a lookup cannot leave the
 *   directory.
 * - Only the newest $maxProfiles files are kept and no file is larger than $maxBytes.
 * - Reads are bounded by $maxBytes and validated against the schema; anything else is ignored.
 */
final class FileProfileStore implements ProfileStoreInterface
{
    private const FILE_PATTERN = '/\A\d{20}-([a-f0-9]{32})\.json\z/';

    private readonly string $directory;

    public function __construct(string $directory, private readonly int $maxProfiles = 50, private readonly int $maxBytes = 1_048_576)
    {
        if ($directory === '' || str_contains($directory, "\0")) {
            throw new ProfileStorageException('The profile directory path is invalid.');
        }
        if ($maxProfiles < 1 || $maxProfiles > 1000 || $maxBytes < 16_384 || $maxBytes > 16_777_216) {
            throw new ProfileStorageException('The profile store limits are outside their safe range.');
        }
        $this->directory = rtrim($directory, '\\/');
    }

    public function save(Profile $profile): void
    {
        $this->ensureDirectory();
        $json = $this->encodeWithinLimit($profile);
        $micro = (int) floor(microtime(true) * 1_000_000);
        $name = sprintf('%020d-%s.json', $micro, $profile->id);
        $final = $this->directory . DIRECTORY_SEPARATOR . $name;
        $temporary = $final . '.tmp-' . bin2hex(random_bytes(6));
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            throw new ProfileStorageException('The profile file could not be created.');
        }
        try {
            $written = fwrite($handle, $json);
            fflush($handle);
        } finally {
            fclose($handle);
        }
        if ($written !== strlen($json)) {
            @unlink($temporary);
            throw new ProfileStorageException('The profile file could not be written completely.');
        }
        foreach ($this->files() as $existing) {
            if ($existing['id'] === $profile->id) {
                @unlink($existing['path']);
            }
        }
        if (!@rename($temporary, $final)) {
            @unlink($temporary);
            throw new ProfileStorageException('The profile file could not be published.');
        }
        $this->prune();
    }

    public function find(string $id): ?Profile
    {
        if (preg_match(Profile::ID_PATTERN, $id) !== 1) {
            return null;
        }
        foreach ($this->files() as $file) {
            if ($file['id'] === $id) {
                return $this->read($file['path']);
            }
        }

        return null;
    }

    public function latest(int $limit = 50, bool $withDetails = true): array
    {
        $result = [];
        foreach (array_reverse($this->files()) as $file) {
            if (count($result) >= $limit) {
                break;
            }
            $profile = $this->read($file['path']);
            if ($profile !== null) {
                $result[] = $withDetails ? $profile : $profile->compacted(0, 0);
            }
        }

        return $result;
    }

    private function ensureDirectory(): void
    {
        if (is_link($this->directory)) {
            throw new ProfileStorageException('The profile directory must not be a symbolic link.');
        }
        if (is_dir($this->directory)) {
            return;
        }
        if (file_exists($this->directory)) {
            throw new ProfileStorageException('The profile directory path is occupied by a file.');
        }
        if (!@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new ProfileStorageException('The profile directory could not be created.');
        }
    }

    private function encodeWithinLimit(Profile $profile): string
    {
        $keepQueries = count($profile->queries);
        $keepEvents = count($profile->events);
        $candidate = $profile;
        for ($attempt = 0; $attempt < 12; ++$attempt) {
            try {
                $json = json_encode(
                    $candidate->toArray(),
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE,
                );
            } catch (JsonException) {
                throw new ProfileStorageException('The profile could not be encoded.');
            }
            if (strlen($json) <= $this->maxBytes) {
                return $json;
            }
            $keepQueries = intdiv($keepQueries, 2);
            $keepEvents = intdiv($keepEvents, 2);
            $candidate = $profile->compacted($keepQueries, $keepEvents);
        }

        throw new ProfileStorageException('The profile does not fit the configured size limit.');
    }

    private function read(string $path): ?Profile
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $size = @filesize($path);
        if ($size === false || $size > $this->maxBytes) {
            return null;
        }
        $json = @file_get_contents($path, false, null, 0, $this->maxBytes);
        if (!is_string($json)) {
            return null;
        }
        try {
            return Profile::fromArray(json_decode($json, true, 16, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<array{id: string, path: string}> oldest first */
    private function files(): array
    {
        if (!is_dir($this->directory) || is_link($this->directory)) {
            return [];
        }
        $names = @scandir($this->directory);
        if ($names === false) {
            return [];
        }
        $files = [];
        foreach ($names as $name) {
            if (preg_match(self::FILE_PATTERN, $name, $match) === 1) {
                $files[$name] = ['id' => $match[1], 'path' => $this->directory . DIRECTORY_SEPARATOR . $name];
            }
        }
        ksort($files, SORT_STRING);

        return array_values($files);
    }

    private function prune(): void
    {
        $files = $this->files();
        $excess = count($files) - $this->maxProfiles;
        for ($index = 0; $index < $excess; ++$index) {
            @unlink($files[$index]['path']);
        }
    }
}
