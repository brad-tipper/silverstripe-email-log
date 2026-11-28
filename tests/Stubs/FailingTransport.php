<?php

namespace BradTipper\EmailLog\Tests\Stubs;

use SilverStripe\Dev\TestOnly;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

class FailingTransport extends AbstractTransport implements TestOnly
{
    protected function doSend(SentMessage $message): void
    {
        throw new TransportException('Cannot connect to smtp://user:hunter2@mail.example.com');
    }

    public function __toString(): string
    {
        return 'failing://';
    }
}
