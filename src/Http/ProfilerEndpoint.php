<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Http;

use GouveaTech\Profiler\Profile\Profile;
use GouveaTech\Profiler\Profiler;
use GouveaTech\Profiler\View\PanelRenderer;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Serves the diagnostic pages under the configured prefix (default "/_profiler"):
 *
 * - GET {prefix}               latest profiles
 * - GET {prefix}/{32-hex id}   one profile
 * - GET {prefix}/profiler.css  the stylesheet of the pages and the toolbar
 *
 * The pages exist only for an enabled profiler and an allowed client address. In every other case — production,
 * a missing or wrong APP_ENV, a remote client, another method — the request is passed to the next handler
 * untouched, so the application answers as if the prefix were not mapped. No query parameter is read and nothing
 * on these pages can change state or run code.
 */
final class ProfilerEndpoint implements MiddlewareInterface
{
    private const SECURITY_HEADERS = [
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow',
        'X-Frame-Options' => 'DENY',
        'Content-Security-Policy' => "default-src 'none'; style-src 'self'; img-src 'none'; script-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
        'Cross-Origin-Resource-Policy' => 'same-origin',
    ];

    private readonly PanelRenderer $renderer;

    public function __construct(
        private readonly Profiler $profiler,
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
        ?PanelRenderer $renderer = null,
    ) {
        $this->renderer = $renderer ?? new PanelRenderer($profiler->config()->routePrefix);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $method = $request->getMethod();
        if (!$this->profiler->isProfilerPath($path) || !$this->profiler->allows($request)
            || ($method !== 'GET' && $method !== 'HEAD')
        ) {
            return $handler->handle($request);
        }
        $store = $this->profiler->store();
        if ($store === null) {
            return $handler->handle($request);
        }

        $prefix = $this->profiler->config()->routePrefix;
        $rest = substr($path, strlen($prefix));
        if ($rest === '' || $rest === '/') {
            return $this->html($method, 200, $this->renderer->index($store->latest($this->profiler->config()->maxProfiles, false)));
        }
        if ($rest === '/profiler.css') {
            return $this->respond($method, 200, 'text/css; charset=utf-8', $this->renderer->stylesheet());
        }
        $id = substr($rest, 1);
        $profile = preg_match(Profile::ID_PATTERN, $id) === 1 ? $store->find($id) : null;
        if ($profile === null) {
            return $this->html($method, 404, $this->renderer->notFound());
        }

        return $this->html($method, 200, $this->renderer->detail($profile));
    }

    private function html(string $method, int $status, string $body): ResponseInterface
    {
        return $this->respond($method, $status, 'text/html; charset=utf-8', $body);
    }

    private function respond(string $method, int $status, string $type, string $body): ResponseInterface
    {
        $response = $this->responses->createResponse($status)->withHeader('Content-Type', $type);
        foreach (self::SECURITY_HEADERS as $name => $value) {
            $response = $response->withHeader($name, $value);
        }
        $response = $response->withHeader('Content-Length', (string) strlen($body));

        return $method === 'HEAD' ? $response : $response->withBody($this->streams->createStream($body));
    }
}
