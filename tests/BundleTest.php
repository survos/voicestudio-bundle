<?php

declare(strict_types=1);

namespace Survos\VoiceStudioBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\VoiceStudio\VoiceStudioClient;
use Survos\VoiceStudioBundle\ConnectionRegistry;
use Survos\VoiceStudioBundle\SurvosVoiceStudioBundle;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class BundleTest extends TestCase
{
    private function container(MockHttpClient $http, array $config = []): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->set('http_client', $http);
        $builder->set('cache.app', new ArrayAdapter());
        $extension = (new SurvosVoiceStudioBundle())->getContainerExtension();
        self::assertSame('survos_voice_studio', $extension->getAlias());
        $extension->load([$config], $builder);
        $builder->setAlias('registry', ConnectionRegistry::class)->setPublic(true);
        $builder->setAlias('client', VoiceStudioClient::class)->setPublic(true);
        $builder->compile();

        return $builder;
    }

    public function testSingleLocalWorkerCachesOnlyDiscoveryAndInvalidatesAfterWrite(): void
    {
        $calls = [];
        $http = new MockHttpClient(static function ($method, $uri) use (&$calls) {
            $calls[] = $method.' '.$uri;

            return new MockResponse('[]');
        });
        $builder = $this->container($http);
        $client = $builder->get('client');
        self::assertSame($client, $builder->get('registry')->get('local'));
        $client->profiles();
        $client->profiles();
        $client->health();
        $client->health();
        $client->lockProfile('abc', 'history-id');
        $client->profiles();
        self::assertSame([
            'GET http://127.0.0.1:3900/profiles',
            'GET http://127.0.0.1:3900/health',
            'GET http://127.0.0.1:3900/health',
            'POST http://127.0.0.1:3900/profiles/abc/lock',
            'GET http://127.0.0.1:3900/profiles',
        ], $calls);
    }

    public function testNamedStatusSurvivesOneFailure(): void
    {
        $calls = [];
        $http = new MockHttpClient(static function ($method, $uri, $options) use (&$calls) {
            $calls[] = $uri;
            self::assertEquals(5, $options['max_duration']);
            if (str_contains($uri, 'offline.test')) {
                return new MockResponse('', ['error' => 'offline']);
            }
            self::assertContains('Authorization: Bearer secret', $options['headers']);

            return new MockResponse('{"version":"0.6.1","status":"ok"}');
        });
        $builder = $this->container($http, [
            'default_connection' => 'main',
            'connections' => [
                'down' => ['base_uri' => 'https://offline.test'],
                'main' => ['base_uri' => 'https://voice.test', 'api_key' => 'secret'],
            ],
        ]);
        $registry = $builder->get('registry');
        self::assertSame($builder->get('client'), $registry->get('main'));
        self::assertSame([], $calls);
        $statuses = iterator_to_array($registry->statuses());
        self::assertSame('unreachable', $statuses['down']->error);
        self::assertSame('0.6.1', $statuses['main']->version);
    }

    public function testDisabledCacheAndSeparateConnections(): void
    {
        $calls = 0;
        $http = new MockHttpClient(static function () use (&$calls) {
            ++$calls;

            return new MockResponse('[]');
        });
        $builder = $this->container($http, [
            'default_connection' => 'a',
            'connections' => ['a' => [], 'b' => [], 'uncached' => ['cache_ttl' => 0]],
        ]);
        foreach ($builder->get('registry') as $client) {
            $client->profiles();
            $client->profiles();
        }
        self::assertSame(4, $calls);
    }

    public function testMultipleConnectionsRequireExplicitDefault(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->container(new MockHttpClient(), ['connections' => ['one' => [], 'two' => []]]);
    }
}
