<?php

declare(strict_types=1);

namespace App\Infrastructure\Email;

use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;

class SmtpEmailSender
{
    public function __construct(private readonly string $dsn, private readonly string $from)
    {
    }

    public function send(string $recipient, string $subject, string $body): void
    {
        if ($this->dsn === '' || !str_starts_with($this->dsn, 'smtp') || !filter_var($this->from, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('SMTP is not configured.');
        }
        $message = (new Email())->from($this->from)->to($recipient)->subject($subject)->text($body);
        (new Mailer(Transport::fromDsn($this->dsn)))->send($message);
    }
}
