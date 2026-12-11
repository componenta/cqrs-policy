# Componenta CQRS Policy

Policy middleware integration for `componenta/cqrs` and `componenta/policy`.

## Compatibility

Version 4.1 supports CQRS 4 or 5, Config 3 or 4, and Policy 3 or 4. The PHP runtime
floor remains 8.4. This update expands dependency compatibility without changing
middleware APIs, actor selection, context propagation or serialization formats.

The CQRS 5 / Config 4 / Policy 4 integration is verified with source registrations
and the shared application build. Policy evaluation and actor-aware serialization
remain runtime operations; this package does not depend on App or add a builder.

```bash
composer require componenta/cqrs-policy
```

Register the core providers:

```php
return [
    new Componenta\CQRS\ConfigProvider(),
    new Componenta\Policy\ConfigProvider(),
    new Componenta\CQRS\Policy\ConfigProvider(),
];
```

The policy provider registers middleware **services**, but does not insert them into the CQRS pipelines because middleware composition and ordering belong to the application. Add the command and/or query middleware explicitly where policy enforcement is required:

```php
use Componenta\CQRS\ConfigKey;

return [
    ConfigKey::COMMAND_MIDDLEWARES => [
        Componenta\CQRS\Command\Middleware\PolicyMiddleware::class,
    ],
    ConfigKey::QUERY_MIDDLEWARES => [
        Componenta\CQRS\Query\Middleware\PolicyMiddleware::class,
    ],
];
```

The core package exposes:

- `Componenta\CQRS\Command\Middleware\PolicyMiddleware`
- `Componenta\CQRS\Query\Middleware\PolicyMiddleware`

The synchronous policy integration is self-contained. Install `componenta/cqrs-queue` when registering actor-aware queued commands.

## CQRS actors

Commands and queries use one actor model:

```text
message implements ActorAwareInterface -> message actor object
message does not implement it           -> Guest
```

CQRS policy resolves the actor only from the message itself. When the message does not explicitly carry an actor, policy evaluation uses `Guest`. This keeps synchronous, nested, replayed, CLI, and transported execution on the same explicit contract.

```php
use Componenta\Policy\Actor\ActorAwareInterface;

final readonly class PublishPostCommand implements ActorAwareInterface
{
    public function __construct(
        public object $actor,
        public int $postId,
    ) {}
}
```

```php
use Componenta\Policy\Actor\ActorAwareInterface;

final readonly class GetMyOrders implements ActorAwareInterface
{
    public function __construct(
        public object $actor,
    ) {}
}
```

`ActorAwareInterface::$actor` is intentionally `object`, matching `PolicyEnforcer` and `PolicyInterface`. There is no universal composite actor interface. Domain subjects implement only the capabilities their policies require.

`Guest` is the built-in anonymous policy actor. A public query can simply omit `ActorAwareInterface` and use an explicit `#[Allow]` policy. A protected query without an explicit actor is evaluated as Guest and is denied normally by permission/role/owner policies.

`ATTR_SKIP_POLICY` remains only a trusted technical escape hatch. It is not an authentication mechanism.

## Asynchronous actor-aware commands

Install `componenta/cqrs-queue` 1.1 or later for queued commands. Register each
command with its own message type, destination and codec. The class to restore
comes from the trusted registration.

```php
use Componenta\CQRS\Policy\Queue\ActorAwareCommandCodec;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\Queue\MessageType;

$registration = new CommandRegistration(
    PublishArticle::class,
    new MessageType('article.publish', 1),
    'articles',
    new ActorAwareCommandCodec(PublishArticle::class, $actorProvider),
    new ContextHeaders(['trace_id' => 'trace']),
);
```

The provider implements `Componenta\Identity\IdentityProviderInterface`.
Its `findByUuid()` method returns the current identity or `null`. Compose the
registration with `EnqueueMiddleware` for publishers and `QueueCommandHandler`
for the worker. Place `PolicyMiddleware` in the worker's command pipeline so
the restored actor is evaluated for the current action. Middleware order can
also authorize before publication where the application requires it.

An actor-aware command implements `ActorAwareInterface` and exposes a public
stored constructor-backed `actor` field. Guest is encoded as `{"type":"guest"}`
and restored without calling the identity provider. Identity actors are
encoded as `{"type":"identity","uuid":"…"}`. Restoration verifies the returned
identity's UUID and checks that the command retains the exact restored actor
object.
The ordinary command state goes through the shared JSON codec and its lossless
constructor reconstruction checks. An application can register a custom
`CommandCodecInterface` for other actor or command formats.

The actor UUID is a persistence reference. Use a protected queue and keep the
authorization middleware active on consumption. See the [CQRS Queue migration
guide](https://github.com/componenta/cqrs-queue#retry-failure-and-migration)
to move existing producers and drain their former destinations.

## Middleware placement

Command middleware order is application configuration; `cqrs-policy` does not force its position relative to event, transport, lock, retry, transaction, or custom middleware.

Placing command policy outside infrastructure side effects is a common choice when those effects should occur only for authorized commands. For example:

```text
PolicyMiddleware
  EnqueueMiddleware
    handler
```

authorizes before enqueue, while:

```text
EnqueueMiddleware
  PolicyMiddleware
    handler
```

queues first and performs policy evaluation only when the command later reaches synchronous execution, such as worker redispatch. Both are valid pipeline topologies; the application chooses which boundary is authoritative.

The same principle applies to events, locking, retry, and transactions. Their placement changes behavior and must be selected deliberately by application configuration.

`ATTR_SKIP_POLICY` remains a trusted application-controlled dispatch flag and is never transported by the Queue context allowlist.
