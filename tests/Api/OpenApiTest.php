<?php

namespace Mibtech\FoundryBundle\Tests\Api;

use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Customer;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Order;
use Mibtech\FoundryBundle\Tests\Fixtures\Entity\Region;
use PHPUnit\Framework\Attributes\DataProvider;

final class OpenApiTest extends FoundryApiTestCase
{
    public function testEveryAggregateDocumentsTheFieldsItsParametersAccept(): void
    {
        $document = self::document();
        self::assertArrayHasKey('HydraCollectionBaseSchema', $document['components']['schemas']);
        $aggregates = array_filter($document['paths'], static fn (string $path): bool => str_ends_with($path, '/aggregate'), \ARRAY_FILTER_USE_KEY);
        self::assertSame(['/customers/aggregate', '/orders/aggregate', '/products/aggregate', '/visits/aggregate'], array_keys($aggregates), 'one aggregate per class, beside its shortest collection');

        foreach ($aggregates as $path => $item) {
            $accepted = [];
            foreach ($item['get']['parameters'] as $parameter) {
                $accepted[$parameter['name']] = $parameter['schema']['items']['enum'] ?? [];
            }
            self::assertArrayNotHasKey('order[orderedAt]', $accepted, 'the collection\'s sort parameters are dropped');
            $functionFields = array_values(array_unique(array_merge($accepted['sum[]'], $accepted['avg[]'], $accepted['min[]'], $accepted['max[]'], $accepted['distinct[]'])));
            $documented = self::responseSchema($item)['properties'];

            self::assertEqualsCanonicalizing(['@type', 'count', ...array_unique([...$accepted['groupBy[]'], ...$functionFields])], array_keys($documented['member']['items']['properties']), $path);
            self::assertEqualsCanonicalizing(['count', ...$functionFields], array_keys($documented['totals']['properties']), $path);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function documentedBodies(): iterable
    {
        yield 'root, without totals' => ['/orders/aggregate'];
        yield 'relation key with its null group' => ['/orders/aggregate?groupBy[]=customer'];
        yield 'a key through a relation' => ['/orders/aggregate?groupBy[]=customer.region&groupBy[]=customer.country'];
        yield 'date key' => ['/orders/aggregate?groupBy[]=orderedAt&interval[orderedAt]=month'];
        yield 'a date as a figure, distinct beside a key' => ['/orders/aggregate?groupBy[]=status&min[]=orderedAt&max[]=orderedAt&distinct[]=customer'];
        yield 'every function on money and integers' => ['/orders/aggregate?groupBy[]=status&sum[]=amount&avg[]=amount&min[]=amount&max[]=amount&sum[]=quantity&avg[]=quantity'];
    }

    #[DataProvider('documentedBodies')]
    public function testEveryBodyMatchesItsDocumentedSchema(string $uri): void
    {
        $region = new Region('North');
        $customer = new Customer('Acme', 'MA', $region);
        self::persist($region, $customer,
            new Order($customer, 'open', new \DateTimeImmutable('2026-03-01 10:00:00'), '10.50', 2),
            new Order($customer, 'open', new \DateTimeImmutable('2026-04-01 10:00:00'), '4.00', 3),
            new Order(null, 'closed', null, null, null));

        $body = self::get($uri);

        self::assertNotEmpty($body['member']);
        $path = (string) parse_url($uri, \PHP_URL_PATH);
        self::assertSame([], self::mismatches(self::responseSchema(self::document()['paths'][$path]), array_intersect_key($body, ['member' => true, 'totals' => true]), '$'));
    }

    /** @return array<string, mixed> */
    private static function document(): array
    {
        return self::createClient()->request('GET', '/docs.jsonopenapi', ['headers' => ['Accept' => 'application/vnd.openapi+json']])->toArray();
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    private static function responseSchema(array $item): array
    {
        return $item['get']['responses']['200']['content']['application/ld+json']['schema']['allOf'][1];
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    private static function mismatches(array $schema, mixed $value, string $at): array
    {
        if (isset($schema['anyOf'])) {
            foreach ($schema['anyOf'] as $option) {
                if ([] === self::mismatches($option, $value, $at)) {
                    return [];
                }
            }

            return [\sprintf('%s = %s matches no documented option', $at, json_encode($value))];
        }
        $type = self::jsonType($value);
        $types = (array) ($schema['type'] ?? []);
        if ([] !== $types && !\in_array($type, $types, true) && !('integer' === $type && \in_array('number', $types, true))) {
            return [\sprintf('%s is %s, documented %s', $at, $type, implode('|', $types))];
        }
        if (isset($schema['enum']) && !\in_array($value, $schema['enum'], true)) {
            return [\sprintf('%s = %s is outside its enum', $at, json_encode($value))];
        }
        $format = ['date' => '/^\d{4}-\d{2}-\d{2}$/', 'date-time' => '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/'][$schema['format'] ?? ''] ?? null;
        if (\is_string($value) && null !== $format && 1 !== preg_match($format, $value)) {
            return [\sprintf('%s = %s is not a %s', $at, $value, $schema['format'])];
        }
        if ('array' === $type) {
            return array_merge([], ...array_map(static fn (int $i): array => self::mismatches($schema['items'] ?? [], $value[$i], $at.'['.$i.']'), array_keys($value)));
        }
        if ('object' !== $type) {
            return [];
        }
        $errors = array_map(static fn (string $key): string => $at.'.'.$key.' is missing', array_values(array_diff($schema['required'] ?? [], array_keys($value))));
        foreach ($value as $key => $child) {
            if (isset($schema['properties'][$key])) {
                array_push($errors, ...self::mismatches($schema['properties'][$key], $child, $at.'.'.$key));
            } elseif (false === ($schema['additionalProperties'] ?? true)) {
                $errors[] = $at.'.'.$key.' is not documented';
            }
        }

        return $errors;
    }

    private static function jsonType(mixed $value): string
    {
        return match (true) {
            null === $value => 'null',
            \is_bool($value) => 'boolean',
            \is_int($value) => 'integer',
            \is_float($value) => 'number',
            \is_string($value) => 'string',
            \is_array($value) && array_is_list($value) => 'array',
            default => 'object',
        };
    }
}
