<?php

declare(strict_types=1);

use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\PolicyMiddleware;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Command\OperationResult;
use Componenta\CQRS\Policy\Queue\ActorAwareCommandCodec;
use Componenta\CQRS\Queue\Attribute\Async;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\ExecutionMode;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\CQRS\Tests\Fixture\FakeActor;
use Componenta\CQRS\Tests\Fixture\FakeContainer;
use Componenta\Identity\IdentityInterface;
use Componenta\Identity\IdentityProviderInterface;
use Componenta\Identity\UuidInterface;
use Componenta\Policy\Actor\ActorAwareInterface;
use Componenta\Policy\Actor\Guest;
use Componenta\Policy\Context\ContextInterface;
use Componenta\Policy\Exception\DenyReason;
use Componenta\Policy\PolicyEnforcer;
use Componenta\Policy\PolicyInterface;
use Componenta\Policy\Provider\ArrayPolicyProvider;
use Componenta\Queue\Codec\JsonMessageCodec;
use Componenta\Queue\Exception\DeliveryLostException;
use Componenta\Queue\FailureQuery;
use Componenta\Queue\FailureReason;
use Componenta\Queue\InMemory\InMemoryQueue;
use Componenta\Queue\MessageLimits;
use Componenta\Queue\ProcessingContext;
use Componenta\Queue\ProcessingResult;
use Componenta\Queue\PublisherInterface;
use Componenta\Queue\Redis\RedisQueue;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Queue\Worker;
use Componenta\Redis\Transport\PredisExecutor;
use PHPUnit\Framework\Assert;
use Predis\Client;
use Psr\Clock\ClockInterface;

#[Async('policy.content.update')]
final readonly class PolicyQueuedCommand implements ActorAwareInterface
{
    public function __construct(public object $actor, public int $id)
    {
    }
}

final class PolicyQueueActorRepository implements IdentityProviderInterface
{
    public array $requested = [];

    public function __construct(private ?IdentityInterface $actor)
    {
    }

    public function findByUuid(UuidInterface $uuid): ?IdentityInterface
    {
        $this->requested[] = $uuid->toString();

        return $this->actor;
    }
}

final class PolicyQueueGate implements PolicyInterface
{
    public bool $allowed = true;
    public array $actors = [];

    public function enforce(object $actor, ContextInterface $context): true | DenyReason
    {
        $this->actors[] = $actor;

        return $this->allowed ? true : new DenyReason('Access revoked');
    }
}

final class PolicyQueueTerminal implements OperationHandlerInterface
{
    public array $operations = [];

    public function __construct(private readonly ?Closure $beforeResult = null)
    {
    }

    public function handle(OperationInterface $operation): OperationInterface
    {
        if ($this->beforeResult !== null) {
            ($this->beforeResult)();
        }
        $this->operations[] = $operation;

        return $operation->withResult(new OperationResult('handled'));
    }
}

function policyQueueFixture(PolicyQueueActorRepository $actors, PolicyQueueGate $policy): array
{
    $wire = new JsonMessageCodec(new MessageLimits(4096, 16384, 2048, 8));
    $clock = new class implements ClockInterface {
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable('2026-01-01T00:00:00Z');
        }
    };
    $queue = new InMemoryQueue('default', $wire, $clock, 10_000, 3);
    $terminal = new PolicyQueueTerminal();
    [$bus, $commands] = policyQueueBus($actors, $policy, $queue->publisher(), $terminal);
    $worker = new Worker($queue->receiver(), $wire, new QueueCommandHandler($bus, $commands, 'default'), new NoRetryPolicy());

    return [$bus, $worker, $queue, $terminal];
}

function policyQueueBus(
    PolicyQueueActorRepository $actors,
    PolicyQueueGate $policy,
    PublisherInterface $publisher,
    PolicyQueueTerminal $terminal,
): array {
    $commands = new CommandRegistry([
        CommandRegistration::fromAttribute(
            PolicyQueuedCommand::class,
            new ActorAwareCommandCodec(PolicyQueuedCommand::class, $actors),
            new ContextHeaders(jsonAttributes: ['trace' => 'trace']),
        ),
    ]);
    $bus = new CommandBus($terminal, [
        new PolicyMiddleware(new PolicyEnforcer(new ArrayPolicyProvider(new FakeContainer(), [
            PolicyQueuedCommand::class => $policy,
        ]))),
        new EnqueueMiddleware($commands, ['default' => $publisher]),
    ]);

    return [$bus, $commands];
}

