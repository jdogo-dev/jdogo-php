<?php

declare(strict_types=1);

namespace JDogo;

/**
 * An integer beyond 64 bits, kept exactly as its decimal digits. The decoders return a plain PHP int
 * for every integer that fits, so each integer has one representation; BigInt::of does the same.
 */
final class BigInt implements \JsonSerializable, \Stringable
{
    /** Canonical digits: an optional '-', no leading zeros, never "-0". */
    public readonly string $digits;

    /**
     * @param string $digits an integer such as "18446744073709551616" or "-12" (leading zeros allowed)
     */
    public function __construct(string $digits)
    {
        if (preg_match('/^-?[0-9]+\z/', $digits) !== 1) {
            throw new \InvalidArgumentException("not an integer: $digits");
        }
        $this->digits = self::canonical($digits);
    }

    /**
     * Returns a PHP int when the integer fits in 64 bits, otherwise a BigInt.
     */
    public static function of(string $digits): int|self
    {
        $b = new self($digits);
        return self::fitsInt($b->digits) ? (int) $b->digits : $b;
    }

    /** @internal */
    public static function canonical(string $digits): string
    {
        $neg = $digits[0] === '-';
        $body = ltrim($neg ? substr($digits, 1) : $digits, '0');
        if ($body === '') {
            return '0';
        }
        return $neg ? '-' . $body : $body;
    }

    /** @internal Whether canonical digits fit in a PHP int. */
    public static function fitsInt(string $c): bool
    {
        $neg = $c[0] === '-';
        $len = strlen($c) - ($neg ? 1 : 0);
        if ($len !== 19) {
            return $len < 19;
        }
        $body = $neg ? substr($c, 1) : $c;
        return strcmp($body, $neg ? '9223372036854775808' : '9223372036854775807') <= 0;
    }

    public function isNegative(): bool
    {
        return $this->digits[0] === '-';
    }

    public function __toString(): string
    {
        return $this->digits;
    }

    /**
     * json_encode writes the digits as a JSON string, since PHP's JSON writer has no exact big
     * integers; JDogo::toJson writes them as a bare number.
     */
    public function jsonSerialize(): string
    {
        return $this->digits;
    }
}
