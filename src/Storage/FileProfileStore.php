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
 * - Reads are bounded by $maxBytes and a JSON complexity budget, then validated against the schema.
 * - A file lock serializes writers, and directory scans stop after a bounded number of entries.
 * - Existing POSIX storage directories must have no group or other permissions.
 */
final class FileProfileStore implements ProfileStoreInterface
{
    private const FILE_PATTERN = '/\A\d{20}-([a-f0-9]{32})\.json\z/';
    private const MAX_DIRECTORY_ENTRIES_MINIMUM = 64;
    private const MAX_JSON_STRUCTURE_TOKENS = 250_000;
    private const MAX_JSON_STRING_BYTES = 65_536;

    private readonly string $directory;

    public function __construct(string $directory, private readonly int $maxProfiles = 50, private readonly int $maxBytes = 1_048_576)
    {
        $absolute = str_starts_with($directory, '/')
            || preg_match('#\A[A-Za-z]:[\\\\/]#', $directory) === 1
            || str_starts_with($directory, '\\\\');
        if ($directory === '' || str_contains($directory, "\0") || strlen($directory) > 1024 || !$absolute
            || preg_match('#(?:\A|[\\\\/])\.\.(?:[\\\\/]|\z)#', $directory) === 1
            || preg_match('#\A[a-z][a-z0-9+.-]*://#i', $directory) === 1) {
            throw new ProfileStorageException('The profile directory path is invalid.');
        }
        if ($maxProfiles < 1 || $maxProfiles > 1000 || $maxBytes < 16_384 || $maxBytes > 16_777_216) {
            throw new ProfileStorageException('The profile store limits are outside their safe range.');
        }
        $trimmed = rtrim($directory, '\\/');
        if ($trimmed === '') {
            $trimmed = DIRECTORY_SEPARATOR;
        } elseif (preg_match('#\A[A-Za-z]:\z#', $trimmed) === 1 && preg_match('#\A[A-Za-z]:[\\\\/]\z#', $directory) === 1) {
            $trimmed .= DIRECTORY_SEPARATOR;
        }
        $this->directory = $trimmed;
    }

