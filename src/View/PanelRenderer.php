<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\View;

use GouveaTech\Profiler\Profile\Profile;
use RuntimeException;

/**
 * Renders the profiler pages and toolbar as plain HTML: no JavaScript, no inline style, every value escaped.
 * The pages work under "script-src 'none'" and only load the stylesheet served by {@see \GouveaTech\Profiler\Http\ProfilerEndpoint}.
 */
final class PanelRenderer
{
    public function __construct(private readonly string $routePrefix = '/_profiler')
    {
    }

    public function stylesheet(): string
    {
        $css = file_get_contents(dirname(__DIR__, 2) . '/resources/profiler.css');
        if (!is_string($css)) {
            throw new RuntimeException('The profiler stylesheet could not be read.');
        }

        return $css;
    }

    /** Compact bar appended to HTML responses. It only links to the profile page. */
    public function toolbar(Profile $profile): string
    {
        $queries = $profile->queriesTotal . ' ' . ($profile->queriesTotal === 1 ? 'query' : 'queries');
        $repeated = $profile->repeatedQueries === [] ? '' : ' · ' . count($profile->repeatedQueries) . ' repeated';

        return '<link rel="stylesheet" href="' . self::e($this->routePrefix . '/profiler.css') . '">'
            . '<aside class="gt-profiler-bar" aria-label="Profiler" lang="en">'
            . '<span class="gt-profiler-bar__item"><strong>' . self::e((string) $profile->status) . '</strong> ' . self::e($profile->method) . '</span>'
            . '<span class="gt-profiler-bar__item">' . self::e(self::ms($profile->totalMs ?? $profile->appMs)) . '</span>'
            . '<span class="gt-profiler-bar__item">' . self::e($queries . $repeated) . '</span>'
            . '<span class="gt-profiler-bar__item">' . self::e($profile->eventsTotal . ' ' . ($profile->eventsTotal === 1 ? 'event' : 'events')) . '</span>'
            . '<span class="gt-profiler-bar__item">' . self::e(self::bytes($profile->peakMemoryBytes)) . '</span>'
            . '<a class="gt-profiler-bar__link" href="' . self::e($this->routePrefix . '/' . $profile->id) . '">Profile details</a>'
            . '</aside>';
    }

    /** @param list<Profile> $profiles */
    public function index(array $profiles): string
    {
        if ($profiles === []) {
            $content = '<p class="gt-prof-empty">No profiles yet. Load a page of the application from an allowed address.</p>';
        } else {
            $rows = '';
            foreach ($profiles as $profile) {
                $rows .= '<tr><td><a href="' . self::e($this->routePrefix . '/' . $profile->id) . '">' . self::e($profile->method . ' ' . $profile->path) . '</a></td>'
                    . '<td class="gt-prof-num">' . self::e((string) $profile->status) . '</td>'
                    . '<td class="gt-prof-num">' . self::e(self::ms($profile->totalMs ?? $profile->appMs)) . '</td>'
                    . '<td class="gt-prof-num">' . self::e((string) $profile->queriesTotal) . '</td>'
                    . '<td><time datetime="' . self::e($profile->createdAt) . '">' . self::e($profile->createdAt) . '</time></td></tr>';
            }
            $content = $this->table('Latest profiles', ['Request', 'Status', 'Time', 'Queries', 'Recorded (UTC)'], $rows);
        }

        return $this->page('Profiler', '<h1>Profiler</h1><p class="gt-prof-lead">Local diagnostics. Values are redacted before they are stored.</p>' . $content);
    }

    public function notFound(): string
    {
        return $this->page('Profile not found', '<h1>Profile not found</h1><p><a href="' . self::e($this->routePrefix) . '">Back to the latest profiles</a></p>');
    }

