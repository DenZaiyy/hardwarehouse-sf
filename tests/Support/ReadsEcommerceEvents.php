<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\DomCrawler\Crawler;

/**
 * Lit les événements e-commerce GA4 rendus dans une page ou un composant (éléments data-controller="ecommerce").
 */
trait ReadsEcommerceEvents
{
    /** @return list<array{event: string, ecommerce: array<string, mixed>}> les événements rendus par la page */
    private static function eventsOnPage(Crawler $page): array
    {
        $events = [];
        foreach ($page->filter('[data-controller="ecommerce"]')->each(static fn (Crawler $node): string => (string) $node->attr('data-ecommerce-events-value')) as $json) {
            /** @var list<array{event: string, ecommerce: array<string, mixed>}> $decoded */
            $decoded = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
            array_push($events, ...$decoded);
        }

        return $events;
    }

    /**
     * @param list<array{event: string, ecommerce: array<string, mixed>}> $events
     *
     * @return list<array<string, mixed>> les données ecommerce des événements de ce nom
     */
    private static function named(string $name, array $events): array
    {
        $found = [];
        foreach ($events as $event) {
            if ($name === $event['event']) {
                $found[] = $event['ecommerce'];
            }
        }

        return $found;
    }

    /**
     * @param list<array{event: string, ecommerce: array<string, mixed>}> $events
     *
     * @return array<string, mixed>
     */
    private static function only(string $name, array $events): array
    {
        $found = self::named($name, $events);
        self::assertCount(1, $found, $name);

        return $found[0];
    }

    /**
     * @param array<string, mixed> $ecommerce
     *
     * @return list<array<string, mixed>>
     */
    private static function items(array $ecommerce): array
    {
        /** @var list<array<string, mixed>> $items */
        $items = $ecommerce['items'];

        return $items;
    }
}
