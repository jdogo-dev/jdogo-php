<?php

declare(strict_types=1);

namespace JDogo;

/**
 * What Compute::run returns.
 *
 * $value is an int, a float, a string (min/max of text, a group key, or an exact total too large for an int or
 * a float, written as its decimal digits such as "10000000000000000.5"), a list of group keys, or null (no rows).
 */
final class ComputeResult implements \JsonSerializable
{
    /**
     * @param list<mixed> $rowRefs the ID (or else the index) of up to 1,000 rows that passed the filter, filled
     *                             only when Compute::run was called with $withRefs
     */
    public function __construct(
        public readonly bool $ok,
        public readonly mixed $value,
        public readonly int $matchedRows,
        public readonly array $rowRefs,
        public readonly bool $rowRefsCapped,
        public readonly ?string $error,
    ) {
    }

    /**
     * The same fields with the names the other SDKs use: ok, value, matched_rows, row_refs, row_refs_capped, error.
     *
     * @return array{ok: bool, value: mixed, matched_rows: int, row_refs: list<mixed>, row_refs_capped: bool, error: ?string}
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'value' => $this->value,
            'matched_rows' => $this->matchedRows,
            'row_refs' => $this->rowRefs,
            'row_refs_capped' => $this->rowRefsCapped,
            'error' => $this->error,
        ];
    }

    /** @return array{ok: bool, value: mixed, matched_rows: int, row_refs: list<mixed>, row_refs_capped: bool, error: ?string} */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
