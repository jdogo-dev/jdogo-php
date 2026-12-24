<?php

declare(strict_types=1);

namespace JDogo\Internal\Compute;

use JDogo\BigInt;

/**
 * One node of a parsed compute expression. $kind says which fields are used:
 *
 * - query: agg, cond (optional)
 * - agg: name (count, count_distinct, sum, avg, min, max, median), path (optional for count)
 * - group_by: groupPath, sub (an agg), order, limit, rankAll, having
 * - ratio / percent: num, den (optional for percent): both queries
 * - or / and: left, right; not: inner
 * - compare: path, op, value; in: path, values; is_null, is_not_null, is_missing, is_present: path
 *
 * @internal
 */
final class Node
{
    public string $name = '';
    /** @var list<string>|null */
    public ?array $path = null;
    public string $op = '';
    public mixed $value = null;
    /** @var list<mixed> */
    public array $values = [];
    public ?Node $left = null;
    public ?Node $right = null;
    public ?Node $agg = null;
    public ?Node $cond = null;
    public ?Node $den = null;
    /** @var list<string> */
    public array $groupPath = [];
    public string $order = 'top';
    public ?int $limit = null;
    public bool $rankAll = false;
    /** @var array{string, int|float|BigInt}|null */
    public ?array $having = null;

    public function __construct(public readonly string $kind)
    {
    }

    /** @param list<string>|null $path */
    public static function agg(string $name, ?array $path = null): self
    {
        $n = new self('agg');
        $n->name = $name;
        $n->path = $path;
        return $n;
    }

    public static function query(Node $agg, ?Node $cond = null): self
    {
        $n = new self('query');
        $n->agg = $agg;
        $n->cond = $cond;
        return $n;
    }

    public static function pair(string $kind, Node $left, Node $right): self
    {
        $n = new self($kind);
        $n->left = $left;
        $n->right = $right;
        return $n;
    }

    /** @param list<string> $path */
    public static function test(string $kind, array $path): self
    {
        $n = new self($kind);
        $n->path = $path;
        return $n;
    }

    /** The node's left child (or only child, for not / ratio numerator / group-by aggregate). */
    public function l(): Node
    {
        if ($this->left === null) {
            throw new \LogicException("$this->kind node without a child");
        }
        return $this->left;
    }

    public function r(): Node
    {
        if ($this->right === null) {
            throw new \LogicException("$this->kind node without a second child");
        }
        return $this->right;
    }

    /** A query's aggregate. */
    public function a(): Node
    {
        if ($this->agg === null) {
            throw new \LogicException("$this->kind node without an aggregate");
        }
        return $this->agg;
    }

    /**
     * The path of a test or aggregate (empty when there is none).
     *
     * @return list<string>
     */
    public function p(): array
    {
        return $this->path ?? [];
    }

    /** The aggregate's name: group_by, ratio and percent for those kinds. */
    public function aggName(): string
    {
        return $this->kind === 'agg' ? $this->name : $this->kind;
    }

    public function __toString(): string
    {
        switch ($this->kind) {
            case 'query':
                return $this->cond !== null ? $this->a() . ' where ' . $this->cond : (string) $this->a();
            case 'agg':
                $p = implode('.', $this->p());
                if ($this->name === 'count_distinct' && $p !== '') {
                    return "count distinct($p)";
                }
                return $p !== '' ? "$this->name($p)" : $this->name;
            case 'group_by':
                if ($this->rankAll) {
                    $lead = 'rank ';
                } elseif ($this->limit !== null && $this->limit > 1) {
                    $lead = "$this->order $this->limit ";
                } else {
                    $lead = $this->order === 'bottom' ? 'bottom ' : '';
                }
                $tail = $this->having !== null ? ' having ' . $this->having[0] . ' ' . Py::str($this->having[1]) : '';
                return $lead . 'group by ' . implode('.', $this->groupPath) . ' with ' . $this->l() . $tail;
            case 'ratio':
            case 'percent':
                return $this->kind . '(' . $this->l() . ($this->den !== null ? ', ' . $this->den : '') . ')';
            case 'or':
                return '(' . $this->l() . ' or ' . $this->r() . ')';
            case 'and':
                return '(' . $this->l() . ' and ' . $this->r() . ')';
            case 'not':
                return 'not ' . $this->l();
            case 'compare':
                return implode('.', $this->p()) . " $this->op " . self::lit($this->value);
            case 'in':
                return implode('.', $this->p()) . ' in [' . implode(', ', array_map([self::class, 'lit'], $this->values)) . ']';
            default:
                return implode('.', $this->p()) . ' ' . str_replace('_', ' ', $this->kind);
        }
    }

    private static function lit(mixed $v): string
    {
        return is_string($v) ? Py::json($v) : Py::str($v);
    }
}
