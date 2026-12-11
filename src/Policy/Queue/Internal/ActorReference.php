<?php

declare(strict_types=1);

namespace Componenta\CQRS\Policy\Queue\Internal;

use Componenta\CQRS\Policy\Transport\ActorRepositoryInterface;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Queue\ObjectFieldCodecInterface;
use Componenta\Identity\IdentityInterface;
use Componenta\Identity\Uuid;
use Componenta\Policy\Actor\Guest;
use Override;
use Throwable;

/** @internal Policy owns the actor reference and its restoration. */
final readonly class ActorReference implements ObjectFieldCodecInterface
{
    public function __construct(private ActorRepositoryInterface $actors)
    {
    }

    /** @return array{type: 'guest'}|array{type: 'identity', uuid: string} */
    #[Override]
    public function encode(object $value): array
    {
        if ($value instanceof Guest) {
            return ['type' => 'guest'];
        }
        if ($value instanceof IdentityInterface) {
            return ['type' => 'identity', 'uuid' => $value->uuid->toString()];
        }

        throw new InvalidCommandPayloadException(sprintf(
            'Unsupported actor %s. Configure an application-specific codec for this actor kind.',
            $value::class,
        ));
    }

    #[Override]
    public function decode(mixed $value): object
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new InvalidCommandPayloadException('Serialized actor reference must be a tagged JSON object.');
        }

        $type = $value['type'] ?? null;
        if ($type === 'guest') {
            if ($value !== ['type' => 'guest']) {
                throw new InvalidCommandPayloadException('Guest actor reference must contain only the "type" discriminator.');
            }

            return new Guest();
        }

        if ($type !== 'identity') {
            throw new InvalidCommandPayloadException(sprintf(
                'Unsupported actor reference type "%s".',
                is_scalar($type) ? (string) $type : get_debug_type($type),
            ));
        }

        if (count($value) !== 2 || !array_key_exists('uuid', $value)) {
            throw new InvalidCommandPayloadException('Identity actor reference must contain exactly "type" and "uuid".');
        }
        if (!is_string($value['uuid'])) {
            throw new InvalidCommandPayloadException('Identity actor UUID must be a string.');
        }

        try {
            $uuid = Uuid::fromString($value['uuid']);
        } catch (Throwable $error) {
            throw new InvalidCommandPayloadException('Serialized actor reference is not a valid UUID.', previous: $error);
        }

        $actor = $this->actors->findByUuid($uuid);
        if ($actor === null) {
            throw new InvalidCommandPayloadException('Actor required by the command was not found.');
        }
        if (!$actor instanceof IdentityInterface) {
            throw new InvalidCommandPayloadException('Actor repository returned a non-identifiable actor.');
        }
        if (!$actor->uuid->equals($uuid)) {
            throw new InvalidCommandPayloadException('Actor repository returned a different identity.');
        }

        return $actor;
    }
}
