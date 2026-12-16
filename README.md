# foundry-bundle

Foundry's Symfony bundle for API Platform resources:

- query filters with operators, validated values and documented OpenAPI forms;
- aggregate endpoints: `GET /{resource}/aggregate` groups the rows the collection serves and returns counts, sums, averages, minimums, maximums and distinct counts per group, with totals.

Requires PHP 8.5, Symfony 8.1, API Platform 5 with Doctrine ORM 3, and PostgreSQL (the queries use `date_trunc` and window functions).

## Install

```bash
composer require mibtech/foundry-bundle
```

Flex has no recipe for it: add the bundle to `config/bundles.php` if it is not there.

```php
Mibtech\FoundryBundle\MibtechFoundryBundle::class => ['all' => true],
```

The bundle registers its services, translations and DQL functions (`DATE_TRUNC`, `COUNT_OVER`, `SUM_OVER`, `MIN_OVER`, `MAX_OVER`) itself. The functions reach a single default entity manager only; with several, register them on each in your Doctrine config.

## Filters

Declare them as API Platform query parameters:

```php
#[GetCollection(parameters: [
    'id' => new QueryParameter(filter: SelfIriFilter::class),
    'title' => new QueryParameter(filter: new TextFilter()),
    'status' => new QueryParameter(filter: new EnumFilter(ArticleStatus::class)),
    'publishedAt' => new QueryParameter(filter: new DateFilter()),
    'author.name' => new QueryParameter(filter: new TextFilter()),
])]
```

| Filter | Accepts |
|---|---|
| `TextFilter` | `title=x`, `title[]=x`, and `[ne]`, `[contains]`, `[start]`, `[end]`, `[word]` |
| `EnumFilter` | a case, a list of cases, `[ne]`; any other value is refused |
| `DateFilter` | `[gt]`, `[gte]`, `[lt]`, `[lte]`, `[ne]` with a date or an ATOM date-time; a bare value or a range is refused |
| `IriTreeFilter` | like `IriFilter`, on a direct relation or a path, one IRI or several, and also the records below each one in its tree; see below |
| `SelfIriFilter` | the resource's own IRI, a list, `[ne]`; an IRI of another resource answers 400 with `filter.other_resource_iri`, translated in the `errors` domain |

`IriTreeFilter` reads the tree from the related entity's relation to itself, `parent` by default (`new IriTreeFilter(parent: 'container')` to rename it), in one PostgreSQL `WITH RECURSIVE` query whatever the depth; a loop in the data ends the walk. An IRI of another resource, or of no record, matches nothing; an operator such as `[ne]` is refused with a 422. A path that is not a chain of owning to-one relations, or a tree without that parent relation, fails when the metadata is built.

```php
'model.category' => new QueryParameter(filter: new IriTreeFilter(), description: 'The category, as an IRI. The categories below it are included.'),
```

`QueryParameterDecorator` runs on every operation. It adds each filter's value constraints (`ValueConstrainedFilterInterface`), casts an `EnumFilter` value to its enum, documents `IriFilter` parameters as IRIs, describes `FreeTextQueryFilter` parameters, sets `property` on a dotted key, and declares the base key of `order[...]` so strict validation accepts a sort.

## Aggregates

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

### Example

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

### Extension points

A service implementing one of the first two is tagged by autoconfiguration; the third marks a filter class.

| Interface | Use |
|---|---|
| `FieldPolicyInterface` | Fields never shown as a key or measure (such as personal data), classes never reached through a path, fields left out of a derived `groupBy`. |
| `GroupByExpanderInterface` | Adds the keys a declared key implies, such as the parents of a relation. |
| `RowPreservingFilterInterface` | Marks a filter that never multiplies rows, so it may cross a to-many relation. |

## License

MIT
