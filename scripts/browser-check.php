<?php
declare(strict_types=1);

/*
 * Real-browser acceptance of the profiler toolbar and pages.
 *
 * Starts the synthetic application of scripts/browser-app.php twice with `php -S`: once with APP_ENV=local and
 * once with APP_ENV=production, both read from the process environment. Then, in real headless Chrome driven
 * through the DevTools protocol at one exact CSS viewport width:
 *  - the toolbar of an application page, light and dark: present, inside the viewport, readable contrast;
 *  - the profile, error profile and index pages, light and dark: no horizontal overflow, all sections, labelled
 *    and focusable table regions, readable contrast, the stylesheet applied, no script element;
 *  - a trusted keyboard flow: Tab to the toolbar link, visible focus, Enter opens the profile, Tab and Enter
 *    return to the index;
 *  - the pages with JavaScript disabled;
 *  - the production server: no toolbar, no header and the application's own 404 for the profiler pages.
 *
 * Usage: php scripts/browser-check.php <width>   (one of 1920, 1440, 1024, 768, 430, 390, 360)
 * Optional: GT_PROFILER_BROWSER_LOCAL_PORT and GT_PROFILER_BROWSER_PRODUCTION_PORT pin the loopback test servers.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

$widths = [1920, 1440, 1024, 768, 430, 390, 360];
$width = $argv[1] ?? getenv('GT_PROFILER_BROWSER_WIDTH');
if (!is_string($width) || !ctype_digit($width) || !in_array((int) $width, $widths, true)) {
    throw new RuntimeException('Pass one exact acceptance viewport width: ' . implode(', ', $widths) . '.');
}
$width = (int) $width;

$chrome = '';
foreach (array_filter([
    getenv('CHROME_BIN') ?: null,
    PHP_OS_FAMILY === 'Windows' ? 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe' : '/usr/bin/google-chrome',
    PHP_OS_FAMILY === 'Windows' ? 'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe' : '/usr/bin/chromium',
    PHP_OS_FAMILY === 'Windows' ? null : '/usr/bin/chromium-browser',
]) as $candidate) {
    if (is_string($candidate) && is_file($candidate)) {
        $chrome = $candidate;
        break;
    }
}
if ($chrome === '') {
    throw new RuntimeException('Chrome was not found. Set CHROME_BIN to a real Chrome or Chromium executable.');
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-profiler-browser-' . bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('The temporary browser directory could not be created.');
}
$servers = [];
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checks;
};

try {
    $local = startServer($directory, 'local', $servers, requestedPort('GT_PROFILER_BROWSER_LOCAL_PORT'));
    $production = startServer($directory, 'production', $servers, requestedPort('GT_PROFILER_BROWSER_PRODUCTION_PORT'));

    // An error profile, created by a plain HTTP request before the browser starts.
    $failure = httpGet($local . '/failure');
    // The exception is re-thrown to the application, whose own 500 page carries no profile header.
    $stored = glob($directory . DIRECTORY_SEPARATOR . 'local' . DIRECTORY_SEPARATOR . '*.json') ?: [];
    $check($failure['status'] === 500 && !isset($failure['headers']['x-gt-profile']) && count($stored) === 1
        && preg_match('/-([a-f0-9]{32})\.json\z/', $stored[0], $stored) === 1, 'The failing request was not profiled.');
    $failureId = $stored[1];

    $session = openChrome($chrome, $directory, $width);
    try {
        [$socket, $messageId] = [$session['socket'], 0];
        $profileId = '';
        foreach (['light', 'dark'] as $theme) {
            cdpCommand($socket, $messageId, 'Emulation.setEmulatedMedia', ['features' => [['name' => 'prefers-color-scheme', 'value' => $theme]]]);

            navigate($socket, $messageId, $local . '/products');
            $bar = evaluateJson($socket, $messageId, <<<'JS'
                (() => {
                  const bar = document.querySelector('.gt-profiler-bar');
                  const link = bar?.querySelector('.gt-profiler-bar__link');
                  const rect = bar?.getBoundingClientRect();
                  return {
                    innerWidth, scrollWidth: document.documentElement.scrollWidth,
                    present: Boolean(bar && link), left: rect?.left ?? -1, right: rect?.right ?? 1e9,
                    textContrast: bar ? contrast(getComputedStyle(bar).color, getComputedStyle(bar).backgroundColor) : 0,
                    linkContrast: link ? contrast(getComputedStyle(link).color, getComputedStyle(bar).backgroundColor) : 0,
                    href: link?.getAttribute('href') ?? '', label: bar?.getAttribute('aria-label') ?? '',
                    scripts: document.scripts.length
                  };
                })()
                JS);
            $check($bar['innerWidth'] === $width, "Chrome did not establish the {$width}px CSS viewport.");
            $check($bar['present'] === true && $bar['label'] === 'Profiler', "The toolbar is missing ({$theme}).");
            $check($bar['scrollWidth'] <= $width + 1, "The page with the toolbar overflows at {$width}px ({$theme}).");
            $check($bar['left'] >= 0 && $bar['right'] <= $width + 1, "The toolbar leaves the viewport at {$width}px ({$theme}).");
            $check($bar['textContrast'] >= 4.5 && $bar['linkContrast'] >= 4.5, "Toolbar contrast is below 4.5:1 ({$theme}).");
            $check($bar['scripts'] === 0, 'The toolbar must not add scripts.');
            $check(preg_match('#\A/_profiler/([a-f0-9]{32})\z#', (string) $bar['href'], $match) === 1, 'The toolbar link does not point to a profile.');
            $profileId = $match[1];

            foreach (['profile' => '/_profiler/' . $profileId, 'error profile' => '/_profiler/' . $failureId, 'index' => '/_profiler'] as $name => $path) {
                navigate($socket, $messageId, $local . $path);
                $page = evaluateJson($socket, $messageId, <<<'JS'
                    (() => {
                      const body = getComputedStyle(document.body);
                      const main = document.querySelector('main');
                      const regions = [...document.querySelectorAll('.gt-prof-table')];
                      const card = document.querySelector('.gt-prof-card');
                      const muted = document.querySelector('.gt-prof-lead, .gt-prof-back, .gt-prof-card dt');
                      const link = document.querySelector('main a');
                      return {
                        innerWidth, scrollWidth: document.documentElement.scrollWidth,
                        styled: main ? getComputedStyle(main).maxWidth === '1280px' : false,
                        h1: document.querySelector('h1')?.textContent ?? '',
                        sections: [...document.querySelectorAll('section h2')].map(h => h.textContent),
                        cards: document.querySelectorAll('.gt-prof-card').length,
                        warning: document.querySelector('.gt-prof-warning')?.textContent ?? '',
                        regionsOk: regions.every(r => r.getAttribute('role') === 'region' && r.getAttribute('aria-label') && r.tabIndex === 0),
                        regions: regions.length,
                        textContrast: contrast(body.color, body.backgroundColor),
                        mutedContrast: muted ? contrast(getComputedStyle(muted).color, card && muted.closest('.gt-prof-card') ? getComputedStyle(card).backgroundColor : body.backgroundColor) : 21,
                        linkContrast: link ? contrast(getComputedStyle(link).color, body.backgroundColor) : 21,
                        darkPage: luminance(body.backgroundColor) < 0.05,
                        scripts: document.scripts.length,
                        text: document.body.innerText
                      };
                    })()
                    JS);
                $check($page['scrollWidth'] <= $width + 1, "The {$name} page overflows horizontally at {$width}px ({$theme}).");
                $check($page['styled'] === true, "The {$name} page stylesheet was not applied ({$theme}).");
                $check($page['textContrast'] >= 4.5 && $page['mutedContrast'] >= 4.5 && $page['linkContrast'] >= 4.5, "The {$name} page contrast is below 4.5:1 ({$theme}).");
                $check($page['darkPage'] === ($theme === 'dark'), "The {$name} page does not follow the {$theme} color scheme.");
                $check($page['scripts'] === 0 && $page['regionsOk'] === true, "The {$name} page has a script or an unlabelled table region.");
                $check(!str_contains((string) $page['text'], 'browser-secret-123'), "The {$name} page shows a secret.");
                if ($name === 'index') {
                    $check($page['h1'] === 'Profiler' && str_contains((string) $page['text'], 'GET /products') && $page['regions'] === 1, 'The index page does not list the profiles.');
                    continue;
                }
                $check($page['cards'] === 7, "The {$name} page summary is incomplete.");
                foreach (['Request', 'Route', 'SQL', 'Events', 'Container', 'Session'] as $section) {
                    $check(in_array($section, $page['sections'], true), "The {$name} page lacks the {$section} section.");
                }
                if ($name === 'profile') {
                    $check(str_contains((string) $page['h1'], '/products') && str_contains((string) $page['warning'], 'N+1'), 'The profile page lacks its path or the repeated statement warning.');
                    $check(str_contains((string) $page['text'], 'products.index') && str_contains((string) $page['text'], 'BrowserOrderShipped'), 'The profile page lacks the route or the event.');
                } else {
                    $check(in_array('Exceptions', $page['sections'], true) && str_contains((string) $page['text'], '[REDACTED]'), 'The error profile lacks its redacted exception.');
                }
            }
        }

        // Trusted keyboard flow from the application page to the profile and back to the index.
        cdpCommand($socket, $messageId, 'Emulation.setEmulatedMedia', ['features' => [['name' => 'prefers-color-scheme', 'value' => 'light']]]);
        navigate($socket, $messageId, $local . '/products');
        pressKey($socket, $messageId, 'Tab', 9);
        $focus = evaluateJson($socket, $messageId, '(() => { const a = document.activeElement; return { isLink: a?.classList.contains("gt-profiler-bar__link") ?? false, href: a?.getAttribute("href") ?? "", outline: a ? getComputedStyle(a).outlineStyle : "none", width: a ? parseFloat(getComputedStyle(a).outlineWidth) : 0 }; })()');
        $check($focus['isLink'] === true, 'Tab does not reach the toolbar link.');
        $check($focus['outline'] !== 'none' && $focus['width'] >= 2, 'The focused toolbar link has no visible focus indicator.');
        $check(preg_match('#\A/_profiler/[a-f0-9]{32}\z#', (string) $focus['href']) === 1 && $focus['href'] !== '/_profiler/' . $profileId, 'Each page load must link to its own new profile.');
        pressKey($socket, $messageId, 'Enter', 13);
        $check(waitForPath($socket, $messageId, (string) $focus['href']), 'Enter on the toolbar link did not open the profile.');
        pressKey($socket, $messageId, 'Tab', 9);
        $back = evaluateJson($socket, $messageId, '(() => ({ text: document.activeElement?.textContent ?? "", outline: document.activeElement ? getComputedStyle(document.activeElement).outlineStyle : "none" }))()');
        $check($back['text'] === 'Latest profiles' && $back['outline'] !== 'none', 'Tab does not reach the visible "Latest profiles" link first.');
        pressKey($socket, $messageId, 'Enter', 13);
        $check(waitForPath($socket, $messageId, '/_profiler'), 'Enter on "Latest profiles" did not open the index.');

        // The pages need no JavaScript at all.
        cdpCommand($socket, $messageId, 'Emulation.setScriptExecutionDisabled', ['value' => true]);
        navigate($socket, $messageId, $local . '/_profiler/' . $profileId);
        $noJs = evaluateJson($socket, $messageId, '(() => ({ sections: document.querySelectorAll("section").length, overflow: document.documentElement.scrollWidth > innerWidth + 1 }))()');
        $check($noJs['sections'] >= 6 && $noJs['overflow'] === false, 'The profile page is incomplete without JavaScript.');
        cdpCommand($socket, $messageId, 'Emulation.setScriptExecutionDisabled', ['value' => false]);

        // Production: the same wiring is inert.
        navigate($socket, $messageId, $production . '/products');
        $plain = evaluateJson($socket, $messageId, '(() => ({ bar: Boolean(document.querySelector(".gt-profiler-bar")), stylesheet: Boolean(document.querySelector("link[href*=profiler]")) }))()');
        $check($plain['bar'] === false && $plain['stylesheet'] === false, 'Production pages must not receive the toolbar.');
        navigate($socket, $messageId, $production . '/_profiler/' . $profileId);
        $hidden = evaluateJson($socket, $messageId, '(() => ({ text: document.body.innerText.trim() }))()');
        $check($hidden['text'] === 'Not Found', 'Production must answer the profiler pages with the application 404.');
    } finally {
        closeChrome($session);
    }

    $headers = httpGet($local . '/_profiler/' . $profileId)['headers'];
    $check(str_contains($headers['content-security-policy'] ?? '', "script-src 'none'") && ($headers['cache-control'] ?? '') === 'no-store'
        && ($headers['x-frame-options'] ?? '') === 'DENY' && ($headers['x-content-type-options'] ?? '') === 'nosniff', 'The profile page lacks its security headers.');
    foreach (['/products', '/_profiler', '/_profiler/' . $profileId, '/_profiler/profiler.css'] as $path) {
        $answer = httpGet($production . $path);
        $check(!isset($answer['headers']['x-gt-profile']) && ($path === '/products' ? $answer['status'] === 200 : $answer['status'] === 404), 'Production exposed ' . $path . '.');
    }
    $files = glob($directory . DIRECTORY_SEPARATOR . 'production' . DIRECTORY_SEPARATOR . '*') ?: [];
    $check($files === [] && !is_dir($directory . DIRECTORY_SEPARATOR . 'production'), 'The production server created profiler storage.');

    fwrite(STDOUT, "Profiler browser checks passed: {$checks} assertions at {$width} CSS pixels (light and dark), keyboard flow, no-JavaScript pages and inert production.\n");
} finally {
    foreach ($servers as $server) {
        stopProcess($server['process']);
    }
    removeOwnedTemporaryTree($directory);
}

/**
 * @param list<array{process: resource}> $servers
 */
