<?php

declare(strict_types=1);

namespace TaborovaJizda\Theme\Mail;

/** Data sent as an IMAP literal ({length} then the bytes), for text that cannot be quoted. */
final class ImapLiteral
{
    public function __construct(public readonly string $data)
    {
    }
}
