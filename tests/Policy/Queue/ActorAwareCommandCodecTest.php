<?php

declare(strict_types=1);

use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Policy\Queue\ActorAwareCommandCodec;
use Componenta\CQRS\Tests\Support\ActorCodecFixture;
use Componenta\Identity\IdentityInterface;
use Componenta\Identity\IdentityProviderInterface;
use Componenta\Identity\Uuid;
use Componenta\Identity\UuidInterface;
use Componenta\Policy\Actor\ActorAwareInterface;
use Componenta\Policy\Actor\Guest;

final readonly class PolicyTransportIdentityActor implements IdentityInterface
{
    public UuidInterface $uuid;

    public function __construct(int $id)
    {
        $this->uuid = Uuid::fromString(sprintf(
            '00000000-0000-7000-8000-%012d',
            $id,
        ));
    }
}

final readonly class PolicyTransportActorCommand implements ActorAwareInterface
{
    /** @param list<string> $tags */
    public function __construct(
        public object $actor,
        public int $id,
        public array $tags = [],
    ) {}
}

final readonly class PolicyTransportAnonymousCommand
{
    public function __construct(public int $id) {}
}

final class PolicyTransportActorReplacingCommand implements ActorAwareInterface
{
    public object $actor;

    public function __construct(object $actor)
    {
        $this->actor = new PolicyTransportIdentityActor(1);
    }
}

final class PolicyTransportMutatingCommand implements ActorAwareInterface
{
    public int $id;

    public function __construct(
        public object $actor,
        int $id,
    ) {
        $this->id = $id + 1;
    }
}

final readonly class PolicyTransportNestedArrayCommand implements ActorAwareInterface
{
    public function __construct(
        public object $actor,
        public array $data,
    ) {}
}

final class PolicyTransportHydrationProbeCommand implements ActorAwareInterface
{
    public static int $constructions = 0;

    public function __construct(
        public object $actor,
        public array $data,
    ) {
        ++self::$constructions;
    }
}

final class PolicyTransportHookedPropertyCommand implements ActorAwareInterface
{
    public static int $reads = 0;

    public string $value {
        get {
            ++self::$reads;

            return 'computed';
        }
    }

    public function __construct(
        public object $actor,
        string $value,
    ) {}
}

final class PolicyTransportCallableCommand implements ActorAwareInterface
{
    public mixed $callback;

    public function __construct(
        public object $actor,
        callable $callback,
    ) {
        $this->callback = $callback;
    }
}

final readonly class PolicyTransportPrivateStateCommand implements ActorAwareInterface
{
    public function __construct(
        public object $actor,
        private string $secret,
    ) {}
}

final class PolicyTransportActorRepository implements IdentityProviderInterface
{
    /** @var list<string> */
    public array $requested = [];

    public function __construct(public ?IdentityInterface $actor) {}

    public function findByUuid(UuidInterface $uuid): ?IdentityInterface
    {
        $this->requested[] = $uuid->toString();

        return $this->actor;
    }
}

/** @param array<string, mixed> $data */
function actorAwarePayload(array $data): string
{
    return json_encode([
        '__componenta_cqrs' => 2,
        'data' => $data,
    ], JSON_THROW_ON_ERROR);
}

/** @return array{type: 'identity', uuid: string} */
function identityActorReference(IdentityInterface $actor): array
{
    return [
        'type' => 'identity',
        'uuid' => $actor->uuid->toString(),
    ];
}

it('binds an actor-aware codec to one registered actor-aware command class', function (): void {
    $repository = new PolicyTransportActorRepository(null);
    $codec = new ActorAwareCommandCodec(PolicyTransportActorCommand::class, $repository);

    expect(fn () => new ActorAwareCommandCodec(PolicyTransportAnonymousCommand::class, $repository))
        ->toThrow(InvalidArgumentException::class, 'ActorAwareInterface')
        ->and(fn () => $codec->encode(new PolicyTransportAnonymousCommand(1)))
        ->toThrow(InvalidCommandPayloadException::class, 'cannot encode');
});

