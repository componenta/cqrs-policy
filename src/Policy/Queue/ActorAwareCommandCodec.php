<?php

declare(strict_types=1);

namespace Componenta\CQRS\Policy\Queue;

use Componenta\CQRS\Policy\Queue\Internal\ActorReference;
use Componenta\CQRS\Policy\Transport\ActorRepositoryInterface;
use Componenta\CQRS\Queue\CommandCodecInterface;
use Componenta\CQRS\Queue\JsonCommandCodec;
use Componenta\Policy\Actor\ActorAwareInterface;
use InvalidArgumentException;
use Override;

/** Restores one registered command with the current actor from the application's repository. */
final readonly class ActorAwareCommandCodec implements CommandCodecInterface
{
    private JsonCommandCodec $command;

    public function __construct(string $commandClass, ActorRepositoryInterface $actors)
    {
        if (!is_a($commandClass, ActorAwareInterface::class, true)) {
            throw new InvalidArgumentException('The command class must implement ActorAwareInterface.');
        }

        $this->command = new JsonCommandCodec($commandClass, ['actor' => new ActorReference($actors)], version: 2);
    }

    #[Override]
    public function encode(object $command): string
    {
        return $this->command->encode($command);
    }

    #[Override]
    public function decode(string $payload): object
    {
        return $this->command->decode($payload);
    }
}
