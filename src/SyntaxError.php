<?php

declare(strict_types=1);

namespace JDogo;

/** Text that is not a valid JDogo document (or, from JDogo::fromJson, not valid JSON). */
final class SyntaxError extends JDogoException
{
    /**
     * @param int $offset byte offset in the text, after a byte-order mark and trailing line endings are removed
     * @param string $detail what was wrong
     */
    public function __construct(public readonly int $offset, public readonly string $detail)
    {
        parent::__construct("Invalid JDogo document at offset $offset: $detail");
    }
}
