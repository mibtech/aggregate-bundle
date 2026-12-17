<?php

namespace Mibtech\FoundryBundle\Sensitivity;

use Mibtech\FoundryBundle\Sensitivity\Attribute\Sensitive;

final class SensitiveFieldResolver
{
    /** @var array<class-string, array<string, Treatment>> */
    private array $cache = [];

    /**
     * Keyed on immutable class metadata, never on caller permissions, so the
     * cache is safe to outlive a request.
     *
     * @param class-string $class
     *
     * @return array<string, Treatment> property name => treatment
     */
    public function forClass(string $class): array
    {
        return $this->cache[$class] ??= self::scan($class);
    }

    /**
     * @param class-string $class
     *
     * @return array<string, Treatment>
     */
    private static function scan(string $class): array
    {
        $reflection = new \ReflectionClass($class);

        $out = [];
        foreach ($reflection->getProperties() as $property) {
            $attributes = $property->getAttributes(Sensitive::class);
            if ([] !== $attributes) {
                $out[$property->getName()] = $attributes[0]->newInstance()->treatment;
            }
        }

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $attributes = $method->getAttributes(Sensitive::class);
            if ([] === $attributes) {
                continue;
            }

            $key = self::propertyName($method->getName());
            if (null === $key || $method->getNumberOfRequiredParameters() > 0) {
                throw new \LogicException(\sprintf('#[Sensitive] on %s::%s() would have no effect: it must be a parameterless get/has/is accessor. A silently ignored treatment would leak the field.', $class, $method->getName()));
            }

            $out[$key] ??= $attributes[0]->newInstance()->treatment;
        }

        return $out;
    }

    private static function propertyName(string $method): ?string
    {
        foreach (['get' => 3, 'has' => 3, 'is' => 2] as $prefix => $length) {
            if (str_starts_with($method, $prefix) && \strlen($method) > $length) {
                return lcfirst(substr($method, $length));
            }
        }

        return null;
    }
}
