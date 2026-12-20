<?php

declare(strict_types=1);

namespace Survos\VoiceStudioBundle;

use GuzzleHttp\Psr7\Response;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** Cache only successful discovery reads. Never cache audio, health or mutations. */
final readonly class CachingClient implements ClientInterface
{
    public function __construct(
        private ClientInterface $inner,
        private CacheItemPoolInterface $pool,
        private string $connection,
        private int $ttl,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if (0 === $this->ttl) {
            return $this->inner->sendRequest($request);
        }

        $uri = $request->getUri();
        $path = $uri->getPath();
        $key = fn (string $resource) => hash('sha256', implode("\0", [
            'voicestudio', $this->connection, (string) $uri->withPath($resource)->withQuery(''),
            $request->getHeaderLine('Authorization'),
        ]));

        if ('GET' === $request->getMethod() && in_array(basename($path), ['profiles', 'engines', 'openapi.json'], true)) {
            $item = $this->pool->getItem($key($path));
            if ($item->isHit()) {
                return new Response(200, ['Content-Type' => 'application/json'], $item->get());
            }

            $response = $this->inner->sendRequest($request);
            if (200 === $response->getStatusCode() && !str_contains(strtolower($response->getHeaderLine('Cache-Control')), 'no-store')) {
                $body = (string) $response->getBody();
                if (json_validate($body)) {
                    $this->pool->save($item->set($body)->expiresAfter($this->ttl));
                }

                return new Response(200, $response->getHeaders(), $body);
            }

            return $response;
        }

        $response = $this->inner->sendRequest($request);
        if ('POST' === $request->getMethod() && $response->getStatusCode() < 300
            && preg_match('~^(.*)/(?:profiles(?:/[^/]+/lock)?|personas/import)$~D', $path, $matches)) {
            $this->pool->deleteItem($key($matches[1].'/profiles'));
        }

        return $response;
    }
}
