<?php

namespace Mibtech\FoundryBundle\Filter;

use ApiPlatform\Doctrine\Orm\State\Options;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\State\ParameterProviderInterface;
use ApiPlatform\State\Util\StateOptionsTrait;
use Mibtech\FoundryBundle\Security\FieldReadAccess;

final readonly class SearchParameterProvider implements ParameterProviderInterface
{
    use StateOptionsTrait;

    public function __construct(private FieldReadAccess $readAccess)
    {
    }

    public function provide(Parameter $parameter, array $parameters = [], array $context = []): ?Operation
    {
        $operation = $context['operation'];
        \assert($operation instanceof Operation);
        // A resource read through `stateOptions` is searched on its entity, as API Platform's Doctrine filters do.
        $class = $this->getStateOptionsClass($operation, $operation->getClass(), Options::class);
        \assert(null !== $class && class_exists($class));

        $allowed = array_values(array_filter($parameter->getProperties() ?? [], fn (string $field): bool => $this->readAccess->mayRead($class, $field)));
        $narrowed = [] === $allowed ? $parameter->withFilter(new MatchNothingFilter()) : $parameter->withProperties($allowed);
        // On API Platform 5.0, ParameterProvider keeps its own Parameters list, so the narrowed parameter goes into that list.
        $operation->getParameters()?->add((string) $parameter->getKey(), $narrowed);

        return null;
    }
}
