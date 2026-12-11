<?php

declare(strict_types=1);

use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Tests\Support\ActorCodecFixture;
use Componenta\Identity\IdentityInterface;
use Componenta\Identity\IdentityProviderInterface;
use Componenta\Identity\UuidInterface;
use Componenta\Policy\Actor\ActorAwareInterface;
use Componenta\Policy\Actor\Guest;

#[AllowDynamicProperties]
final class ActorAwareDynamicStateCommand implements ActorAwareInterface
{
    public function __construct(
        public object $actor,
        public int $id,
    ) {}
}

#[AllowDynamicProperties]
final class ActorAwareDynamicHydrationCommand implements ActorAwareInterface
{
    public function __construct(
        public object $actor,
        public int $id,
    ) {
        $this->runtimeState = 'created';
    }
}

class ActorAwareInheritedPrivateStateBase
{
    private string $secret = 'hidden';
}

final class ActorAwareInheritedPrivateStateCommand extends ActorAwareInheritedPrivateStateBase implements ActorAwareInterface
{
    public function __construct(
        public object $actor,
        public int $id,
    ) {}
}

final readonly class ActorAwareDynamicStateRepository implements IdentityProviderInterface
{
    public function findByUuid(UuidInterface $uuid): ?IdentityInterface
    {
        return null;
    }
}

it('rejects dynamic actor-aware command state instead of silently dropping it', function (): void {
    $command = new ActorAwareDynamicStateCommand(new Guest(), 1);
    $command->runtimeState = 'producer-only';
    $serializer = new ActorCodecFixture(new ActorAwareDynamicStateRepository());

    expect(fn() => $serializer->encode($command))
        ->toThrow(InvalidCommandPayloadException::class, 'unsupported dynamic property(s): runtimeState');
});

it('rejects dynamic state created while reconstructing an actor-aware command', function (): void {
    $serializer = new ActorCodecFixture(new ActorAwareDynamicStateRepository());
    $payload = json_encode([
        '__componenta_cqrs' => 2,
        'data' => [
            'actor' => ['type' => 'guest'],
            'id' => 1,
        ],
    ], JSON_THROW_ON_ERROR);

    expect(fn() => $serializer->decode(
        $payload,
        ActorAwareDynamicHydrationCommand::class,
    ))->toThrow(InvalidCommandPayloadException::class, 'unsupported dynamic property(s): runtimeState');
});

it('rejects inherited private actor-aware state on serialization and reconstruction', function (): void {
    $serializer = new ActorCodecFixture(new ActorAwareDynamicStateRepository());

    expect(fn() => $serializer->encode(
        new ActorAwareInheritedPrivateStateCommand(new Guest(), 1),
    ))->toThrow(InvalidCommandPayloadException::class, 'inherited private property')
        ->and(fn() => $serializer->decode(
            json_encode([
                '__componenta_cqrs' => 2,
                'data' => [
                    'actor' => ['type' => 'guest'],
                    'id' => 1,
                ],
            ], JSON_THROW_ON_ERROR),
            ActorAwareInheritedPrivateStateCommand::class,
        ))->toThrow(InvalidCommandPayloadException::class, 'inherited private property');
});