function requestedPort(string $environmentName): ?int
{
    $value = getenv($environmentName);
    if ($value === false || $value === '') {
        return null;
    }
    if (!is_string($value) || !ctype_digit($value) || (int) $value < 1024 || (int) $value > 65535) {
        throw new RuntimeException($environmentName . ' must be an unused TCP port between 1024 and 65535.');
    }

    return (int) $value;
}

/** @param list<array{process: resource}> $servers */
function startServer(string $directory, string $environment, array &$servers, ?int $requestedPort = null): string
{
    $socket = stream_socket_server('tcp://127.0.0.1:' . ($requestedPort ?? 0), $errorCode, $errorMessage);
    if (!is_resource($socket)) {
        $detail = $requestedPort === null ? '' : ' on the requested fixed port ' . $requestedPort;
        throw new RuntimeException('A local server port could not be reserved' . $detail . '. ' . $errorMessage);
    }
    $address = (string) stream_socket_get_name($socket, false);
    fclose($socket);
    $port = $requestedPort ?? (int) substr($address, strrpos($address, ':') + 1);
    $env = getenv();
    unset($env['APP_ENV'], $env['app_env']);
    $env['APP_ENV'] = $environment;
    $env['GT_PROFILER_BROWSER_STORAGE'] = $directory . DIRECTORY_SEPARATOR . $environment;
    // Server logs go to files: an unread pipe fills up and blocks the single-threaded server.
    $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, dirname(__DIR__) . '/scripts/browser-app.php'], [
        0 => ['pipe', 'r'],
        1 => ['file', $directory . DIRECTORY_SEPARATOR . $environment . '-stdout.log', 'wb'],
        2 => ['file', $directory . DIRECTORY_SEPARATOR . $environment . '-stderr.log', 'wb'],
    ], $pipes, dirname(__DIR__), $env);
    if (!is_resource($process)) {
        throw new RuntimeException('The local server could not start.');
    }
    if (is_resource($pipes[0] ?? null)) {
        fclose($pipes[0]);
    }
    $servers[] = ['process' => $process];
    for ($attempt = 0; $attempt < 100; ++$attempt) {
        $connection = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.1);
        if (is_resource($connection)) {
            fclose($connection);

            return 'http://127.0.0.1:' . $port;
        }
        usleep(100_000);
    }

    throw new RuntimeException('The local ' . $environment . ' server did not become ready.');
}

