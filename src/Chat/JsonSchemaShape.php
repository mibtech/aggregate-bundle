<?php

namespace Mibtech\FoundryBundle\Chat;

/**
 * JSON decoded to PHP arrays cannot tell an empty object from an empty list. A client tool's
 * schema can: it gives each object back its shape before the schema or a value is sent on.
 */
final class JsonSchemaShape
{
    private const array SCHEMA_MAPS = ['properties', 'patternProperties', 'definitions', '$defs', 'dependentSchemas'];
    private const array SCHEMA_VALUES = ['items', 'additionalProperties', 'additionalItems', 'contains', 'propertyNames', 'not', 'if', 'then', 'else', 'unevaluatedItems', 'unevaluatedProperties'];
    private const array SCHEMA_LISTS = ['anyOf', 'oneOf', 'allOf', 'prefixItems'];
    private const array COMPOSITIONS = ['allOf', 'anyOf', 'oneOf'];
    private const int MAX_DEPTH = 8;

    /**
     * @param array<array-key, mixed> $schema
     *
     * @return array<array-key, mixed>
     */
    public static function ofSchema(array $schema): array
    {
        foreach ($schema as $keyword => $value) {
            $schema[$keyword] = match (true) {
                \in_array($keyword, self::SCHEMA_MAPS, true) && \is_array($value) => [] === $value ? new \stdClass() : array_map(self::subSchema(...), $value),
                \in_array($keyword, self::SCHEMA_VALUES, true) => self::subSchema($value),
                \in_array($keyword, self::SCHEMA_LISTS, true) && \is_array($value) => array_map(self::subSchema(...), $value),
                default => $value,
            };
        }

        return $schema;
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @param array<array-key, mixed> $schema
     */
    public static function ofInput(array $arguments, array $schema): \stdClass
    {
        return (object) self::ofObject($arguments, self::flat($schema, $schema), $schema);
    }

    private static function subSchema(mixed $schema): mixed
    {
        if (!\is_array($schema)) {
            return $schema;
        }

        return [] === $schema ? new \stdClass() : self::ofSchema($schema);
    }

    /**
     * @param array<array-key, mixed> $schema
     * @param array<array-key, mixed> $root
     */
    private static function ofValue(mixed $value, array $schema, array $root): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        $flat = self::flat($schema, $root);
        $types = (array) ($flat['type'] ?? []);
        $object = \in_array('object', $types, true) || [] !== ($flat['properties'] ?? []) || \is_array($flat['additionalProperties'] ?? null);
        $list = \in_array('array', $types, true) || isset($flat['items']);

        if ([] === $value) {
            return $object && !$list ? new \stdClass() : $value;
        }
        if (!array_is_list($value) || $object && !$list) {
            return (object) self::ofObject($value, $flat, $root);
        }

        $items = \is_array($flat['items'] ?? null) ? $flat['items'] : [];

        return array_map(static fn (mixed $item): mixed => self::ofValue($item, $items, $root), $value);
    }

    /**
     * @param array<array-key, mixed> $value
     * @param array<array-key, mixed> $flat
     * @param array<array-key, mixed> $root
     *
     * @return array<array-key, mixed>
     */
    private static function ofObject(array $value, array $flat, array $root): array
    {
        $properties = \is_array($flat['properties'] ?? null) ? $flat['properties'] : [];
        $additional = \is_array($flat['additionalProperties'] ?? null) ? $flat['additionalProperties'] : [];

        $shaped = [];
        foreach ($value as $key => $item) {
            $shaped[$key] = self::ofValue($item, \is_array($properties[$key] ?? null) ? $properties[$key] : $additional, $root);
        }

        return $shaped;
    }

    /**
     * The schema a value is checked against: a local $ref followed and the branches of
     * allOf/anyOf/oneOf merged, so a nullable or composed object is still known as an object.
     *
     * @param array<array-key, mixed> $schema
     * @param array<array-key, mixed> $root
     *
     * @return array<array-key, mixed>
     */
    private static function flat(array $schema, array $root, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [];
        }
        if (\is_string($schema['$ref'] ?? null)) {
            $schema = self::flat(self::resolve($schema['$ref'], $root), $root, $depth + 1) + $schema;
        }

        foreach (self::COMPOSITIONS as $composition) {
            foreach (\is_array($schema[$composition] ?? null) ? $schema[$composition] : [] as $branch) {
                if (!\is_array($branch)) {
                    continue;
                }
                $merged = self::flat($branch, $root, $depth + 1);
                $schema['type'] = array_values(array_unique([...(array) ($schema['type'] ?? []), ...(array) ($merged['type'] ?? [])]));
                $schema['properties'] = (\is_array($schema['properties'] ?? null) ? $schema['properties'] : []) + (\is_array($merged['properties'] ?? null) ? $merged['properties'] : []);
                $schema['items'] ??= $merged['items'] ?? null;
                $schema['additionalProperties'] ??= $merged['additionalProperties'] ?? null;
            }
        }

        return array_filter($schema, static fn (mixed $value): bool => null !== $value);
    }

    /**
     * @param array<array-key, mixed> $root
     *
     * @return array<array-key, mixed>
     */
    private static function resolve(string $reference, array $root): array
    {
        if (!str_starts_with($reference, '#/')) {
            return [];
        }

        $node = $root;
        foreach (explode('/', substr($reference, 2)) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
            if (!\is_array($node[$segment] ?? null)) {
                return [];
            }
            $node = $node[$segment];
        }

        return $node;
    }
}
