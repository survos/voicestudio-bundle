<?php

declare(strict_types=1);

namespace Survos\VoiceStudioBundle;

use Psr\Http\Client\ClientExceptionInterface;
use Survos\VoiceStudio\Exception\ApiException;
use Survos\VoiceStudio\Exception\AuthenticationException;
use Survos\VoiceStudio\Exception\BusyException;
use Survos\VoiceStudio\Exception\ModelLicenseException;
use Survos\VoiceStudio\Model\ServerStatus;
use Survos\VoiceStudio\VoiceStudioClient;
use Symfony\Contracts\Service\ServiceProviderInterface;

/** @implements \IteratorAggregate<string, VoiceStudioClient> */
final readonly class ConnectionRegistry implements \IteratorAggregate
{
    public function __construct(private ServiceProviderInterface $clients)
    {
    }

    public function get(string $name): VoiceStudioClient
    {
        return $this->clients->get($name);
    }

    /** @return \Generator<string, ServerStatus> One failed host must not hide the rest. */
    public function statuses(): \Generator
    {
        foreach ($this as $name => $client) {
            try {
                $status = $client->status();
            } catch (ApiException|ClientExceptionInterface|\JsonException|\UnexpectedValueException $e) {
                $status = new ServerStatus('error', error: match (true) {
                    $e instanceof ModelLicenseException => 'model_licence_required',
                    $e instanceof AuthenticationException => 'authentication_failed',
                    $e instanceof BusyException => 'busy',
                    $e instanceof ApiException => 'http_'.$e->status,
                    $e instanceof ClientExceptionInterface => 'unreachable',
                    default => 'invalid_response',
                });
            }
            yield $name => $status;
        }
    }

    public function getIterator(): \Traversable
    {
        foreach ($this->clients->getProvidedServices() as $name => $type) {
            yield $name => $this->get($name);
        }
    }
}