it('writes a tagged identity reference and restores the current repository actor', function (): void {
    $producerActor = new PolicyTransportIdentityActor(1);
    $currentActor = new PolicyTransportIdentityActor(1);
    $repository = new PolicyTransportActorRepository($currentActor);
    $serializer = new ActorCodecFixture($repository);

    $payload = $serializer->encode(
        new PolicyTransportActorCommand($producerActor, 42, ['one', 'two']),
    );
    $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    $restored = $serializer->decode($payload, PolicyTransportActorCommand::class);

    expect($decoded)->toBe([
        '__componenta_cqrs' => 2,
        'data' => [
            'actor' => identityActorReference($producerActor),
            'id' => 42,
            'tags' => ['one', 'two'],
        ],
    ])->and($restored->actor)->toBe($currentActor)
        ->and($restored->id)->toBe(42)
        ->and($restored->tags)->toBe(['one', 'two'])
        ->and($repository->requested)->toBe([$producerActor->uuid->toString()]);
});

it('round-trips Guest without repository lookup', function (): void {
    $repository = new PolicyTransportActorRepository(null);
    $serializer = new ActorCodecFixture($repository);

    $payload = $serializer->encode(new PolicyTransportActorCommand(new Guest(), 42));
    $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    $restored = $serializer->decode($payload, PolicyTransportActorCommand::class);

    expect($decoded['data']['actor'])->toBe(['type' => 'guest'])
        ->and($restored->actor)->toBeInstanceOf(Guest::class)
        ->and($repository->requested)->toBe([]);
});

it('rejects application-specific actors so a higher-priority serializer can own them', function (): void {
    $serializer = new ActorCodecFixture(new PolicyTransportActorRepository(null));

    expect(fn() => $serializer->encode(
        new PolicyTransportActorCommand(new stdClass(), 42),
    ))->toThrow(InvalidCommandPayloadException::class, 'application-specific codec');
});

it('fails closed when an identity actor cannot be restored', function (): void {
    $actor = new PolicyTransportIdentityActor(1);
    $serializer = new ActorCodecFixture(new PolicyTransportActorRepository(null));

    expect(fn() => $serializer->decode(actorAwarePayload([
        'actor' => identityActorReference($actor),
        'id' => 42,
        'tags' => [],
    ]), PolicyTransportActorCommand::class))
        ->toThrow(InvalidCommandPayloadException::class, 'was not found');
});

it('requires provider results to respect the return type and requested UUID', function (
    IdentityProviderInterface $provider,
    string $exception,
    ?string $message = null,
): void {
    $requested = new PolicyTransportIdentityActor(1);
    $serializer = new ActorCodecFixture($provider);

    expect(fn () => $serializer->decode(actorAwarePayload([
        'actor' => identityActorReference($requested),
        'id' => 42,
        'tags' => [],
    ]), PolicyTransportActorCommand::class))
        ->toThrow($exception, $message);
})->with([
    'non-identifiable result' => [
        new class () implements IdentityProviderInterface {
            public function findByUuid(UuidInterface $uuid): ?IdentityInterface
            {
                return new Guest();
            }
        },
        TypeError::class,
    ],
    'different identity' => [
        new PolicyTransportActorRepository(new PolicyTransportIdentityActor(2)),
        InvalidCommandPayloadException::class,
        'different identity',
    ],
]);

it('rejects a constructor that replaces the restored actor instance', function (): void {
    $actor = new PolicyTransportIdentityActor(1);
    $serializer = new ActorCodecFixture(
        new PolicyTransportActorRepository($actor),
    );

    expect(fn() => $serializer->decode(actorAwarePayload([
        'actor' => identityActorReference($actor),
    ]), PolicyTransportActorReplacingCommand::class))
        ->toThrow(InvalidCommandPayloadException::class, 'changed constructor-backed field "actor"');
});

it('rejects reconstruction that changes non-actor constructor-backed state', function (): void {
    $actor = new PolicyTransportIdentityActor(1);
    $serializer = new ActorCodecFixture(
        new PolicyTransportActorRepository($actor),
    );
    $payload = $serializer->encode(new PolicyTransportMutatingCommand($actor, 1));

    expect(fn() => $serializer->decode($payload, PolicyTransportMutatingCommand::class))
        ->toThrow(InvalidCommandPayloadException::class, 'changed constructor-backed field "id"');
});

