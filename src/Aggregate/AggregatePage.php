<?php

namespace Mibtech\AggregateBundle\Aggregate;

use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\Pagination\TraversablePaginator;

/**
 * Totals are null on a root call, whose one row is the root itself.
 *
 * @implements PaginatorInterface<AggregateRow>
 * @implements \IteratorAggregate<mixed, AggregateRow>
 */
final class AggregatePage implements \IteratorAggregate, PaginatorInterface
{
    private readonly TraversablePaginator $page;

    /** @param list<AggregateRow> $rows */
    public function __construct(array $rows, int $currentPage, int $itemsPerPage, int $totalItems, public readonly ?AggregateRow $totals)
    {
        $this->page = new TraversablePaginator(new \ArrayIterator($rows), $currentPage, $itemsPerPage, $totalItems);
    }

    public function getIterator(): \Traversable
    {
        return $this->page->getIterator();
    }

    public function count(): int
    {
        return $this->page->count();
    }

    public function getCurrentPage(): float
    {
        return $this->page->getCurrentPage();
    }

    public function getLastPage(): float
    {
        return $this->page->getLastPage();
    }

    public function getItemsPerPage(): float
    {
        return $this->page->getItemsPerPage();
    }

    public function getTotalItems(): float
    {
        return $this->page->getTotalItems();
    }
}
