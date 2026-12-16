<?php

namespace Mibtech\AggregateBundle\Aggregate;

use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Response;

final class AggregateResponseSchema
{
    private const string DESCRIPTION = 'One row per group: its keys, its count and the figures asked; totals over every group when the call groups.';

    public static function response(AggregateDeclaration $declaration): Response
    {
        return new Response(self::DESCRIPTION, new \ArrayObject([
            'application/ld+json' => new MediaType(new \ArrayObject(self::schema($declaration))),
        ]));
    }

    /** @return array<string, mixed> */
    private static function schema(AggregateDeclaration $declaration): array
    {
        return [
            'allOf' => [
                ['$ref' => '#/components/schemas/HydraCollectionBaseSchema'],
                [
                    'type' => 'object',
                    'required' => ['member'],
                    'properties' => [
                        'member' => ['type' => 'array', 'items' => self::row($declaration)],
                        'totals' => self::totals($declaration),
                    ],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function row(AggregateDeclaration $declaration): array
    {
        $properties = ['@type' => ['type' => 'string', 'enum' => ['Aggregate']]];
        foreach ($declaration->groupBy as $field => $kind) {
            $properties[$field] = self::key($kind);
        }
        $properties['count'] = self::count();
        foreach (self::figures($declaration) as $field => $figures) {
            $properties[$field] = isset($properties[$field]) ? ['anyOf' => [$properties[$field], $figures]] : $figures;
        }

        return ['type' => 'object', 'required' => ['@type', 'count'], 'properties' => $properties, 'additionalProperties' => false];
    }

    /** @return array<string, mixed> */
    private static function totals(AggregateDeclaration $declaration): array
    {
        return ['type' => 'object', 'required' => ['count'], 'properties' => ['count' => self::count()] + self::figures($declaration), 'additionalProperties' => false];
    }

    /** @return array<string, mixed> */
    private static function key(GroupKind $kind): array
    {
        return match ($kind) {
            GroupKind::Date => ['type' => ['string', 'null'], 'format' => 'date'],
            GroupKind::Relation => ['anyOf' => [
                ['type' => 'object', 'required' => ['@id'], 'properties' => ['@id' => ['type' => 'string', 'format' => 'iri-reference']]],
                ['type' => 'string', 'format' => 'iri-reference'],
                ['type' => 'null'],
            ]],
            GroupKind::Scalar => ['type' => ['string', 'number', 'boolean', 'null']],
        };
    }

    /** @return array<string, mixed> */
    private static function count(): array
    {
        return ['type' => 'integer', 'minimum' => 0];
    }

    /** @return array<string, array<string, mixed>> */
    private static function figures(AggregateDeclaration $declaration): array
    {
        $figures = [];
        foreach (AggregateFunction::ASKABLE as $function) {
            foreach ($declaration->acceptedFor($function) as $field) {
                $figures[$field] ??= ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
                $figures[$field]['properties'][$function->value] = self::value($declaration, $function, $field);
            }
        }

        return $figures;
    }

    /** @return array<string, mixed> */
    private static function value(AggregateDeclaration $declaration, AggregateFunction $function, string $field): array
    {
        return match ($declaration->valueType($function, $field)) {
            AggregateValueType::Count => ['type' => 'integer', 'minimum' => 0],
            AggregateValueType::DateTime => ['type' => ['string', 'null'], 'format' => 'date-time'],
            AggregateValueType::Decimal => ['type' => ['string', 'null']],
            AggregateValueType::Integer => ['type' => ['integer', 'null']],
        };
    }
}