it('restores the current repository actor before the worker redispatches through policy', function (): void {
    $producerActor = new FakeActor(1);
    $currentActor = new FakeActor(1);
    $repository = new PolicyQueueActorRepository($currentActor);
    $policy = new PolicyQueueGate();
    [$bus, $worker, $queue, $terminal] = policyQueueFixture($repository, $policy);

    $operation = $bus->dispatch(new PolicyQueuedCommand($producerActor, 42), ['trace' => ['step' => 1]]);
    expect($operation->result)->toBeNull()->and($terminal->operations)->toBe([]);
    expect($worker->processOne())->toBe(ProcessingResult::Acknowledged)
        ->and($worker->processOne())->toBe(ProcessingResult::Idle)
        ->and($policy->actors)->toBe([$producerActor, $currentActor])
        ->and($repository->requested)->toBe([$producerActor->uuid->toString()])
        ->and($terminal->operations)->toHaveCount(1)
        ->and($queue->failures()->page(new FailureQuery(10))->items)->toBe([]);
    $received = $terminal->operations[0];
    expect($received->command->actor)->toBe($currentActor)
        ->and($received->command->id)->toBe(42)
        ->and($received->attributes['trace'])->toBe(['step' => 1])
        ->and($received->attributes[EnqueueMiddleware::ATTR_EXECUTION_MODE])->toBe(ExecutionMode::SYNC)
        ->and($received->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID])->toBe($operation->id->toString());
});

it('restores a reclaimed Redis Streams command and acknowledges it with the current worker', function (): void {
    $configuredPort = getenv('COMPONENTA_TEST_REDIS_PORT');
    if ($configuredPort === false || $configuredPort === '') {
        $this->markTestSkipped('Set COMPONENTA_TEST_REDIS_PORT to an isolated loopback Redis instance.');
    }
    $port = filter_var($configuredPort, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    Assert::assertIsInt($port);
    $parameters = ['host' => '127.0.0.1', 'port' => $port, 'timeout' => 2, 'read_write_timeout' => 2];
    $redis = new Client($parameters);
    $executor = new PredisExecutor($parameters);
    $prefix = 'componenta:cqrs-policy-test-' . bin2hex(random_bytes(8));
    $wire = new JsonMessageCodec(new MessageLimits(4096, 16384, 2048, 8));
    $visibilityTimeout = 100;
    $queue = new RedisQueue(
        $executor,
        'default',
        $wire,
        prefix: $prefix,
        visibilityTimeoutMilliseconds: $visibilityTimeout,
    );

    $senderActor = new FakeActor(1);
    $currentActor = new FakeActor(1);
    $repository = new PolicyQueueActorRepository($currentActor);
    $policy = new PolicyQueueGate();
    $previousDelivery = null;
    $terminal = new PolicyQueueTerminal(static function () use (&$previousDelivery): void {
        Assert::assertNotNull($previousDelivery);
        expect($previousDelivery->acknowledge(...))->toThrow(DeliveryLostException::class);
    });
    [$bus, $commands] = policyQueueBus($repository, $policy, $queue->publisher(), $terminal);

    $firstReceiver = $queue->receiver();
    $recoveryReceiver = $queue->receiver();
    $observer = $queue->receiver();
    try {
        $trace = ['step' => 1, 'sampled' => false, 'parent' => null, 'tags' => ['report', 2]];
        $queued = $bus->dispatch(new PolicyQueuedCommand($senderActor, 42), ['trace' => $trace]);
        expect($queued->result)->toBeNull()->and($terminal->operations)->toBe([]);
        $previousDelivery = $firstReceiver->receive();
        Assert::assertNotNull($previousDelivery);
        expect($previousDelivery->metadata()->deliveryCount)->toBe(1);

        $worker = new Worker($recoveryReceiver, $wire, new QueueCommandHandler($bus, $commands, 'default'), new NoRetryPolicy());
        expect($worker->processOne(3000))->toBe(ProcessingResult::Acknowledged)
            ->and($policy->actors)->toBe([$senderActor, $currentActor])
            ->and($repository->requested)->toBe([$senderActor->uuid->toString()])
            ->and($terminal->operations)->toHaveCount(1);

        $handled = $terminal->operations[0];
        $context = $handled->attributes[QueueCommandHandler::ATTR_PROCESSING_CONTEXT];
        expect($handled->command->actor)->toBe($currentActor)
            ->and($handled->command->id)->toBe(42)
            ->and($handled->attributes['trace'])->toBe($trace)
            ->and($handled->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID])->toBe($queued->id->toString())
            ->and($context)->toBeInstanceOf(ProcessingContext::class)
            ->and($context->metadata->deliveryCount)->toBe(2)
            ->and($context->metadata->retryCount)->toBe(0);
        // Wait beyond the lease of the recovered delivery to check that it was settled.
        expect($observer->receive(4 * $visibilityTimeout))->toBeNull();
    } finally {
        $firstReceiver->close();
        $recoveryReceiver->close();
        $observer->close();
        $executor->close();
        $keys = $redis->executeRaw(['KEYS', $prefix . ':*']);
        if ($keys !== []) {
            $redis->executeRaw(['DEL', ...$keys]);
        }
        $redis->disconnect();
    }
});