    public function detail(Profile $profile): string
    {
        $summary = '<dl class="gt-prof-cards">'
            . self::card('Status', (string) $profile->status)
            . self::card('Total', $profile->totalMs === null ? 'unknown' : self::ms($profile->totalMs))
            . self::card('Boot', $profile->bootMs === null ? 'unknown' : self::ms($profile->bootMs))
            . self::card('Application', self::ms($profile->appMs))
            . self::card('SQL', $profile->queriesTotal . ' / ' . self::ms($profile->queriesMs))
            . self::card('Events', (string) $profile->eventsTotal)
            . self::card('Peak memory', self::bytes($profile->peakMemoryBytes))
            . '</dl>';

        $request = '<section aria-labelledby="gt-prof-request"><h2 id="gt-prof-request">Request</h2><dl class="gt-prof-list">'
            . self::item('Method', $profile->method)
            . self::item('Path', $profile->path)
            . self::item('Query keys', $profile->queryKeys === [] ? 'none' : implode(', ', $profile->queryKeys))
            . self::item('Content type', $profile->contentType === '' ? 'none' : $profile->contentType)
            . self::item('Recorded (UTC)', $profile->createdAt)
            . '</dl></section>';

        $route = '<section aria-labelledby="gt-prof-route"><h2 id="gt-prof-route">Route</h2>';
        $route .= $profile->routeMatched
            ? '<dl class="gt-prof-list">' . self::item('Name', $profile->routeName ?? 'unnamed')
                . self::item('Parameters', $profile->routeParameters === [] ? 'none' : implode(', ', $profile->routeParameters)) . '</dl>'
            : '<p>No matched route was reported. Add RouteInfoMiddleware to the router group to record it.</p>';
        if ($profile->routes !== []) {
            $rows = '';
            foreach ($profile->routes as $row) {
                $rows .= '<tr><td>' . self::e($row['method']) . '</td><td><code>' . self::e($row['path']) . '</code></td><td>' . self::e($row['name'] ?? '') . '</td></tr>';
            }
            $route .= $this->table('Registered routes (' . $profile->routesTotal . ')', ['Method', 'Pattern', 'Name'], $rows);
        }
        $route .= '</section>';

        $sql = '<section aria-labelledby="gt-prof-sql"><h2 id="gt-prof-sql">SQL</h2>';
        if ($profile->queriesTotal === 0) {
            $sql .= '<p>No SQL statements were recorded.</p>';
        } else {
            if ($profile->repeatedQueries !== []) {
                $rows = '';
                foreach ($profile->repeatedQueries as $row) {
                    $rows .= '<tr><td><code>' . self::e($row['sql']) . '</code></td><td class="gt-prof-num">' . self::e((string) $row['count']) . '</td><td class="gt-prof-num">' . self::e(self::ms($row['ms'])) . '</td></tr>';
                }
                $sql .= '<p class="gt-prof-warning">Repeated statements can indicate an N+1 pattern.</p>'
                    . $this->table('Repeated statements', ['Statement', 'Count', 'Time'], $rows);
            }
            $rows = '';
            foreach ($profile->queries as $index => $row) {
                $rows .= '<tr><td class="gt-prof-num">' . self::e((string) ($index + 1)) . '</td><td><code>' . self::e($row['sql']) . '</code></td><td class="gt-prof-num">' . self::e(self::ms($row['ms'])) . '</td>'
                    . '<td class="gt-prof-num">' . self::e((string) $row['parameters']) . '</td><td>' . self::e($row['error'] ?? '') . '</td></tr>';
            }
            $caption = 'Statements (' . count($profile->queries) . ' of ' . $profile->queriesTotal . ')';
            $sql .= $this->table($caption, ['#', 'Statement (values masked)', 'Time', 'Bound', 'Error'], $rows);
        }
        $sql .= '</section>';

        $events = '<section aria-labelledby="gt-prof-events"><h2 id="gt-prof-events">Events</h2>';
        if ($profile->eventsTotal === 0) {
            $events .= '<p>No events were recorded.</p>';
        } else {
            $rows = '';
            foreach ($profile->events as $row) {
                $rows .= '<tr><td><code>' . self::e($row['event']) . '</code></td><td class="gt-prof-num">' . self::e(self::ms($row['ms'])) . '</td></tr>';
            }
            $events .= $this->table('Events (' . count($profile->events) . ' of ' . $profile->eventsTotal . ')', ['Event', 'Dispatch time'], $rows);
        }
        $events .= '</section>';

        $container = '<section aria-labelledby="gt-prof-container"><h2 id="gt-prof-container">Container</h2>';
        if ($profile->container === null) {
            $container .= '<p>No container was attached to the profiler.</p>';
        } else {
            $stats = $profile->container;
            $container .= '<dl class="gt-prof-list">'
                . self::item('Definitions', (string) $stats['definitions'])
                . self::item('Aliases', (string) $stats['aliases'])
                . self::item('By kind', self::counts($stats['by_kind']))
                . self::item('By lifetime', self::counts($stats['by_lifetime']))
                . self::item('Frozen', $stats['frozen'] ? 'yes' : 'no')
                . self::item('Active scopes', (string) $stats['active_scopes'])
                . '</dl>';
            if ($stats['ids'] !== []) {
                $container .= '<details><summary>Service ids (' . count($stats['ids']) . ')</summary><ul class="gt-prof-ids">';
                foreach ($stats['ids'] as $id) {
                    $container .= '<li><code>' . self::e($id) . '</code></li>';
                }
                $container .= '</ul></details>';
            }
        }
        $container .= '</section>';

        $session = '<section aria-labelledby="gt-prof-session"><h2 id="gt-prof-session">Session</h2>';
        $session .= $profile->session === null
            ? '<p>No session inspector was attached to the profiler.</p>'
            : '<dl class="gt-prof-list">' . self::item('Active', $profile->session['active'] ? 'yes' : 'no')
                . self::item('Keys', (string) $profile->session['count'])
                . self::item('Key names', $profile->session['keys'] === [] ? 'none' : implode(', ', $profile->session['keys']))
                . '</dl><p class="gt-prof-note">Session values and the session id are never read.</p>';
        $session .= '</section>';

        $exceptions = '';
        if ($profile->exceptions !== []) {
            $rows = '';
            foreach ($profile->exceptions as $row) {
                $rows .= '<tr><td><code>' . self::e($row['class']) . '</code></td><td>' . self::e($row['message']) . '</td><td><code>' . self::e($row['file'] . ':' . $row['line']) . '</code></td></tr>';
            }
            $exceptions = '<section aria-labelledby="gt-prof-exceptions"><h2 id="gt-prof-exceptions">Exceptions</h2>'
                . $this->table('Exceptions', ['Class', 'Message (redacted)', 'Location'], $rows) . '</section>';
        }

        $truncated = $profile->truncated ? '<p class="gt-prof-warning">Some lists were truncated by the configured limits. Totals are exact.</p>' : '';
        $heading = '<p class="gt-prof-back"><a href="' . self::e($this->routePrefix) . '">Latest profiles</a></p>'
            . '<h1><span class="gt-prof-method">' . self::e($profile->method) . '</span> <span class="gt-prof-path">' . self::e($profile->path) . '</span></h1>';

        return $this->page('Profile ' . $profile->id, $heading . $truncated . $summary . $exceptions . $request . $route . $sql . $events . $container . $session);
    }

