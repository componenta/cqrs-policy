<?php

declare(strict_types=1);

namespace Componenta\CQRS\Tests\Support;

use Componenta\CQRS\Policy\Queue\ActorAwareCommandCodec;
use Componenta\CQRS\Policy\Transport\ActorRepositoryInterface;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\Queue\MessageType;
use Componenta\Queue\PublisherInterface;

final readonly class ActorCodecFixture
{
    public function __construct(private ActorRepositoryInterface $actors)
    {
    }

    public function encode(object $command): string
    {
        return (new ActorAwareCommandCodec($command::class, $this->actors))->encode($command);
    }

    public function decode(string $payload, string $commandClass): object
    {
        return (new ActorAwareCommandCodec($commandClass, $this->actors))->decode($payload);
    }

    public function enqueue(object $command, PublisherInterface $publisher): EnqueueMiddleware
    {
        $registration = new CommandRegistration(
            $command::class,
            new MessageType('policy.command', 1),
            'default',
            new ActorAwareCommandCodec($command::class, $this->actors),
        );

        return new EnqueueMiddleware(new CommandRegistry([$registration]), ['default' => $publisher]);
    }
}
