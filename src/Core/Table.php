<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The records of one node with their raw values, as the modeller hands them out (one read per node, CD-7).
 *
 * A value is the stored text: a number, a date, or the id of the record or node it points at.
 */
final class Table
{
    /** @param array<int, array<int, list<string>>> $records record id → relation id → values */
    public function __construct(private readonly array $records)
    {
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_keys($this->records);
    }

    public function has(int $recordId): bool
    {
        return isset($this->records[$recordId]);
    }

    public function first(int $recordId, int $relationId): ?string
    {
        return $this->records[$recordId][$relationId][0] ?? null;
    }

    /** @return list<string> */
    public function all(int $recordId, int $relationId): array
    {
        return $this->records[$recordId][$relationId] ?? [];
    }

    /** @return array<int, list<string>> relation id → values */
    public function valuesOf(int $recordId): array
    {
        return $this->records[$recordId] ?? [];
    }

    /**
     * Only these of the records — Earth 30.12. (Runde 5): a node read whole already answers a few records as the whole book.
     *
     * @param list<int> $recordIds
     */
    public function only(array $recordIds): self
    {
        return new self(array_intersect_key($this->records, array_flip(array_map('intval', $recordIds))));
    }

    /** The same records with one value replaced — what a booking reads when it writes that value in the same step. */
    public function with(int $recordId, int $relationId, string $value): self
    {
        $records                         = $this->records;
        $records[$recordId][$relationId] = [$value];

        return new self($records);
    }

    /** The same records with one value more — E42: a purchase the booking adds to an order in the same step. */
    public function withAdded(int $recordId, int $relationId, string $value): self
    {
        $records                           = $this->records;
        $records[$recordId][$relationId][] = $value;

        return new self($records);
    }
}
