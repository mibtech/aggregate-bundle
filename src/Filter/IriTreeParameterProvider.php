<?php

namespace Mibtech\FoundryBundle\Filter;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\State\ParameterNotFound;
use ApiPlatform\State\ParameterProviderInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use Mibtech\FoundryBundle\Filter\Validator\FilterOperators;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Validates before the IRIs are resolved: the resolution turns `key[ne]=iri` into a plain list. */
final readonly class IriTreeParameterProvider implements ParameterProviderInterface
{
    public function __construct(
        private ParameterProviderInterface $iris,
        private ValidatorInterface $validator,
    ) {
    }

    public function provide(Parameter $parameter, array $parameters = [], array $context = []): Operation|Parameter|null
    {
        $value = $parameter->getValue();
        if (null !== $value && !$value instanceof ParameterNotFound) {
            $violations = $this->validator->startContext()->atPath((string) $parameter->getKey())->validate($value, new FilterOperators([]))->getViolations();
            if (\count($violations) > 0) {
                throw new ValidationException($violations);
            }
        }

        return $this->iris->provide($parameter, $parameters, $context);
    }
}
