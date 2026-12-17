<?php

namespace Mibtech\FoundryBundle\Filter;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use ApiPlatform\State\ParameterProviderInterface;
use Symfony\Component\ExpressionLanguage\SyntaxError;

final readonly class SearchParameterProvider implements ParameterProviderInterface
{
    public function __construct(
        private PropertyMetadataFactoryInterface $propertyMetadata,
        private ?ResourceAccessCheckerInterface $access = null,
    ) {
    }

    public function provide(Parameter $parameter, array $parameters = [], array $context = []): ?Operation
    {
        $operation = $context['operation'];
        \assert($operation instanceof Operation);
        $class = $operation->getClass();
        \assert(null !== $class);

        $allowed = array_values(array_filter($parameter->getProperties() ?? [], fn (string $field): bool => $this->mayRead($class, $field)));
        $narrowed = [] === $allowed ? $parameter->withFilter(new MatchNothingFilter()) : $parameter->withProperties($allowed);
        // On API Platform 5.0, ParameterProvider keeps its own Parameters list, so the narrowed parameter goes into that list.
        $operation->getParameters()?->add((string) $parameter->getKey(), $narrowed);

        return null;
    }

    private function mayRead(string $class, string $field): bool
    {
        $security = $this->propertyMetadata->create($class, $field)->getSecurity();
        if (null === $security || null === $this->access) {
            return true;
        }
        try {
            return $this->access->isGranted($class, (string) $security, ['property' => $field, 'object' => null]);
        } catch (\RuntimeException|SyntaxError) {
            // A rule that needs the record (`object`) cannot be decided for a search over all of them.
            return false;
        }
    }
}
