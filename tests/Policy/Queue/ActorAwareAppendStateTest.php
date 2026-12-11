<?php

declare(strict_types=1);

use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Tests\Support\ActorCodecFixture;
use Componenta\Identity\IdentityInterface;
use Componenta\Identity\IdentityProviderInterface;
use Componenta\Identity\UuidInterface;
use Componenta\Policy\Actor\ActorAwareInterface;
use Componenta\Policy\Actor\Guest;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\Queue\PublisherInterface;

function actorAppendStateSerializer(): ActorCodecFixture
{
    return new ActorCodecFixture(new class () implements IdentityProviderInterface {
        public function findByUuid(UuidInterface $uuid): ?IdentityInterface
        {
            throw new LogicException('A Guest must not require actor lookup.');
        }
    });
}

final readonly class ActorAppendStateCommand implements ActorAwareInterface
{
    public function __construct(public object $actor, public array $data)
    {
    }
}

it('rejects lost array append state before sending or executing an actor-aware JSON command', function (array $values, int $removed, int $next): void {
    unset($values[$removed]);
    $command = new ActorAppendStateCommand(new Guest(), ['items' => $values]);
    $publisher = $this->createMock(PublisherInterface::class);
    $publisher->expects($this->never())->method('publish');
    $terminal = new class () implements OperationHandlerInterface {
        public int $calls = 0;

        public function handle(OperationInterface $operation): OperationInterface
        {
            ++$this->calls;
            return $operation;
        }
    };
    $bus = new CommandBus($terminal, [(actorAppendStateSerializer())->enqueue($command, $publisher)]);

    expect(fn () => $bus->dispatch($command))
        ->toThrow(InvalidCommandPayloadException::class, 'JSON encoding changed command state');
    expect($terminal->calls)->toBe(0);
    $unchanged = $command->data['items'];
    $unchanged[] = 'next';
    expect(array_key_last($unchanged))->toBe($next);
})->with([
    'removed tail' => [['kept', 'removed'], 1, 2],
    'emptied array' => [['removed'], 0, 1],
    'negative indices' => [[-5 => 'kept', -4 => 'removed'], -4, -3],
    'removed maximum index' => [[0 => 'kept', PHP_INT_MAX => 'removed'], PHP_INT_MAX, PHP_INT_MAX],
]);

it('preserves representable array append behaviour in actor-aware JSON commands', function (array $values, int $next): void {
    $serializer = actorAppendStateSerializer();
    $command = new ActorAppendStateCommand(new Guest(), ['items' => $values]);
    $restored = $serializer->decode($serializer->encode($command), $command::class);
    expect($restored->data)->toBe(['items' => $values]);
    $original = $command->data['items'];
    $received = $restored->data['items'];
    $original[] = 'next';
    $received[] = 'next';

    expect(array_key_last($original))->toBe($next)
        ->and(array_key_last($received))->toBe($next);
})->with([
    'list' => [['kept'], 1],
    'sparse array' => [[2 => 'kept', 8 => 'last'], 9],
    'negative index' => [[-5 => 'kept'], -4],
]);

it('preserves an occupied maximum index in an actor-aware command without probing past the array limit', function (): void {
    $serializer = actorAppendStateSerializer();
    $command = new ActorAppendStateCommand(new Guest(), [PHP_INT_MAX => 'kept']);
    $restored = $serializer->decode($serializer->encode($command), $command::class);
    expect($restored->data)->toBe([PHP_INT_MAX => 'kept']);
    expect(static function () use ($restored): void {
        $values = $restored->data;
        $values[] = 'next';
    })->toThrow(Error::class, 'Cannot add element');
});

final class ActorReconstructedAppendStateCommand implements ActorAwareInterface
{
    public function __construct(public object $actor, public array $data)
    {
        $this->data[] = 'temporary';
        unset($this->data[array_key_last($this->data)]);
    }
}

it('rejects actor-aware command reconstruction that changes only the next array index', function (): void {
    $payload = '{"__componenta_cqrs":2,"data":{"actor":{"type":"guest"},"data":["kept"]}}';

    expect(fn () => (actorAppendStateSerializer())->decode($payload, ActorReconstructedAppendStateCommand::class))
        ->toThrow(InvalidCommandPayloadException::class, 'changed constructor-backed field');
});