    /** @param list<string> $headers */
    private function table(string $caption, array $headers, string $rows): string
    {
        $head = '';
        foreach ($headers as $header) {
            $head .= '<th scope="col">' . self::e($header) . '</th>';
        }

        return '<div class="gt-prof-table" role="region" aria-label="' . self::e($caption) . '" tabindex="0"><table>'
            . '<caption>' . self::e($caption) . '</caption><thead><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    private function page(string $title, string $body): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>' . self::e($title) . '</title>'
            . '<link rel="stylesheet" href="' . self::e($this->routePrefix . '/profiler.css') . '">'
            . '</head><body class="gt-prof"><main class="gt-prof-main">' . $body . '</main></body></html>';
    }

    private static function card(string $label, string $value): string
    {
        return '<div class="gt-prof-card"><dt>' . self::e($label) . '</dt><dd>' . self::e($value) . '</dd></div>';
    }

    private static function item(string $label, string $value): string
    {
        return '<div class="gt-prof-row"><dt>' . self::e($label) . '</dt><dd>' . self::e($value) . '</dd></div>';
    }

    /** @param array<string, int> $counts */
    private static function counts(array $counts): string
    {
        if ($counts === []) {
            return 'none';
        }
        $parts = [];
        foreach ($counts as $name => $count) {
            $parts[] = $name . ': ' . $count;
        }

        return implode(', ', $parts);
    }

    private static function ms(float $ms): string
    {
        return number_format($ms, $ms < 10 ? 2 : 1, '.', ',') . ' ms';
    }

    private static function bytes(int $bytes): string
    {
        return $bytes >= 1_048_576 ? number_format($bytes / 1_048_576, 1, '.', ',') . ' MiB' : number_format($bytes / 1024, 1, '.', ',') . ' KiB';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
