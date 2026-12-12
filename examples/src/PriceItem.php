<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Attribute\UseCase;
use React\Promise\PromiseInterface;

/**
 * A use case made for the dashboard (`/ui`): only over HTTP (and the console), with a form of every kind of field and a
 * result with a message, money, a link and a date. The link is whatever the caller typed: the component must show a
 * `javascript:` one as text, never as a link.
 */
#[UseCase(name: 'menu:price', description: 'Sets the price of an item of the menu', result: ItemPriced::class, idempotent: true, group: 'Menu', http: true)]
final class PriceItem
{
    public function __construct(private readonly BarRepository $bars)
    {
    }

    /** @return PromiseInterface<ItemPriced> */
    public function __invoke(PriceItemInput $in): PromiseInterface
    {
        return $this->bars->find($in->slug)->then(
            static fn (?array $bar): ItemPriced => $bar === null
                ? throw new BarNotFound($in->slug)
                : new ItemPriced(
                    "{$in->item} ({$in->size->value}) now costs " . number_format($in->price / 100, 2) . ' in ' . $bar['name'],
                    $in->item,
                    $in->price,
                    $in->link ?? "https://example.test/{$in->slug}",
                    new \DateTimeImmutable($in->from ?? 'now'),
                ),
        );
    }
}
