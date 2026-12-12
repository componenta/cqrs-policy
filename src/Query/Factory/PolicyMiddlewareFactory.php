<?php

declare(strict_types=1);

namespace Componenta\CQRS\Query\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\Query\Middleware\PolicyMiddleware;
use Componenta\CQRS\Resolver\ActionIdResolver;
use Componenta\CQRS\Resolver\ActionIdResolverInterface;
use Componenta\Policy\PolicyEnforcer;

final class PolicyMiddlewareFactory
{
    public function __invoke(ContainerValue $container): PolicyMiddleware
    {
        $resolver = $container->findService(ActionIdResolverInterface::class) ?? new ActionIdResolver();

        return new PolicyMiddleware(
            enforcer: $container->service(PolicyEnforcer::class),
            resolver: $resolver,
        );
    }
}
