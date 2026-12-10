<?php

namespace App\Emails;

/**
 * What an email says, as plain values the layout escapes. Only the recipient's own data goes in.
 */
final readonly class EmailContent
{
    /**
     * @param  list<string>  $lines
     * @param  list<array{0: string, 1: string}>  $rows  Label and value pairs, shown as a table
     */
    public function __construct(
        public string $heading,
        public array $lines = [],
        public array $rows = [],
        public ?string $actionLabel = null,
        public ?string $actionUrl = null,
        public ?string $footnote = null,
    ) {
        if ($actionUrl !== null) {
            EmailLink::assertSigned($actionUrl);
        }
    }
}
