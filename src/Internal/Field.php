<?php

declare(strict_types=1);

namespace JDogo\Internal;

/**
 * One column of a table header, with the running state used while its rows are written or read.
 *
 * @internal
 */
final class Field
{
    public const ANY = 0;
    public const OBJ = 1;    // nested object: name{...} or name?{...} (wrapped)
    public const ARR = 2;    // list of objects: name[]{...} or name[]?{...} (wrapped)
    public const CONST = 3;  // name=value: the same value in every row
    public const DICT = 4;   // name@a;b;c: rows hold indexes
    public const AFFIX = 5;  // name^prefix$suffix, with '+' when the middle is an integer difference
    public const DELTA = 6;  // name+: integer differences
    public const TIME = 7;   // name+t / name+t3: timestamp differences (spec 2.2)

    public int $kind = self::ANY;
    /** @var list<Field> */
    public array $sub = [];
    public bool $wrapped = false;
    public mixed $constVal = null;
    /** @var list<string> */
    public array $dict = [];
    /** @var array<array-key, int> */
    public array $dictIndex = [];
    public string $prefix = '';
    public string $suffix = '';
    public bool $delta = false;
    public int $timeUnit = 0;
    /** Readable encoder: write whole floats in this column as integers. */
    public bool $trimIntegral = false;

    public int $prev = 0;
    public bool $hasPrev = false;
    public mixed $prevVal = null;

    // Copy sizes (spec 2.3.2 rule 8.1), in bytes: the text as written of the constant, each dictionary entry, the
    // prefix plus suffix, and the cell that a '^' repeats.
    public int $constSize = 0;
    /** @var list<int> */
    public array $dictSizes = [];
    public int $affixSize = 0;
    public int $prevSize = 0;

    public function __construct(public string $name)
    {
    }

    public function reset(): void
    {
        $this->prev = 0;
        $this->hasPrev = false;
        $this->prevVal = null;
        $this->prevSize = 0;
        foreach ($this->sub as $f) {
            $f->reset();
        }
    }

    /** The difference from the previous running value (the value itself on the first row). */
    public function nextDiff(int $cur): int
    {
        $diff = $this->hasPrev ? $cur - $this->prev : $cur;
        $this->prev = $cur;
        $this->hasPrev = true;
        return (int) $diff;
    }
}
