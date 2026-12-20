# survos/voicestudio-bundle

Symfony integration for [survos/voicestudio-php](https://github.com/survos/voicestudio-php). Requires PHP 8.5+, Symfony 8.1+, FrameworkBundle's HTTP client and `cache.app`.

```sh
composer require survos/voicestudio-bundle
```

Without Flex, register `Survos\VoiceStudioBundle\SurvosVoiceStudioBundle` and `Survos\Kit\SurvosKitBundle` in `config/bundles.php`.

## One worker per machine

With no configuration, inject `Survos\VoiceStudio\VoiceStudioClient` to reach the local service at `http://127.0.0.1:3900`. A single configured connection is automatically the default. A Messenger consumer only needs that client. The broker distributes work.

```yaml
# config/packages/survos_voice_studio.yaml
survos_voice_studio:
    connections:
        local:
            base_uri: '%env(VOICESTUDIO_URL)%'
            api_key: '%env(VOICESTUDIO_API_KEY)%'
            timeout: 600
            cache_ttl: 30
```

Omit the key for unauthenticated local access. For remote access use Symfony secrets or environment variables. Never put actual credentials in committed configuration.

## Administrative status page

Configure named connections on the monitoring app and explicitly select its default. The bundle performs no failover or load balancing.

```yaml
survos_voice_studio:
    default_connection: local
    connections:
        local: {}
        omen:
            base_uri: '%env(OMEN_VOICESTUDIO_URL)%'
            api_key: '%env(OMEN_VOICESTUDIO_API_KEY)%'
        m6:
            base_uri: '%env(M6_VOICESTUDIO_URL)%'
```

Inject `Survos\VoiceStudioBundle\ConnectionRegistry`. Iterate it for named clients, call `get('local')` for one client, or use the status helper in a controller.

```php
return $this->render('admin/voices.html.twig', [
    'servers' => $registry->statuses(),
]);
```

```twig
{% for name, server in servers %}
    <p>{{ name }} · {{ server.version ?? 'unknown' }} · {{ server.device }}
       · {{ server.engine }} · {{ server.model }} · {{ server.licenseState }}
       · {{ server.error ?? server.status }}</p>
{% endfor %}
```

The registry creates clients on demand. Status probes run sequentially with a five-second limit per HTTP request. One unreachable host yields an error row and the next host is still checked. The primary model's license status does not guarantee every dependency is ready. Surface any `ModelLicenseException` from real jobs separately.

The HTTP decorator caches successful profile lists, engine discovery and OpenAPI JSON per connection, URL and credential for 30 seconds. Set `cache_ttl: 0` for live reads. Profile creation, lock and import invalidate the local profile list. External changes appear after the TTL. Health, license checks, individual profiles, failures and all POSTs bypass the cache. Use a private cache pool for profile metadata.
