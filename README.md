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

The bundle registers its DQL functions (`DATE_TRUNC`, `COUNT_OVER`, `SUM_OVER`, `MIN_OVER`, `MAX_OVER`) and its translations itself.

## Use

Mark an entity that has a `GetCollection`:

```php
#[Aggregatable(groupBy: ['status', 'orderedAt', 'customer', 'customer.country'], measures: ['amount', 'quantity'])]
#[GetCollection(security: "is_granted('ROLE_USER')", parameters: ['status' => new QueryParameter(filter: new ExactFilter())])]
class Order
```

- `groupBy`: the fields a call may group by, including to-one paths. Left out (`null`), it is derived from the served string, boolean, enum and date fields and to-one relations.
- `measures`: the numeric fields that `sum`, `avg`, `min` and `max` accept.
- `dayWindow`: when set, grouping a date by day needs both date bounds, at most that many days apart.

The aggregate operation is cloned from the collection, so its security, filters, formats and Doctrine query extensions apply. Sorting parameters are dropped. A declaration the rules refuse (a to-many path, a text or unique column, a filter that crosses a to-many relation) fails when the metadata is built.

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

A related record is shown with its `<snake_case short name>:ref` serialization group (`customer:ref` here). Decimals are strings at the column's scale. An undeclared field answers 422 with a message from the `aggregate` translation domain. The OpenAPI document describes each aggregate response.

## Extension points

Each is an interface; a service that implements it is tagged by autoconfiguration.

| Interface | Use |
|---|---|
| `FieldPolicyInterface` | Fields never shown as a key or measure (such as personal data), classes never reached through a path, fields left out of a derived `groupBy`. |
| `GroupByExpanderInterface` | Adds the keys a declared key implies, such as the parents of a relation. |
| `RelatedRecordScoperInterface` | Restricts the records a relation key names; a record left out is shown as its IRI alone. |
| `RowPreservingFilterInterface` | Marks a filter that never multiplies rows, so it may cross a to-many relation. |

## License

MIT