it('round-trips a guest command through the worker without repository lookup', function (): void {
    $repository = new PolicyQueueActorRepository(null);
    [$bus, $worker, , $terminal] = policyQueueFixture($repository, new PolicyQueueGate());

    $guest = new Guest();
    $bus->dispatch(new PolicyQueuedCommand($guest, 42));

    expect($worker->processOne())->toBe(ProcessingResult::Acknowledged)
        ->and($repository->requested)->toBe([])
        ->and($terminal->operations[0]->command->actor)->toBeInstanceOf(Guest::class)
        ->not->toBe($guest);
});

it('rejects the delivery without dispatch when an identity actor cannot be restored', function (): void {
    $actor = new FakeActor(1);
    $repository = new PolicyQueueActorRepository(null);
    $policy = new PolicyQueueGate();
    [$bus, $worker, $queue, $terminal] = policyQueueFixture($repository, $policy);
    $operation = $bus->dispatch(new PolicyQueuedCommand($actor, 42));

    expect($worker->processOne())->toBe(ProcessingResult::Failed)
        ->and($policy->actors)->toBe([$actor])
        ->and($repository->requested)->toBe([$actor->uuid->toString()])
        ->and($terminal->operations)->toBe([]);
    $failure = $queue->failures()->page(new FailureQuery(10))->items[0];
    expect($failure->messageId)->toBe($operation->id->toString())
        ->and($failure->reason)->toBe(FailureReason::Rejected);
});

it('reauthorizes an enqueued command against the current actor and never executes it after access is revoked', function (): void {
    $producerActor = new FakeActor(1);
    $currentActor = new FakeActor(1);
    $repository = new PolicyQueueActorRepository($currentActor);
    $policy = new PolicyQueueGate();
    [$bus, $worker, $queue, $terminal] = policyQueueFixture($repository, $policy);
    $operation = $bus->dispatch(new PolicyQueuedCommand($producerActor, 42));

    $policy->allowed = false;
    expect($worker->processOne())->toBe(ProcessingResult::Failed)
        ->and($worker->processOne())->toBe(ProcessingResult::Idle)
        ->and($policy->actors)->toBe([$producerActor, $currentActor])
        ->and($repository->requested)->toBe([$producerActor->uuid->toString()])
        ->and($terminal->operations)->toBe([]);
    $failures = $queue->failures()->page(new FailureQuery(10))->items;
    expect($failures)->toHaveCount(1)->and($failures[0]->messageId)->toBe($operation->id->toString());
});