it('rejects recursive arrays before unbounded recursion can exhaust the process', function (): void {
    $recursive = [];
    $recursive['self'] = &$recursive;
    $actor = new PolicyTransportIdentityActor(1);
    $serializer = new ActorCodecFixture(
        new PolicyTransportActorRepository($actor),
    );

    expect(fn() => $serializer->encode(new PolicyTransportNestedArrayCommand($actor, $recursive)))
        ->toThrow(InvalidCommandPayloadException::class, 'PHP reference');
});

it('rejects excessive payload nesting before command construction', function (): void {
    $actor = new PolicyTransportIdentityActor(1);
    $nested = 'leaf';

    for ($i = 0; $i < 70; ++$i) {
        $nested = [$nested];
    }

    PolicyTransportHydrationProbeCommand::$constructions = 0;
    $serializer = new ActorCodecFixture(
        new PolicyTransportActorRepository($actor),
    );

    expect(fn() => $serializer->decode(actorAwarePayload([
        'actor' => identityActorReference($actor),
        'data' => $nested,
    ]), PolicyTransportHydrationProbeCommand::class))
        ->toThrow(InvalidCommandPayloadException::class, 'maximum JSON nesting depth')
        ->and(PolicyTransportHydrationProbeCommand::$constructions)->toBe(0);
});

it('rejects malformed or obsolete actor-aware wire formats', function (
    mixed $payload,
    string $message,
): void {
    $actor = new PolicyTransportIdentityActor(1);
    $serializer = new ActorCodecFixture(
        new PolicyTransportActorRepository($actor),
    );
    $encoded = is_string($payload)
        ? $payload
        : json_encode($payload, JSON_THROW_ON_ERROR);

    expect(fn() => $serializer->decode($encoded, PolicyTransportActorCommand::class))
        ->toThrow(InvalidCommandPayloadException::class, $message);
})->with([
    'invalid JSON' => ['{', 'Failed to decode JSON'],
    'missing version envelope' => [[
        'actor' => ['type' => 'guest'],
        'id' => 42,
    ], 'must use the versioned envelope'],
    'obsolete version' => [[
        '__componenta_cqrs' => 1,
        'data' => [],
    ], 'Unsupported command payload version'],
    'extra envelope field' => [[
        '__componenta_cqrs' => 2,
        'data' => [],
        'extra' => true,
    ], 'Invalid versioned command payload envelope'],
    'uuid-only actor reference' => [[
        '__componenta_cqrs' => 2,
        'data' => [
            'actor' => (new PolicyTransportIdentityActor(1))->uuid->toString(),
            'id' => 42,
            'tags' => [],
        ],
    ], 'must be a tagged JSON object'],
    'unknown actor type' => [[
        '__componenta_cqrs' => 2,
        'data' => [
            'actor' => ['type' => 'system'],
            'id' => 42,
            'tags' => [],
        ],
    ], 'Unsupported actor reference type'],
]);

it('rejects malformed tagged actor references', function (
    mixed $actorReference,
    string $message,
): void {
    $serializer = new ActorCodecFixture(
        new PolicyTransportActorRepository(new PolicyTransportIdentityActor(1)),
    );

    expect(fn() => $serializer->decode(actorAwarePayload([
        'actor' => $actorReference,
        'id' => 42,
        'tags' => [],
    ]), PolicyTransportActorCommand::class))
        ->toThrow(InvalidCommandPayloadException::class, $message);
})->with([
    'guest extra state' => [['type' => 'guest', 'id' => 1], 'Guest actor reference'],
    'numeric actor type' => [['type' => 42], 'Unsupported actor reference type "42"'],
    'non-scalar actor type' => [['type' => ['guest']], 'Unsupported actor reference type "array"'],
    'identity misses uuid' => [['type' => 'identity'], 'Identity actor reference'],
    'identity numeric uuid' => [['type' => 'identity', 'uuid' => 1], 'Identity actor UUID must be a string'],
    'identity malformed uuid' => [[
        'type' => 'identity',
        'uuid' => 'not-a-uuid',
    ], 'not a valid UUID'],
    'identity extra state' => [[
        'type' => 'identity',
        'uuid' => (new PolicyTransportIdentityActor(1))->uuid->toString(),
        'role' => 'admin',
    ], 'Identity actor reference'],
]);

