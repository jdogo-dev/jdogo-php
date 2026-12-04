<?php

declare(strict_types=1);

namespace JDogo;

/**
 * A JSON object that keeps its keys in insertion order, the type decoded objects come back as.
 *
 * PHP arrays cannot tell `{}` from `[]`, or a list from an object with the keys "0", "1", ...; this
 * class can. Keys are always strings: `$obj["1"]` and `$obj[1]` are the same key, and keys() returns
 * "1". A new key goes last; setting an existing key keeps its position.
 *
 * @implements \ArrayAccess<string|int, mixed>
 * @implements \IteratorAggregate<string, mixed>
 */
final class JsonObject implements \ArrayAccess, \IteratorAggregate, \Countable, \JsonSerializable
{
    /** @var array<array-key, mixed> PHP turns keys such as "1" into ints; (string) gives them back exactly. */
    private array $data = [];

    /**
     * @param iterable<array-key, mixed> $entries keys and values, in order
     */
    public function __construct(iterable $entries = [])
    {
        foreach ($entries as $k => $v) {
            $this->data[(string) $k] = $v;
        }
    }

    /**
     * Builds an object from alternating keys and values: `JsonObject::of('id', 1, 'name', 'Ana')`.
     */
    public static function of(mixed ...$pairs): self
    {
        if (count($pairs) % 2 !== 0) {
            throw new \InvalidArgumentException('JsonObject::of takes key and value pairs');
        }
        $o = new self();
        for ($i = 0; $i < count($pairs); $i += 2) {
            if (!is_string($pairs[$i]) && !is_int($pairs[$i])) {
                throw new \InvalidArgumentException('JsonObject::of: keys must be strings');
            }
            $o->data[(string) $pairs[$i]] = $pairs[$i + 1];
        }
        return $o;
    }

    public function get(string|int $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function set(string|int $key, mixed $value): void
    {
        $this->data[(string) $key] = $value;
    }

    /** Whether the key is present (its value may be null). */
    public function has(string|int $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function remove(string|int $key): void
    {
        unset($this->data[$key]);
    }

    /** @return list<string> the keys, in order */
    public function keys(): array
    {
        return array_map('strval', array_keys($this->data));
    }

    /** @return list<mixed> the values, in key order */
    public function values(): array
    {
        return array_values($this->data);
    }

    /**
     * The entries as a PHP array, in order. Integer-like keys come back as PHP ints, as PHP stores them.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    public function count(): int
    {
        return count($this->data);
    }

    /** @return \Generator<string, mixed> */
    public function getIterator(): \Generator
    {
        foreach ($this->data as $k => $v) {
            yield (string) $k => $v;
        }
    }

    /** isset($obj[$key]): false for a null value, as with arrays; has() tells whether the key is present. */
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->data[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->data[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            throw new \InvalidArgumentException('JsonObject needs a key: $obj[] = ... is not allowed');
        }
        $this->data[(string) $offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->data[$offset]);
    }

    /** json_encode writes the object with its keys in order, `{}` when empty. */
    public function jsonSerialize(): \stdClass
    {
        return (object) $this->data;
    }
}
