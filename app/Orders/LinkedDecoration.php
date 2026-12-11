<?php

namespace App\Orders;

/**
 * Which product line a decoration line belongs to. Cancelling the rest of an order and returning
 * faulty items both credit the decoration of the units they take back, so the rule lives here once.
 */
final class LinkedDecoration
{
    /**
     * The one product line a decoration line belongs to: the only product line of the same item,
     * person and payer, with the same quantity. Null when it cannot be told for sure.
     *
     * @param  list<PlacedLine>  $all
     */
    public static function productOf(PlacedLine $decoration, array $all): ?PlacedLine
    {
        $matches = array_values(array_filter($all, fn (PlacedLine $line): bool => $line->type === 'product' && $line->productId === $decoration->productId && $line->membershipId === $decoration->membershipId && $line->payer === $decoration->payer));

        return count($matches) === 1 && $matches[0]->quantity === $decoration->quantity ? $matches[0] : null;
    }

    /**
     * The decoration lines that link to this product line.
     *
     * @param  list<PlacedLine>  $all
     * @return list<PlacedLine>
     */
    public static function decorationsOf(PlacedLine $product, array $all): array
    {
        return array_values(array_filter($all, fn (PlacedLine $line): bool => $line->type === 'decoration' && self::productOf($line, $all)?->id === $product->id));
    }
}
