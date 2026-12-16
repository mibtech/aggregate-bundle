# aggregate-bundle

Aggregate endpoints for API Platform resources: `GET /{resource}/aggregate` groups the rows the collection serves and returns counts, sums, averages, minimums, maximums and distinct counts per group, with totals.

Requires PHP 8.5, Symfony 8.1, API Platform 5 with Doctrine ORM 3, and PostgreSQL (the queries use `date_trunc` and window functions).

## Install

```bash
composer require mibtech/aggregate-bundle
```

Flex has no recipe for it: add the bundle to `config/bundles.php` if it is not there.

```php
Mibtech\AggregateBundle\MibtechAggregateBundle::class => ['all' => true],
```

The bundle registers its translations and its DQL functions (`DATE_TRUNC`, `COUNT_OVER`, `SUM_OVER`, `MIN_OVER`, `MAX_OVER`) itself. The functions reach a single default entity manager only; with several, register them on each in your Doctrine config.

## Use

Mark an entity that has a `GetCollection`:

```php
#[Aggregatable(groupBy: ['status', 'orderedAt', 'customer', 'customer.country'], measures: ['amount', 'quantity'])]
#[GetCollection(security: "is_granted('ROLE_USER')", parameters: ['status' => new QueryParameter(filter: new ExactFilter())])]
class Order
```

- `groupBy`: the fields a call may group by, including to-one paths. Left out (`null`), it is derived from the served string, boolean, enum and date fields and owning to-one relations. A path such as `customer.country` needs the list to declare the `customer:ref` group, and may read only the fields of that group.
- `measures`: the numeric fields that `sum`, `avg`, `min` and `max` accept.
- `dayWindow`: when set, grouping a date by day needs both date bounds, at most that many days apart.

The aggregate operation is cloned from the class's shortest collection without URI variables, so its security, filters, formats and Doctrine query extensions apply; sorting parameters are dropped. A field under `ApiProperty(security: ...)`, on the root or on any record of a path, is accepted only for a caller who may read it; an expression that needs `object` denies it. A declaration the rules refuse (a to-many path, a text or unique column, a composite identifier, a filter that crosses a to-many relation) fails when the metadata is built.

## Example

A call takes `groupBy[]`, `interval[<date>]=day|week|month|quarter|year`, `sum[]`, `avg[]`, `min[]`, `max[]`, `distinct[]`, `order[<key>|<field>.<function>]=asc|desc`, the collection's filters, and `page`/`itemsPerPage` (at most 100).

`GET /orders/aggregate?groupBy[]=customer&sum[]=amount`

```json
{
  "@type": "Collection",
  "totalItems": 2,
  "member": [
    {"@type": "Aggregate", "customer": {"@id": "/customers/1", "@type": "Customer", "name": "Acme"}, "count": 3, "amount": {"sum": "180.00"}},
    {"@type": "Aggregate", "customer": null, "count": 1, "amount": {"sum": "5.00"}}
  ],
  "totals": {"count": 4, "amount": {"sum": "185.00"}}
}
```

A relation key shows the related record in its `<snake_case short name>:ref` group (`customer:ref` here) when the list declares that group, and its IRI alone otherwise. The record is read through its own collection's Doctrine query extensions; one they leave out is shown as its IRI alone. Decimals are strings at the column's scale. An undeclared field answers 422 with a message from the `aggregate` translation domain. The OpenAPI document describes each aggregate response.

## Extension points

A service implementing one of the first two is tagged by autoconfiguration; the third marks a filter class.

| Interface | Use |
|---|---|
| `FieldPolicyInterface` | Fields never shown as a key or measure (such as personal data), classes never reached through a path, fields left out of a derived `groupBy`. |
| `GroupByExpanderInterface` | Adds the keys a declared key implies, such as the parents of a relation. |
| `RowPreservingFilterInterface` | Marks a filter that never multiplies rows, so it may cross a to-many relation. |

## License

MIT