/** @return array{status: int, headers: array<string, string>, body: string} */
function httpGet(string $url): array
{
    $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
    $body = @file_get_contents($url, false, $context);
    $headers = [];
    $status = 0;
    foreach (function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []) as $line) {
        if (preg_match('#\AHTTP/\S+ (\d{3})#', $line, $match) === 1) {
            $status = (int) $match[1];
        } elseif (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
    }

    return ['status' => $status, 'headers' => $headers, 'body' => is_string($body) ? $body : ''];
}

/** @return array{process: resource, socket: resource, pid: int} */
function openChrome(string $chrome, string $directory, int $width): array
{
    $reserve = stream_socket_server('tcp://127.0.0.1:0');
    if (!is_resource($reserve)) {
        throw new RuntimeException('A local Chrome DevTools port could not be reserved.');
    }
    $address = (string) stream_socket_get_name($reserve, false);
    fclose($reserve);
    $debugPort = (int) substr($address, strrpos($address, ':') + 1);
    $process = proc_open([
        $chrome, '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
        '--disable-background-networking', '--disable-extensions', '--remote-debugging-address=127.0.0.1',
        '--remote-debugging-port=' . $debugPort, '--user-data-dir=' . $directory . DIRECTORY_SEPARATOR . 'chrome-profile',
        '--window-size=1280,900', 'about:blank',
    ], [
        0 => ['pipe', 'r'],
        1 => ['file', $directory . DIRECTORY_SEPARATOR . 'chrome-stdout.log', 'wb'],
        2 => ['file', $directory . DIRECTORY_SEPARATOR . 'chrome-stderr.log', 'wb'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Chrome could not be started.');
    }
    if (is_resource($pipes[0] ?? null)) {
        fclose($pipes[0]);
    }
    $pid = (int) (proc_get_status($process)['pid'] ?? 0);
    try {
        $url = null;
        $deadline = microtime(true) + 20;
        while ($url === null && microtime(true) < $deadline) {
            $list = @file_get_contents('http://127.0.0.1:' . $debugPort . '/json/list', false, stream_context_create(['http' => ['timeout' => 0.5]]));
            foreach (is_string($list) ? (json_decode($list, true) ?: []) : [] as $target) {
                if (is_array($target) && ($target['type'] ?? null) === 'page' && is_string($target['webSocketDebuggerUrl'] ?? null)) {
                    $url = $target['webSocketDebuggerUrl'];
                    break;
                }
            }
            if ($url === null) {
                usleep(100_000);
            }
        }
        if (!is_string($url)) {
            throw new RuntimeException('Chrome did not expose a page target through its local DevTools endpoint.');
        }
        $socket = connectDevTools($url);
        $messageId = 0;
        cdpCommand($socket, $messageId, 'Page.enable');
        cdpCommand($socket, $messageId, 'Runtime.enable');
        cdpCommand($socket, $messageId, 'Emulation.setDeviceMetricsOverride', ['width' => $width, 'height' => 900, 'deviceScaleFactor' => 1, 'mobile' => false]);
    } catch (Throwable $exception) {
        stopProcess($process, $pid);
        throw $exception;
    }

    return ['process' => $process, 'socket' => $socket, 'pid' => $pid];
}

/** @param array{process: resource, socket: resource, pid: int} $session */
function closeChrome(array $session): void
{
    try {
        $messageId = 1000;
        cdpCommand($session['socket'], $messageId, 'Browser.close');
    } catch (Throwable) {
        // Closing the browser is best effort; the process is stopped below.
    }
    if (is_resource($session['socket'])) {
        fclose($session['socket']);
    }
    stopProcess($session['process'], $session['pid']);
}

/** @param resource $process */
function stopProcess($process, int $pid = 0): void
{
    $pid = $pid > 0 ? $pid : (int) (proc_get_status($process)['pid'] ?? 0);
    $deadline = microtime(true) + 3;
    while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
        usleep(100_000);
        if ($pid > 0 && PHP_OS_FAMILY !== 'Windows') {
            proc_terminate($process);
        }
    }
    if (proc_get_status($process)['running']) {
        if (PHP_OS_FAMILY === 'Windows' && $pid > 0) {
            $killer = proc_open(['taskkill', '/PID', (string) $pid, '/T', '/F'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $killPipes);
            if (is_resource($killer)) {
                foreach ($killPipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($killer);
            }
        } else {
            proc_terminate($process, 9);
        }
    }
    proc_close($process);
}

/** @param resource $socket */
function navigate($socket, int &$messageId, string $url): void
{
    cdpCommand($socket, $messageId, 'Page.navigate', ['url' => $url]);
    $path = (string) parse_url($url, PHP_URL_PATH);
    if (!waitForPath($socket, $messageId, $path)) {
        throw new RuntimeException('Chrome did not finish loading ' . $url . '.');
    }
}

/** @param resource $socket */
function waitForPath($socket, int &$messageId, string $path): bool
{
    $deadline = microtime(true) + 15;
    $expression = 'document.readyState === "complete" && location.pathname === ' . json_encode($path, JSON_THROW_ON_ERROR);
    while (microtime(true) < $deadline) {
        $result = cdpCommand($socket, $messageId, 'Runtime.evaluate', ['expression' => $expression, 'returnByValue' => true]);
        if (($result['result']['value'] ?? false) === true) {
            return true;
        }
        usleep(100_000);
    }

    return false;
}

/**
 * Evaluates a measurement expression (not an interaction) and decodes its JSON result. Colour helpers are
 * defined in the evaluation scope only, never in the page.
 *
 * @param resource $socket
 * @return array<string, mixed>
 */
function evaluateJson($socket, int &$messageId, string $expression): array
{
    $helpers = 'const luminance = c => { const v = c.match(/[\d.]+/g).slice(0, 3).map(Number).map(x => x / 255).map(x => x <= 0.04045 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4); return v[0] * 0.2126 + v[1] * 0.7152 + v[2] * 0.0722; };'
        . 'const contrast = (f, b) => { const x = luminance(f), y = luminance(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };';
    $result = cdpCommand($socket, $messageId, 'Runtime.evaluate', [
        'expression' => '(() => { ' . $helpers . ' return JSON.stringify(' . $expression . '); })()',
        'returnByValue' => true,
    ]);
    $value = $result['result']['value'] ?? null;
    $decoded = is_string($value) ? json_decode($value, true) : null;
    if (!is_array($decoded)) {
        throw new RuntimeException('Chrome returned malformed measurement data: ' . json_encode($result));
    }

    return $decoded;
}

/** Sends a trusted key press through the DevTools Input domain. @param resource $socket */
function pressKey($socket, int &$messageId, string $key, int $code): void
{
    foreach (['rawKeyDown', 'keyUp'] as $type) {
        cdpCommand($socket, $messageId, 'Input.dispatchKeyEvent', [
            'type' => $type, 'key' => $key, 'code' => $key, 'windowsVirtualKeyCode' => $code, 'nativeVirtualKeyCode' => $code,
        ]);
        if ($type === 'rawKeyDown' && $key === 'Enter') {
            cdpCommand($socket, $messageId, 'Input.dispatchKeyEvent', ['type' => 'char', 'text' => "\r", 'key' => 'Enter']);
        }
    }
    usleep(150_000);
}

function removeOwnedTemporaryTree(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $resolved = realpath($directory);
    $temporaryRoot = realpath(sys_get_temp_dir());
    if ($resolved === false || $temporaryRoot === false || dirname($resolved) !== $temporaryRoot
        || !str_starts_with(basename($resolved), 'gt-profiler-browser-')
    ) {
        throw new RuntimeException('The browser test refused to remove a path outside its owned temporary directory.');
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) {
        if (!$entry instanceof SplFileInfo) {
            continue;
        }
        if ($entry->isDir() && !$entry->isLink()) {
            @rmdir($entry->getPathname());
        } else {
            @unlink($entry->getPathname());
        }
    }
    @rmdir($resolved);
}

/** @param resource $socket */
function connectDevTools(string $url)
{
    $parts = parse_url($url);
    if (!is_array($parts) || !is_string($parts['host'] ?? null) || !is_int($parts['port'] ?? null)) {
        throw new RuntimeException('Chrome returned an invalid DevTools WebSocket URL.');
    }
    $path = (string) ($parts['path'] ?? '/');
    if (is_string($parts['query'] ?? null)) {
        $path .= '?' . $parts['query'];
    }
    $socket = @stream_socket_client('tcp://127.0.0.1:' . $parts['port'], $errorCode, $errorMessage, 5);
    if (!is_resource($socket)) {
        throw new RuntimeException('The local Chrome DevTools WebSocket could not connect.');
    }
    stream_set_timeout($socket, 10);
    $key = base64_encode(random_bytes(16));
    $request = "GET " . $path . " HTTP/1.1\r\n"
        . 'Host: 127.0.0.1:' . $parts['port'] . "\r\n"
        . "Upgrade: websocket\r\nConnection: Upgrade\r\n"
        . 'Sec-WebSocket-Key: ' . $key . "\r\nSec-WebSocket-Version: 13\r\n\r\n";
    if (fwrite($socket, $request) !== strlen($request)) {
        fclose($socket);
        throw new RuntimeException('The Chrome DevTools WebSocket handshake could not be sent.');
    }
    $statusLine = fgets($socket);
    if (!is_string($statusLine) || !str_contains($statusLine, ' 101 ')) {
        fclose($socket);
        throw new RuntimeException('Chrome rejected the local DevTools WebSocket handshake.');
    }
    while (($header = fgets($socket)) !== false && $header !== "\r\n") {
        // Read the handshake headers before parsing WebSocket frames.
    }

    return $socket;
}

/** @param resource $socket @param array<string, mixed> $parameters @return array<string, mixed> */
function cdpCommand($socket, int &$messageId, string $method, array $parameters = []): array
{
    $messageId++;
    $command = ['id' => $messageId, 'method' => $method];
    if ($parameters !== []) {
        $command['params'] = $parameters;
    }
    $encoded = json_encode($command, JSON_THROW_ON_ERROR);
    websocketSend($socket, $encoded);
    while (true) {
        $message = json_decode(websocketReadMessage($socket), true);
        if (!is_array($message) || ($message['id'] ?? null) !== $messageId) {
            continue;
        }
        if (is_array($message['error'] ?? null)) {
            $errorMessage = is_string($message['error']['message'] ?? null) ? $message['error']['message'] : 'unknown protocol error';
            throw new RuntimeException('Chrome DevTools command failed: ' . $method . ': ' . $errorMessage . '.');
        }

        return is_array($message['result'] ?? null) ? $message['result'] : [];
    }
}

/** @param resource $socket */
function websocketSend($socket, string $payload, int $opcode = 1): void
{
    $length = strlen($payload);
    if ($length > 65_535) {
        throw new RuntimeException('A Chrome DevTools WebSocket message exceeded the local test limit.');
    }
    $mask = random_bytes(4);
    $header = chr(0x80 | $opcode) . ($length < 126 ? chr(0x80 | $length) : chr(0x80 | 126) . pack('n', $length));
    $masked = '';
    for ($index = 0; $index < $length; $index++) {
        $masked .= chr(ord($payload[$index]) ^ ord($mask[$index % 4]));
    }
    $frame = $header . $mask . $masked;
    if (fwrite($socket, $frame) !== strlen($frame)) {
        throw new RuntimeException('A Chrome DevTools WebSocket message could not be sent completely.');
    }
}

/** @param resource $socket */
function websocketReadMessage($socket): string
{
    while (true) {
        $header = readSocketBytes($socket, 2);
        $first = ord($header[0]);
        $second = ord($header[1]);
        $opcode = $first & 0x0F;
        $final = ($first & 0x80) !== 0;
        $masked = ($second & 0x80) !== 0;
        $length = $second & 0x7F;
        if ($length === 126) {
            $unpacked = unpack('nlength', readSocketBytes($socket, 2));
            $length = (int) ($unpacked['length'] ?? 0);
        } elseif ($length === 127) {
            throw new RuntimeException('A Chrome DevTools frame exceeded the local test limit.');
        }
        if ($length > 65_535) {
            throw new RuntimeException('A Chrome DevTools frame exceeded the local test limit.');
        }
        $mask = $masked ? readSocketBytes($socket, 4) : '';
        $payload = readSocketBytes($socket, $length);
        if ($masked) {
            $unmasked = '';
            for ($index = 0; $index < $length; $index++) {
                $unmasked .= chr(ord($payload[$index]) ^ ord($mask[$index % 4]));
            }
            $payload = $unmasked;
        }
        if ($opcode === 9) {
            websocketSend($socket, $payload, 10);
            continue;
        }
        if ($opcode === 8) {
            throw new RuntimeException('Chrome closed its DevTools WebSocket.');
        }
        if ($opcode !== 1 || !$final) {
            throw new RuntimeException('Chrome returned an unsupported DevTools WebSocket frame.');
        }

        return $payload;
    }
}

/** @param resource $socket */
function readSocketBytes($socket, int $length): string
{
    $result = '';
    while (strlen($result) < $length) {
        $chunk = fread($socket, $length - strlen($result));
        if (!is_string($chunk) || $chunk === '') {
            throw new RuntimeException('The Chrome DevTools WebSocket ended unexpectedly.');
        }
        $result .= $chunk;
    }

    return $result;
}
