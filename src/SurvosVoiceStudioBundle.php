<?php

declare(strict_types=1);

namespace Survos\VoiceStudioBundle;

use Survos\Kit\AbstractSurvosBundle;
use Survos\Kit\SurvosKitBundle;
use Survos\VoiceStudio\VoiceStudioClient;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\RequiredBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Component\HttpClient\ScopingHttpClient;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_locator;

#[RequiredBundle(SurvosKitBundle::class)]
// Symfony\Component\HttpKernel\Bundle\Bundle <-- Flex auto-registration marker (see Survos\Kit\AbstractSurvosBundle)
final class SurvosVoiceStudioBundle extends AbstractSurvosBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()->children()
            ->scalarNode('default_connection')->defaultNull()->end()
            ->arrayNode('connections')->useAttributeAsKey('name')
                ->arrayPrototype()->children()
                    ->scalarNode('base_uri')->defaultValue(VoiceStudioClient::LOCAL)->cannotBeEmpty()->end()
                    ->scalarNode('api_key')->defaultNull()->end()
                    ->integerNode('cache_ttl')->min(0)->defaultValue(30)->end()
                    ->integerNode('timeout')->min(1)->defaultValue(600)->end()
                ->end()->end()
            ->end()
        ->end();
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        parent::loadExtension($config, $container, $builder);
        $connections = $config['connections'] ?: ['local' => [
            'base_uri' => VoiceStudioClient::LOCAL, 'api_key' => null, 'cache_ttl' => 30, 'timeout' => 600,
        ]];
        $default = $config['default_connection'] ?? (1 === count($connections) ? array_key_first($connections) : null);
        if (null === $default || !isset($connections[$default])) {
            throw new \InvalidArgumentException('Set survos_voice_studio.default_connection to a configured connection name.');
        }

        $services = $container->services();
        $clients = [];
        foreach ($connections as $name => $connection) {
            if (!is_string($name) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $name)) {
                throw new \InvalidArgumentException('Invalid VoiceStudio connection name.');
            }
            $id = 'survos_voice_studio.'.$name;
            $services->set($id.'.scoped', ScopingHttpClient::class)
                ->args([service('http_client'), [
                    'https?://.*/(?:health|engines|models/licenses/acceptance/.+)$' => [
                        'max_duration' => 5,
                    ],
                ]]);
            $services->set($id.'.transport', Psr18Client::class)
                ->args([service($id.'.scoped')])
                ->call('withOptions', [['timeout' => $connection['timeout'], 'max_redirects' => 0]], true);
            $services->set($id.'.cache', CachingClient::class)
                ->args([service($id.'.transport'), service('cache.app'), $name, $connection['cache_ttl']]);
            $services->set($id, VoiceStudioClient::class)
                ->args([service($id.'.cache'), $connection['base_uri'], $connection['api_key']]);
            $clients[$name] = service($id);
        }
        $services->alias(VoiceStudioClient::class, 'survos_voice_studio.'.$default);
        $services->set(ConnectionRegistry::class)->args([service_locator($clients)]);
    }
}
