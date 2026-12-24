<?php

declare(strict_types=1);

namespace JDogo\Internal\Compute;

use JDogo\BigInt;

/**
 * Tokenizer and recursive-descent parser for compute expressions. Model text is only parsed, never executed.
 *
 * @internal
 * @phpstan-type Token array{string, mixed, int}
 */
final class Parser
{
    public const MAX_EXPRESSION = 2000;
    private const MAX_DEPTH = 32;

    private const KEYWORDS = [
        'count' => 1, 'sum' => 1, 'avg' => 1, 'min' => 1, 'max' => 1,
        'where' => 1, 'or' => 1, 'and' => 1, 'not' => 1, 'in' => 1, 'is' => 1,
        'null' => 1, 'true' => 1, 'false' => 1,
        'distinct' => 1, 'group' => 1, 'by' => 1, 'with' => 1, 'top' => 1, 'bottom' => 1,
    ];

    /** @var list<Token> */
    private array $tokens;
    private int $pos = 0;
    private int $depth = 0;

    /** @param list<Token> $tokens */
    private function __construct(array $tokens)
    {
        $this->tokens = $tokens;
    }

    /**
     * The expression's characters (UTF-8 code points), or null when it is longer than the limit.
     *
     * @return list<string>|null
     */
    public static function chars(string $s): ?array
    {
        if (strlen($s) > 4 * self::MAX_EXPRESSION) {
            return null;
        }
        $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            throw new ParseError('Expression is not valid UTF-8');
        }
        return count($chars) > self::MAX_EXPRESSION ? null : $chars;
    }

    public static function parse(string $expr): Node
    {
        $chars = self::chars($expr);
        if ($chars === null) {
            throw new ParseError('Expression too long');
        }
        return (new self(self::tokenize($chars)))->parseQuery();
    }

    private static function isSpace(string $c): bool
    {
        if (strlen($c) === 1) {
            $o = ord($c);
            return $o === 32 || ($o >= 9 && $o <= 13) || ($o >= 0x1c && $o <= 0x1f);
        }
        return preg_match('/^[\x{85}\p{Z}]$/u', $c) === 1;
    }

    private static function isDigit(string $c): bool
    {
        return strlen($c) === 1 && $c >= '0' && $c <= '9';
    }

    private static function isAlpha(string $c): bool
    {
        if (strlen($c) === 1) {
            return ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z');
        }
        return preg_match('/^\p{L}$/u', $c) === 1;
    }

    private static function isAlnum(string $c): bool
    {
        if (strlen($c) === 1) {
            return self::isAlpha($c) || self::isDigit($c);
        }
        return preg_match('/^[\p{L}\p{N}]$/u', $c) === 1;
    }

    /**
     * @param list<string> $s
     * @return list<Token>
     */
    private static function tokenize(array $s): array
    {
        $tokens = [];
        $i = 0;
        $n = count($s);
        $single = ['(' => 'LPAREN', ')' => 'RPAREN', '[' => 'LBRACKET', ']' => 'RBRACKET', ',' => 'COMMA', '.' => 'DOT'];
        while ($i < $n) {
            $c = $s[$i];
            if (self::isSpace($c)) {
                $i++;
                continue;
            }
            if (isset($single[$c])) {
                $tokens[] = [$single[$c], $c, $i];
                $i++;
            } elseif ($c === '=') {
                $tokens[] = ['OP', '=', $i];
                $i++;
            } elseif ($c === '!') {
                if ($i + 1 < $n && $s[$i + 1] === '=') {
                    $tokens[] = ['OP', '!=', $i];
                    $i += 2;
                } else {
                    throw new ParseError("Unexpected character '!' at pos $i");
                }
            } elseif ($c === '<' || $c === '>') {
                if ($i + 1 < $n && $s[$i + 1] === '=') {
                    $tokens[] = ['OP', $c . '=', $i];
                    $i += 2;
                } else {
                    $tokens[] = ['OP', $c, $i];
                    $i++;
                }
            } elseif ($c === '"' || $c === "'") {
                $start = $i;
                $i++;
                $buf = '';
                while ($i < $n && $s[$i] !== $c) {
                    if ($s[$i] === '\\' && $i + 1 < $n) {
                        $i++;
                    }
                    $buf .= $s[$i];
                    $i++;
                }
                if ($i >= $n) {
                    throw new ParseError("Unterminated string literal at pos $start");
                }
                $i++;
                $tokens[] = ['STRING', $buf, $start];
            } elseif (self::isDigit($c) || ($c === '-' && $i + 1 < $n && self::isDigit($s[$i + 1]))) {
                $start = $i;
                $i++;
                while ($i < $n && (self::isDigit($s[$i]) || $s[$i] === '.')) {
                    $i++;
                }
                $num = implode('', array_slice($s, $start, $i - $start));
                if (str_contains($num, '.')) {
                    if (substr_count($num, '.') > 1) {
                        throw new ParseError("could not convert string to float: '$num'");
                    }
                    $tokens[] = ['NUMBER', (float) $num, $start];
                } else {
                    $tokens[] = ['NUMBER', BigInt::of($num), $start];
                }
            } elseif (self::isAlpha($c) || $c === '_') {
                $start = $i;
                while ($i < $n && (self::isAlnum($s[$i]) || $s[$i] === '_')) {
                    $i++;
                }
                $word = implode('', array_slice($s, $start, $i - $start));
                $lower = strtolower($word);
                if (isset(self::KEYWORDS[$lower])) {
                    $tokens[] = [strtoupper($lower), $lower, $start];
                } else {
                    $tokens[] = ['IDENT', $word, $start];
                }
            } else {
                throw new ParseError("Unexpected character '$c' at pos $i");
            }
        }
        $tokens[] = ['EOF', '', $n];
        return $tokens;
    }

    /** @return Token */
    private function current(): array
    {
        return $this->tokens[$this->pos];
    }

    private function peekType(int $offset = 0): string
    {
        $i = min($this->pos + $offset, count($this->tokens) - 1);
        return $this->tokens[$i][0];
    }

    /** @return Token */
    private function consume(?string $expected = null): array
    {
        $tok = $this->current();
        if ($expected !== null && $tok[0] !== $expected) {
            throw new ParseError("Expected $expected but got {$tok[0]} at pos {$tok[2]}");
        }
        $this->pos++;
        return $tok;
    }

    private static function word(mixed $v): string
    {
        return strtolower(is_string($v) ? $v : '');
    }

    private function consumeIdent(): string
    {
        $tok = $this->current();
        if (in_array($tok[0], ['IDENT', 'GROUP', 'BY', 'TOP', 'BOTTOM', 'WITH', 'DISTINCT'], true)) {
            $this->pos++;
            return (string) (is_string($tok[1]) ? $tok[1] : '');
        }
        throw new ParseError("Expected identifier but got {$tok[0]} at pos {$tok[2]}");
    }

    /** @return list<string> */
    private function parsePath(): array
    {
        $parts = [$this->consumeIdent()];
        if ($this->peekType() === 'LBRACKET') {
            $this->consume('LBRACKET');
            $this->consume('RBRACKET');
        }
        while ($this->peekType() === 'DOT') {
            $this->consume('DOT');
            $parts[] = $this->consumeIdent();
            if ($this->peekType() === 'LBRACKET') {
                $this->consume('LBRACKET');
                $this->consume('RBRACKET');
            }
        }
        return $parts;
    }

    private function parseValue(): mixed
    {
        $tok = $this->current();
        switch ($tok[0]) {
            case 'STRING':
            case 'NUMBER':
                $this->pos++;
                return $tok[1];
            case 'TRUE':
                $this->pos++;
                return true;
            case 'FALSE':
                $this->pos++;
                return false;
        }
        throw new ParseError("Expected value literal but got {$tok[0]} at pos {$tok[2]}");
    }

    private function parseRatio(): Node
    {
        $percent = self::word($this->consume()[1]) === 'percent';
        $this->consume('LPAREN');
        $num = $this->parseSimpleQuery();
        $den = null;
        if ($this->peekType() === 'COMMA') {
            $this->consume('COMMA');
            $den = $this->parseSimpleQuery();
        } elseif (!$percent) {
            throw new ParseError('ratio needs two aggregates: ratio(A, B)');
        }
        $this->consume('RPAREN');
        if ($this->peekType() !== 'EOF') {
            $tok = $this->current();
            $what = $percent ? 'percent' : 'ratio';
            throw new ParseError("Unexpected token {$tok[0]} after $what(...) at pos {$tok[2]}");
        }
        $r = new Node($percent ? 'percent' : 'ratio');
        $r->left = $num;
        $r->den = $den;
        return Node::query($r);
    }

    private function parseSimpleQuery(): Node
    {
        $agg = $this->parseAgg();
        $cond = null;
        if ($this->peekType() === 'WHERE') {
            $this->consume('WHERE');
            $cond = $this->parseCond();
        }
        return Node::query($agg, $cond);
    }

    /** @return array{string, int|float|BigInt}|null */
    private function parseHaving(): ?array
    {
        $tok = $this->current();
        if ($tok[0] === 'IDENT' && self::word($tok[1]) === 'having') {
            $this->pos++;
            $op = $this->current();
            if ($op[0] !== 'OP') {
                throw new ParseError("having needs a comparison such as '> 10' at pos {$op[2]}");
            }
            $this->pos++;
            $num = $this->current();
            if ($num[0] !== 'NUMBER') {
                throw new ParseError("having compares the group score with a number, at pos {$num[2]}");
            }
            $this->pos++;
            /** @var int|float|BigInt $bound */
            $bound = $num[1];
            return [(string) (is_string($op[1]) ? $op[1] : ''), $bound];
        }
        return null;
    }

    /**
     * @param list<string> $groupPath
     * @param array{string, int|float|BigInt}|null $having
     */
    private static function groupBy(array $groupPath, Node $sub, string $order, ?int $limit, bool $rankAll, ?array $having): Node
    {
        $g = new Node('group_by');
        $g->groupPath = $groupPath;
        $g->left = $sub;
        $g->order = $order;
        $g->limit = $limit;
        $g->rankAll = $rankAll;
        $g->having = $having;
        return $g;
    }

    private static function checkGroupAgg(Node $sub): void
    {
        if (!in_array($sub->name, ['count', 'sum', 'avg'], true)) {
            throw new ParseError("group by only supports count, sum, avg; got $sub->name");
        }
    }

    private function parseQuery(): Node
    {
        $tok = $this->current();
        if ($tok[0] === 'IDENT' && in_array(self::word($tok[1]), ['ratio', 'percent'], true) && $this->peekType(1) === 'LPAREN') {
            return $this->parseRatio();
        }
        $rankAll = false;
        if ($tok[0] === 'IDENT' && self::word($tok[1]) === 'rank' && $this->peekType(1) === 'GROUP') {
            $this->pos++;
            $rankAll = true;
            $tok = $this->current();
        }
        $order = 'top';
        $hasOrder = false;
        $limit = null;
        if (($tok[0] === 'TOP' || $tok[0] === 'BOTTOM') && !$rankAll) {
            $order = self::word($this->consume()[1]);
            $hasOrder = true;
            if ($this->peekType() === 'NUMBER') {
                $num = $this->consume()[1];
                if (!is_int($num) || $num < 1) {
                    throw new ParseError("$order needs a whole number of groups, got " . Py::str($num));
                }
                $limit = $num;
            }
        }

        $tok = $this->current();
        $cond = null;
        if ($tok[0] === 'GROUP') {
            $this->consume('GROUP');
            $this->consume('BY');
            $groupPath = $this->parsePath();
            $this->consume('WITH');
            $sub = $this->parseAgg();
            self::checkGroupAgg($sub);
            $having = $this->parseHaving();
            if ($this->peekType() === 'WHERE') {
                $this->consume('WHERE');
                $cond = $this->parseCond();
            }
            if ($having === null) {
                $having = $this->parseHaving();
            }
            $agg = self::groupBy($groupPath, $sub, $order, $limit, $rankAll, $having);
        } else {
            $agg = $this->parseAgg();
            if ($this->peekType() === 'WHERE') {
                $this->consume('WHERE');
                $cond = $this->parseCond();
            }
            if ($this->peekType() === 'GROUP') {
                $this->consume('GROUP');
                $this->consume('BY');
                $groupPath = $this->parsePath();
                if ($this->peekType() === 'WITH') {
                    $this->consume('WITH');
                    $sub = $this->parseAgg();
                } else {
                    $sub = $agg;
                }
                self::checkGroupAgg($sub);
                $having = $this->parseHaving();
                if ($this->peekType() === 'WHERE') {
                    $this->consume('WHERE');
                    $c2 = $this->parseCond();
                    $cond = $cond !== null ? Node::pair('and', $cond, $c2) : $c2;
                }
                if ($having === null) {
                    $having = $this->parseHaving();
                }
                $agg = self::groupBy($groupPath, $sub, $order, $limit, $rankAll, $having);
            } elseif ($hasOrder || $rankAll) {
                throw new ParseError(($rankAll ? 'rank' : $order) . ' only supported with group by');
            }
        }
        if ($this->peekType() !== 'EOF') {
            $tok = $this->current();
            throw new ParseError("Unexpected token {$tok[0]} after query at pos {$tok[2]}");
        }
        return Node::query($agg, $cond);
    }

    private function parseAgg(): Node
    {
        $tok = $this->current();
        if ($tok[0] === 'COUNT') {
            $this->consume('COUNT');
            if ($this->peekType() === 'DISTINCT') {
                $this->consume('DISTINCT');
                $this->consume('LPAREN');
                $path = $this->parsePath();
                $this->consume('RPAREN');
                return Node::agg('count_distinct', $path);
            }
            if ($this->peekType() === 'LPAREN') {
                $this->consume('LPAREN');
                if ($this->peekType() === 'DISTINCT') {
                    $this->consume('DISTINCT');
                    $path = $this->parsePath();
                    $this->consume('RPAREN');
                    return Node::agg('count_distinct', $path);
                }
                if ($this->peekType() === 'RPAREN') {
                    $this->consume('RPAREN');
                    return Node::agg('count');
                }
                $path = $this->parsePath();
                $this->consume('RPAREN');
                return Node::agg('count', $path);
            }
            return Node::agg('count');
        }
        if ($tok[0] === 'IDENT' && self::word($tok[1]) === 'median' && $this->peekType(1) === 'LPAREN') {
            $this->pos++;
            $this->consume('LPAREN');
            $path = $this->parsePath();
            $this->consume('RPAREN');
            return Node::agg('median', $path);
        }
        if (in_array($tok[0], ['SUM', 'AVG', 'MIN', 'MAX'], true)) {
            $name = self::word($this->consume()[1]);
            $this->consume('LPAREN');
            if ($this->peekType() === 'DISTINCT') {
                throw new ParseError('distinct is only supported with count');
            }
            $path = $this->parsePath();
            $this->consume('RPAREN');
            return Node::agg($name, $path);
        }
        throw new ParseError("Expected aggregate function at pos {$tok[2]}");
    }

    private function parseCond(): Node
    {
        $left = $this->parseTerm();
        while ($this->peekType() === 'OR') {
            $this->consume('OR');
            $left = Node::pair('or', $left, $this->parseTerm());
        }
        return $left;
    }

    private function parseTerm(): Node
    {
        $left = $this->parseFactor();
        while ($this->peekType() === 'AND') {
            $this->consume('AND');
            $left = Node::pair('and', $left, $this->parseFactor());
        }
        return $left;
    }

    private function deeper(): void
    {
        $this->depth++;
        if ($this->depth > self::MAX_DEPTH) {
            throw new ParseError('Expression nested too deeply');
        }
    }

    private function parseFactor(): Node
    {
        if ($this->peekType() === 'NOT') {
            $this->consume('NOT');
            $this->deeper();
            $n = new Node('not');
            $n->left = $this->parseFactor();
            $this->depth--;
            return $n;
        }
        if ($this->peekType() === 'LPAREN') {
            $this->consume('LPAREN');
            $this->deeper();
            $inner = $this->parseCond();
            $this->consume('RPAREN');
            $this->depth--;
            return $inner;
        }
        return $this->parseCompare();
    }

    private function parseCompare(): Node
    {
        $path = $this->parsePath();
        $tok = $this->current();
        if ($tok[0] === 'IS') {
            $this->consume('IS');
            $next = $this->current();
            if ($next[0] === 'IDENT' && in_array(self::word($next[1]), ['missing', 'present'], true)) {
                $this->pos++;
                return Node::test(self::word($next[1]) === 'missing' ? 'is_missing' : 'is_present', $path);
            }
            if ($this->peekType() === 'NOT') {
                $this->consume('NOT');
                $this->consume('NULL');
                return Node::test('is_not_null', $path);
            }
            $this->consume('NULL');
            return Node::test('is_null', $path);
        }
        if ($tok[0] === 'IN') {
            $this->consume('IN');
            $this->consume('LBRACKET');
            $n = Node::test('in', $path);
            $n->values[] = $this->parseValue();
            while ($this->peekType() === 'COMMA') {
                $this->consume('COMMA');
                $n->values[] = $this->parseValue();
            }
            $this->consume('RBRACKET');
            return $n;
        }
        if ($tok[0] === 'OP') {
            $this->pos++;
            $n = Node::test('compare', $path);
            $n->op = (string) (is_string($tok[1]) ? $tok[1] : '');
            $n->value = $this->parseValue();
            return $n;
        }
        throw new ParseError("Expected comparison operator at pos {$tok[2]}");
    }
}
