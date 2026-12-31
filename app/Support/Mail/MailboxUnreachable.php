<?php

namespace App\Support\Mail;

use App\Support\ErrorReporter;
use RuntimeException;

/**
 * The mail server gave no connection. Often gone at the next try two minutes later, so it becomes an error
 * for the admin only when it lasts ({@see ErrorReporter}).
 */
class MailboxUnreachable extends RuntimeException
{
    public function __construct(public readonly string $host, string $reason)
    {
        parent::__construct('Mailbox not reachable: '.$reason);
    }
}
