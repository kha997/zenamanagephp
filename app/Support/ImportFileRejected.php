<?php

declare(strict_types=1);

namespace App\Support;

/** OWN-2026-024 S0.45 — an import file that is not stored: the reason, and the faulty rows when there are any. */
final class ImportFileRejected extends \RuntimeException
{
    /** @param list<array{row: int, message: string}> $rowErrors */
    public function __construct(string $message, public readonly array $rowErrors = [])
    {
        parent::__construct($message);
    }
}
