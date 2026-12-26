<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Redaction;

use GouveaTech\Logging\Redaction\Redactor;

/**
 * Turns request, SQL and diagnostic text into values that are safe to store and display.
 *
 * - SQL keeps its structure and placeholders. String, numeric, dollar-quoted and comment contents become "?".
 *   Bound parameter values are never received.
 * - Paths keep their shape. Segments that look like opaque tokens become "{redacted}".
 * - Keys (query, session) are kept as names only. Sensitive names become "[REDACTED]".
 * - Paths, keys and free text also pass through the Logging {@see Redactor} patterns. Every result is bounded.
 */
final class Sanitizer
{
    public const MASK = '?';
    public const SEGMENT_MASK = '{redacted}';
    public const MAX_SQL_BYTES = 4096;
    public const MAX_TEXT_BYTES = 1024;
    private const MAX_KEY_CANDIDATES = 10_000;

    private readonly Redactor $redactor;

    public function __construct(?Redactor $redactor = null)
    {
        $this->redactor = ($redactor ?? Redactor::default())->withLimits(maxStringBytes: self::MAX_SQL_BYTES);
    }

    public function sql(#[\SensitiveParameter] string $sql): string
    {
        $length = strlen($sql);
        if ($length > self::MAX_SQL_BYTES) {
            return '/* query omitted */';
        }
        $out = '';
        $i = 0;
        while ($i < $length) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if ($char === '\'') {
                $i = self::skipQuoted($sql, $i, '\'');
                $out .= self::MASK;
                continue;
            }
            if ($char === '"') {
                $end = self::skipQuoted($sql, $i, '"');
                $inner = substr($sql, $i + 1, max(0, $end - $i - 2));
                $out .= preg_match('/\A[A-Za-z_][A-Za-z0-9_$]{0,63}\z/', $inner) === 1 ? '"' . $inner . '"' : self::MASK;
                $i = $end;
                continue;
            }
            if ($char === '`') {
                $end = self::skipQuoted($sql, $i, '`');
                $inner = substr($sql, $i + 1, max(0, $end - $i - 2));
                $out .= preg_match('/\A[A-Za-z0-9_$]{1,64}\z/', $inner) === 1 ? '`' . $inner . '`' : self::MASK;
                $i = $end;
                continue;
            }
            if ($char === '-' && $next === '-') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;
                $out .= '/* ? */';
                continue;
            }
            if ($char === '#') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;
                $out .= '/* ? */';
                continue;
            }
            if ($char === '/' && $next === '*') {
                $i = self::skipBlockComment($sql, $i);
                $out .= '/* ? */';
                continue;
            }
            if ($char === '$' && preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]{0,31})?\$/', $sql, $match, 0, $i) === 1) {
                $tag = $match[0];
                $end = strpos($sql, $tag, $i + strlen($tag));
                $i = $end === false ? $length : $end + strlen($tag);
                $out .= self::MASK;
                continue;
            }
            if (ctype_digit($char) && ($i === 0 || preg_match('/[A-Za-z0-9_$.:]/', $sql[$i - 1]) !== 1)) {
                preg_match('/\G(?:0x[0-9A-Fa-f]+|\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)/', $sql, $match, 0, $i);
                $i += max(1, strlen($match[0] ?? ''));
                $out .= self::MASK;
                continue;
            }
            $out .= $char;
            ++$i;
        }
        $collapsed = trim((string) preg_replace('/\s+/', ' ', $out));

        // Literals, numbers, comments and quoted values are already masked structurally. The free-text patterns
        // of the Redactor are not applied here: they would replace placeholders such as "password = ?".
        return self::limit($collapsed, self::MAX_SQL_BYTES);
    }

    public function path(#[\SensitiveParameter] string $path): string
    {
        if ($path === '') {
            return '/';
        }
        if (strlen($path) > self::MAX_TEXT_BYTES) {
            return '[path omitted]';
        }
        $segments = explode('/', $path);
        foreach ($segments as $index => $segment) {
            if (self::looksLikeToken(rawurldecode($segment))) {
                $segments[$index] = self::SEGMENT_MASK;
            }
        }

        return $this->text(implode('/', $segments));
    }

    /** A bounded, pattern-redacted single line of text. */
    public function text(#[\SensitiveParameter] string $text, int $limit = self::MAX_TEXT_BYTES): string
    {
        $limit = max(0, $limit);
        if (strlen($text) > $limit) {
            return '[text omitted]';
        }
        $line = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);

        return $this->redactor->redactText($line);
    }

    /** Keeps only the media type; untrusted parameters can contain credentials or boundary data. */
    public function contentType(#[\SensitiveParameter] string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (strlen($value) > 256) {
            return 'unknown';
        }
        $separator = strpos($value, ';');
        if ($separator !== false) {
            $value = substr($value, 0, $separator);
        }
        $mediaType = strtolower(trim($value));

        return preg_match('~\A[a-z0-9][a-z0-9.+-]*/[a-z0-9][a-z0-9.+-]*\z~', $mediaType) === 1 ? $mediaType : 'unknown';
    }

    /**
     * Key names only. Values are never accepted. Sensitive or unusual names are masked.
     *
     * @param iterable<mixed> $keys
     * @return list<string>
     */
    public function keys(iterable $keys, int $limit = 100): array
    {
        $result = [];
        $candidates = 0;
        foreach ($keys as $key) {
            if (++$candidates > self::MAX_KEY_CANDIDATES) {
                $result[] = '[more keys truncated]';
                break;
            }
            if (count($result) >= $limit) {
                $result[] = '[more keys truncated]';
                break;
            }
            if (!is_string($key) && !is_int($key)) {
                continue;
            }
            $name = (string) $key;
            $result[] = strlen($name) > 128 || $this->redactor->isSensitiveKey($name) || self::looksLikeToken($name)
                ? '[REDACTED]'
                : $this->text($name, 128);
        }

        return $result;
    }

    public function isSensitiveKey(string $key): bool
    {
        return strlen($key) > 128 || $this->redactor->isSensitiveKey($key);
    }

    /** Opaque values such as reset tokens, API keys and session ids: long, unspaced, mixed letters and digits. */
    public static function looksLikeToken(string $value): bool
    {
        if (strlen($value) < 20 || preg_match('/\A[A-Za-z0-9_\-.~+=]+\z/', $value) !== 1) {
            return false;
        }

        return preg_match('/\d/', $value) === 1 && preg_match('/[A-Za-z]/', $value) === 1;
    }

    private static function skipQuoted(string $sql, int $start, string $quote): int
    {
        $length = strlen($sql);
        $i = $start + 1;
        while ($i < $length) {
            if ($sql[$i] === '\\' && $quote !== '`') {
                $i += 2;
                continue;
            }
            if ($sql[$i] === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    $i += 2;
                    continue;
                }

                return $i + 1;
            }
            ++$i;
        }

        return $length;
    }

    private static function skipBlockComment(string $sql, int $start): int
    {
        $length = strlen($sql);
        $depth = 1;
        for ($index = $start + 2; $index < $length - 1; ++$index) {
            if ($sql[$index] === '/' && $sql[$index + 1] === '*') {
                ++$depth;
                ++$index;
                continue;
            }
            if ($sql[$index] === '*' && $sql[$index + 1] === '/') {
                --$depth;
                if ($depth === 0) {
                    return $index + 2;
                }
                ++$index;
            }
        }

        return $length;
    }

    private static function limit(string $text, int $limit): string
    {
        if (strlen($text) <= $limit) {
            return $text;
        }
        $cut = function_exists('mb_strcut') ? mb_strcut($text, 0, $limit, 'UTF-8') : substr($text, 0, $limit);

        return $cut . '…';
    }
}