    public function save(Profile $profile): void
    {
        $this->ensureDirectory();
        $lockPath = $this->directory . DIRECTORY_SEPARATOR . '.profiler.lock';
        if (PHP_OS_FAMILY === 'Windows') {
            $lock = @fopen($lockPath, 'c+b');
        } else {
            $previousMask = umask(0077);
            try {
                $lock = @fopen($lockPath, 'c+b');
            } finally {
                umask($previousMask);
            }
        }
        if ($lock === false) {
            throw new ProfileStorageException('The profile store lock could not be opened.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new ProfileStorageException('The profile store lock could not be acquired.');
            }
            $this->saveLocked($profile);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function saveLocked(Profile $profile): void
    {
        $existingFiles = $this->files();
        if ($existingFiles === null) {
            throw new ProfileStorageException('The profile directory contains too many entries.');
        }
        $json = $this->encodeWithinLimit($profile);
        $micro = (int) floor(microtime(true) * 1_000_000);
        if ($existingFiles !== []) {
            $newestName = basename($existingFiles[array_key_last($existingFiles)]['path']);
            $micro = max($micro, (int) substr($newestName, 0, 20) + 1);
        }
        $name = sprintf('%020d-%s.json', $micro, $profile->id);
        $final = $this->directory . DIRECTORY_SEPARATOR . $name;
        while (file_exists($final) || is_link($final)) {
            ++$micro;
            $name = sprintf('%020d-%s.json', $micro, $profile->id);
            $final = $this->directory . DIRECTORY_SEPARATOR . $name;
        }
        $temporary = $final . '.tmp-' . bin2hex(random_bytes(6));
        if (PHP_OS_FAMILY === 'Windows') {
            $handle = @fopen($temporary, 'xb');
        } else {
            $previousMask = umask(0077);
            try {
                $handle = @fopen($temporary, 'xb');
            } finally {
                umask($previousMask);
            }
        }
        if ($handle === false) {
            throw new ProfileStorageException('The profile file could not be created.');
        }
        $written = 0;
        $flushed = false;
        $length = strlen($json);
        try {
            while ($written < $length) {
                $chunk = fwrite($handle, substr($json, $written, 65_536));
                if ($chunk === false || $chunk === 0) {
                    break;
                }
                $written += $chunk;
            }
            $flushed = $written === $length && fflush($handle);
        } finally {
            fclose($handle);
        }
        if ($written !== $length || !$flushed) {
            @unlink($temporary);
            throw new ProfileStorageException('The profile file could not be written and flushed completely.');
        }
        if (!@rename($temporary, $final)) {
            @unlink($temporary);
            throw new ProfileStorageException('The profile file could not be published.');
        }
        $remaining = [];
        foreach ($existingFiles as $existing) {
            if ($existing['id'] === $profile->id && $existing['path'] !== $final) {
                @unlink($existing['path']);
            } else {
                $remaining[] = $existing;
            }
        }
        $remaining[] = ['id' => $profile->id, 'path' => $final];
        usort($remaining, static fn (array $left, array $right): int => strcmp(basename($left['path']), basename($right['path'])));
        $excess = count($remaining) - $this->maxProfiles;
        for ($index = 0; $index < $excess; ++$index) {
            @unlink($remaining[$index]['path']);
        }
    }

    public function find(string $id): ?Profile
    {
        if (preg_match(Profile::ID_PATTERN, $id) !== 1) {
            return null;
        }
        foreach ($this->files() ?? [] as $file) {
            if ($file['id'] === $id) {
                return $this->read($file['path']);
            }
        }

        return null;
    }

    public function latest(int $limit = 50, bool $withDetails = true): array
    {
        $result = [];
        foreach (array_reverse($this->files() ?? []) as $file) {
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
        if ($this->containsSymbolicLink()) {
            throw new ProfileStorageException('The profile directory path must not traverse a symbolic link.');
        }
        if (is_dir($this->directory)) {
            if (!$this->hasPrivateDirectoryPermissions()) {
                throw new ProfileStorageException('The profile directory must be private to the current user.');
            }

            return;
        }
        if (file_exists($this->directory)) {
            throw new ProfileStorageException('The profile directory path is occupied by a file.');
        }
        if (!@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new ProfileStorageException('The profile directory could not be created.');
        }
        if (!$this->hasPrivateDirectoryPermissions()) {
            throw new ProfileStorageException('The profile directory must be private to the current user.');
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
        if (!self::jsonFitsReadBudget($json)) {
            return null;
        }
        try {
            return Profile::fromArray(json_decode($json, true, 16, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<array{id: string, path: string}>|null oldest first, or null when the directory is overfull */
    private function files(): ?array
    {
        if (!is_dir($this->directory) || $this->containsSymbolicLink() || !$this->hasPrivateDirectoryPermissions()) {
            return [];
        }
        $directory = @opendir($this->directory);
        if ($directory === false) {
            return [];
        }
        $files = [];
        $entries = 0;
        $maximumEntries = max(self::MAX_DIRECTORY_ENTRIES_MINIMUM, $this->maxProfiles * 4 + 32);
        try {
            while (($name = readdir($directory)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if (++$entries > $maximumEntries) {
                    return null;
                }
                if (preg_match(self::FILE_PATTERN, $name, $match) === 1) {
                    $files[$name] = ['id' => $match[1], 'path' => $this->directory . DIRECTORY_SEPARATOR . $name];
                }
            }
        } finally {
            closedir($directory);
        }
        ksort($files, SORT_STRING);

        return array_values($files);
    }

    private function containsSymbolicLink(): bool
    {
        $path = $this->directory;
        while (true) {
            if (is_link($path)) {
                return true;
            }
            $parent = dirname($path);
            if ($parent === $path) {
                return false;
            }
            $path = $parent;
        }
    }

    private function hasPrivateDirectoryPermissions(): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return true;
        }
        $permissions = @fileperms($this->directory);

        return $permissions !== false && ($permissions & 0077) === 0;
    }

    private static function jsonFitsReadBudget(string $json): bool
    {
        $length = strlen($json);
        $inString = false;
        $escaped = false;
        $stringBytes = 0;
        $structureTokens = 0;
        for ($index = 0; $index < $length; ++$index) {
            $char = $json[$index];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                    ++$stringBytes;
                } elseif ($char === '\\') {
                    $escaped = true;
                    ++$stringBytes;
                } elseif ($char === '"') {
                    $inString = false;
                } else {
                    ++$stringBytes;
                }
                if ($stringBytes > self::MAX_JSON_STRING_BYTES) {
                    return false;
                }
                continue;
            }
            if ($char === '"') {
                $inString = true;
                $stringBytes = 0;
                continue;
            }
            if (str_contains('{}[],:', $char) && ++$structureTokens > self::MAX_JSON_STRUCTURE_TOKENS) {
                return false;
            }
        }
        if ($inString || $escaped) {
            return false;
        }

        $memoryLimit = self::memoryLimitBytes();
        if ($memoryLimit === null) {
            return true;
        }
        $estimatedBytes = ($length * 2) + ($structureTokens * 160) + 4_194_304;

        return $estimatedBytes <= $memoryLimit - memory_get_usage(true);
    }

    private static function memoryLimitBytes(): ?int
    {
        $setting = ini_get('memory_limit');
        if (trim($setting) === '' || trim($setting) === '-1') {
            return null;
        }
        if (preg_match('/\A\s*(\d+)\s*([KMG]?)\s*\z/i', $setting, $match) !== 1) {
            return null;
        }
        $factor = match (strtoupper($match[2])) {
            'K' => 1024,
            'M' => 1_048_576,
            'G' => 1_073_741_824,
            default => 1,
        };
        $value = (int) $match[1];
        if ($value > intdiv(PHP_INT_MAX, $factor)) {
            return PHP_INT_MAX;
        }

        return $value * $factor;
    }

}
