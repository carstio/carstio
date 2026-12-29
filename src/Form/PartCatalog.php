<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Part\Part;

/** The part data the browser needs to fill a document line. */
final class PartCatalog
{
    /** @param iterable<Part> $parts */
    public static function json(iterable $parts, bool $withCost): string
    {
        $catalog = [];
        foreach ($parts as $part) {
            $catalog[$part->getId()] = [
                'name' => $part->getName(),
                'sell' => $part->getSellPrice(),
                'cost' => $withCost ? $part->getCostPrice() : null,
            ];
        }

        return json_encode((object) $catalog, \JSON_THROW_ON_ERROR);
    }
}
