<?php

declare(strict_types=1);

namespace GouveaTech\Profiler\Http;

use GouveaTech\Profiler\Profiler;
use GouveaTech\Profiler\View\PanelRenderer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Records the request that passes through it. Place it as the outermost middleware so boot and request time
 * cover the whole pipeline.
 *
 * When the profiler is disabled or the client is not allowed the middleware only calls the next handler: no
 * header, no toolbar, no file. When it records, it adds an "X-GT-Profile" header with the profile id and, for a
 * complete uncompressed HTML document, a small toolbar that links to the profile page. Exceptions are recorded and
 * re-thrown unchanged.
 */
final class ProfilerMiddleware implements MiddlewareInterface
{
    public const HEADER = 'X-GT-Profile';

    private readonly PanelRenderer $renderer;

    public function __construct(
        private readonly Profiler $profiler,
        private readonly StreamFactoryInterface $streams,
        ?PanelRenderer $renderer = null,
    ) {
        $this->renderer = $renderer ?? new PanelRenderer($profiler->config()->routePrefix);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->profiler->begin($request)) {
            return $handler->handle($request);
        }

        try {
            $response = $handler->handle($request);
        } catch (Throwable $exception) {
            $this->profiler->recordException($exception);
            $this->profiler->end(500);

            throw $exception;
        } finally {
            if ($this->profiler->isRecording() && !isset($response)) {
                $this->profiler->abandon();
            }
        }

        $profile = $this->profiler->end($response->getStatusCode(), $response->getHeaderLine('Content-Type'));
        if ($profile === null) {
            return $response;
        }
        $response = $response->withHeader(self::HEADER, $profile->id);
        if (!$this->profiler->config()->injectToolbar || !$this->isInjectable($response)) {
            return $response;
        }

        $body = $response->getBody();
        try {
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $html = $body->getContents();
        } catch (Throwable) {
            return $response;
        }
        $position = strripos($html, '</body>');
        if ($position === false) {
            // The body was read to look for </body>: hand it back rewound so the emitter sends all of it.
            try {
                $body->rewind();
            } catch (Throwable) {
                return $response->withBody($this->streams->createStream($html));
            }

            return $response;
        }
        $html = substr($html, 0, $position) . $this->renderer->toolbar($profile) . substr($html, $position);
        $response = $response->withBody($this->streams->createStream($html));

        return $response->hasHeader('Content-Length')
            ? $response->withHeader('Content-Length', (string) strlen($html))
            : $response;
    }

    private function isInjectable(ResponseInterface $response): bool
    {
        $type = strtolower($response->getHeaderLine('Content-Type'));
        if (!str_starts_with($type, 'text/html') || $response->hasHeader('Content-Encoding')) {
            return false;
        }
        if (str_contains(strtolower($response->getHeaderLine('Content-Disposition')), 'attachment')) {
            return false;
        }
        $body = $response->getBody();
        $size = $body->getSize();

        return $body->isReadable() && $body->isSeekable() && $size !== null
            && $size <= $this->profiler->config()->maxToolbarBodyBytes;
    }
}
