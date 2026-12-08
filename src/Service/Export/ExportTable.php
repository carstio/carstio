<?php

declare(strict_types=1);

namespace App\Service\Export;

/**
 * One CSV file of an export: which records, in which order, and its
 * columns. The columns are DQL expressions, so a file can carry what is
 * needed to read it on its own (the client's name next to the client's id)
 * without loading entities.
 */
final class ExportTable
{
    /**
     * @param string                                               $name    file name without ".csv"; also the key of its description
     * @param class-string                                         $entity  the records of the file, one row each
     * @param string                                               $alias   DQL alias of the entity
     * @param string                                               $joins   DQL joins the columns need (to-one only: a row must stay a row)
     * @param string                                               $orderBy DQL order, ending in something unique so the order is stable
     * @param array<string, array{0: string, 1: ExportColumnType}> $columns header => [DQL expression, type]
     */
    public function __construct(
        public readonly string $name,
        public readonly string $entity,
        public readonly string $alias,
        public readonly string $joins,
        public readonly string $orderBy,
        public readonly array $columns,
    ) {
    }

    public function fileName(): string
    {
        return $this->name . '.csv';
    }

    /**
     * @return list<string>
     */
    public function headers(): array
    {
        return array_keys($this->columns);
    }

    /**
     * @return list<ExportColumnType> in the order of the headers
     */
    public function types(): array
    {
        return array_column(array_values($this->columns), 1);
    }

    /**
     * Selects the columns as c0, c1, ... in the order of the headers:
     * headers such as "type" or "size" are not usable as DQL aliases.
     */
    public function dql(): string
    {
        $select = [];
        foreach (array_values($this->columns) as $index => [$expression]) {
            $select[] = sprintf('%s AS c%d', $expression, $index);
        }

        return trim(sprintf(
            'SELECT %s FROM %s %s %s ORDER BY %s',
            implode(', ', $select),
            $this->entity,
            $this->alias,
            $this->joins,
            $this->orderBy,
        ));
    }

    public function countDql(): string
    {
        return sprintf('SELECT COUNT(%2$s.id) FROM %1$s %2$s', $this->entity, $this->alias);
    }
}