it('rejects executable and non-stored command shapes without invoking hooks', function (): void {
    $actor = new PolicyTransportIdentityActor(1);
    $serializer = new ActorCodecFixture(
        new PolicyTransportActorRepository($actor),
    );

    PolicyTransportHookedPropertyCommand::$reads = 0;

    expect(fn() => $serializer->encode(
        new PolicyTransportHookedPropertyCommand($actor, 'input'),
    ))->toThrow(InvalidCommandPayloadException::class, 'hooked or virtual property')
        ->and(PolicyTransportHookedPropertyCommand::$reads)->toBe(0);

    expect(fn() => $serializer->encode(
        new PolicyTransportCallableCommand($actor, 'strlen'),
    ))->toThrow(InvalidCommandPayloadException::class, 'executable callable constructor parameter');

    expect(fn() => $serializer->encode(
        new PolicyTransportPrivateStateCommand($actor, 'secret'),
    ))->toThrow(InvalidCommandPayloadException::class, 'to be public');
});


it('restores optional actor-aware command defaults without treating a missing actor or required field as optional', function (): void {
    $repository = new PolicyTransportActorRepository(null);
    $serializer = new ActorCodecFixture($repository);
    $restored = $serializer->decode(actorAwarePayload([
        'actor' => ['type' => 'guest'],
        'id' => 42,
    ]), PolicyTransportActorCommand::class);

    expect($restored->actor)->toBeInstanceOf(Guest::class)
        ->and($restored->id)->toBe(42)
        ->and($restored->tags)->toBe([])
        ->and(fn () => $serializer->decode(actorAwarePayload([
            'actor' => ['type' => 'guest'],
        ]), PolicyTransportActorCommand::class))->toThrow(InvalidCommandPayloadException::class, "Missing required parameter 'id'")
        ->and(fn () => $serializer->decode(actorAwarePayload([
            'id' => 42,
        ]), PolicyTransportActorCommand::class))->toThrow(InvalidCommandPayloadException::class, "Missing required parameter 'actor'")
        ->and($repository->requested)->toBe([]);
});

it('rejects unknown actor-aware command fields without consulting the actor repository', function (): void {
    $actor = new PolicyTransportIdentityActor(1);
    $repository = new PolicyTransportActorRepository($actor);
    $serializer = new ActorCodecFixture($repository);

    expect(fn () => $serializer->decode(actorAwarePayload([
        'actor' => identityActorReference($actor),
        'id' => 42,
        'administrator' => true,
    ]), PolicyTransportActorCommand::class))->toThrow(InvalidCommandPayloadException::class, 'unknown field(s): administrator')
        ->and($repository->requested)->toBe([]);
});

it('rejects out-of-range numeric state before actor resolution', function (): void {
    $actor = new PolicyTransportIdentityActor(1);
    $repository = new PolicyTransportActorRepository($actor);
    $serializer = new ActorCodecFixture($repository);
    $payload = sprintf(
        '{"__componenta_cqrs":2,"data":{"actor":{"type":"identity","uuid":"%s"},"id":%s}}',
        $actor->uuid->toString(),
        (string) PHP_INT_MAX . '0',
    );

    expect(fn () => $serializer->decode($payload, PolicyTransportActorCommand::class))
        ->toThrow(InvalidCommandPayloadException::class, 'integer outside the PHP integer range')
        ->and($repository->requested)->toBe([]);
});

it('validates ordinary command fields before consulting the actor repository', function (): void {
    $actor = new PolicyTransportIdentityActor(1);
    $repository = new PolicyTransportActorRepository($actor);
    $codec = new ActorAwareCommandCodec(PolicyTransportActorCommand::class, $repository);

    expect(fn () => $codec->decode(actorAwarePayload([
        'actor' => identityActorReference($actor),
        'id' => '42',
    ])))->toThrow(InvalidCommandPayloadException::class, 'must match int; string given')
        ->and($repository->requested)->toBe([]);
});
