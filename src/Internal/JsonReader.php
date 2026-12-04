<?php

declare(strict_types=1);

namespace JDogo\Internal;

use JDogo\JsonObject;
use JDogo\SyntaxError;

/**
 * A strict JSON reader (RFC 8259) that keeps what json_decode loses: object key order and '{}' vs '[]'
 * (objects become JsonObject), integers of any size exactly, and 88.0 as a float.
 *
 * @internal
 */
final class JsonReader
{
    private string $s;
    private int $p = 0;
    private int $n;

    public function __construct(string $text)
    {
        $this->s = Text::valid($text);
        $this->n = strlen($this->s);
    }

    public function document(): mixed
    {
        $this->ws();
        $v = $this->value(0);
        $this->ws();
        if ($this->p < $this->n) {
            $this->fail('unexpected data after the JSON value');
        }
        return $v;
    }

    private function fail(string $msg): never
    {
        throw new SyntaxError($this->p, 'JSON: ' . $msg);
    }

    private function ws(): void
    {
        $this->p += strspn($this->s, " \t\n\r", $this->p);
    }

    private function value(int $depth): mixed
    {
        if ($depth > Value::MAX_JSON_DEPTH) {
            $this->fail('nested deeper than ' . Value::MAX_JSON_DEPTH . ' levels');
        }
        if ($this->p >= $this->n) {
            $this->fail('unexpected end of input');
        }
        $c = $this->s[$this->p];
        switch ($c) {
            case '{':
                $this->p++;
                $obj = new JsonObject();
                $this->ws();
                if ($this->p < $this->n && $this->s[$this->p] === '}') {
                    $this->p++;
                    return $obj;
                }
                while (true) {
                    $this->ws();
                    if ($this->p >= $this->n || $this->s[$this->p] !== '"') {
                        $this->fail('expected a key');
                    }
                    $k = $this->string();
                    $this->ws();
                    $this->expect(':');
                    $this->ws();
                    $obj->set($k, $this->value($depth + 1));
                    $this->ws();
                    if ($this->p < $this->n && $this->s[$this->p] === ',') {
                        $this->p++;
                        continue;
                    }
                    $this->expect('}');
                    return $obj;
                }
                // no break
            case '[':
                $this->p++;
                $list = [];
                $this->ws();
                if ($this->p < $this->n && $this->s[$this->p] === ']') {
                    $this->p++;
                    return $list;
                }
                while (true) {
                    $this->ws();
                    $list[] = $this->value($depth + 1);
                    $this->ws();
                    if ($this->p < $this->n && $this->s[$this->p] === ',') {
                        $this->p++;
                        continue;
                    }
                    $this->expect(']');
                    return $list;
                }
                // no break
            case '"':
                return $this->string();
        }
        foreach (['true' => true, 'false' => false, 'null' => null] as $word => $val) {
            if (substr($this->s, $this->p, strlen($word)) === $word) {
                $this->p += strlen($word);
                return $val;
            }
        }
        if (preg_match('/\G-?(?:0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?/', $this->s, $m, 0, $this->p) !== 1) {
            $this->fail('unexpected character');
        }
        $tok = $m[0];
        $this->p += strlen($tok);
        if (!isset($m[1]) || ($m[1] === '' && !isset($m[2]))) {
            return Number::integer($tok);
        }
        $f = (float) $tok;
        if (is_infinite($f)) {
            $this->fail('number out of range: ' . substr($tok, 0, 40));
        }
        return $f;
    }

    private function expect(string $c): void
    {
        if ($this->p >= $this->n || $this->s[$this->p] !== $c) {
            $this->fail("expected '$c'");
        }
        $this->p++;
    }

    private function string(): string
    {
        $this->p++; // the opening quote
        $out = '';
        while (true) {
            $len = strcspn($this->s, "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F", $this->p);
            $out .= substr($this->s, $this->p, $len);
            $this->p += $len;
            if ($this->p >= $this->n) {
                $this->fail('unterminated string');
            }
            $c = $this->s[$this->p++];
            if ($c === '"') {
                return $out;
            }
            if ($c !== '\\') {
                $this->p--;
                $this->fail('control character in string');
            }
            if ($this->p >= $this->n) {
                $this->fail('unterminated string');
            }
            $e = $this->s[$this->p++];
            switch ($e) {
                case '"':
                case '\\':
                case '/':
                    $out .= $e;
                    break;
                case 'b':
                    $out .= "\x08";
                    break;
                case 'f':
                    $out .= "\x0C";
                    break;
                case 'n':
                    $out .= "\n";
                    break;
                case 'r':
                    $out .= "\r";
                    break;
                case 't':
                    $out .= "\t";
                    break;
                case 'u':
                    $out .= Text::chr($this->unicodeEscape());
                    break;
                default:
                    $this->fail('invalid escape');
            }
        }
    }

    /** The 4 hex digits after '\u', joining a surrogate pair; a lone surrogate becomes U+FFFD. */
    private function unicodeEscape(): int
    {
        $r = $this->hex4();
        if ($r >= 0xD800 && $r < 0xDC00 && substr($this->s, $this->p, 2) === '\\u') {
            $save = $this->p;
            $this->p += 2;
            $lo = $this->hex4();
            if ($lo >= 0xDC00 && $lo <= 0xDFFF) {
                return 0x10000 + (($r - 0xD800) << 10) + ($lo - 0xDC00);
            }
            $this->p = $save;
        }
        return ($r >= 0xD800 && $r <= 0xDFFF) ? 0xFFFD : $r;
    }

    private function hex4(): int
    {
        $h = substr($this->s, $this->p, 4);
        if (preg_match('/^[0-9a-fA-F]{4}\z/', $h) !== 1) {
            $this->fail('invalid unicode escape');
        }
        $this->p += 4;
        return (int) hexdec($h);
    }
}
