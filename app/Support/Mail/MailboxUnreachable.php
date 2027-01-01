<?php

namespace App\Support\Mail;

use App\Support\ErrorReporter;
use RuntimeException;

/**
 * The mail server gave no connection, or said that it cannot right now. Often gone at the next try two minutes later, so it becomes an error
 * for the admin only when it lasts ({@see ErrorReporter}).
 */
class MailboxUnreachable extends RuntimeException
{
    public function __construct(public readonly string $host, string $reason, bool $isAnswer = false)
    {
        parent::__construct($isAnswer ? $reason : 'Mailbox not reachable: '.$reason);
    }
}
