<?php

namespace BradTipper\EmailLog\Tests;

use BradTipper\EmailLog\EmailLogger;
use BradTipper\EmailLog\Model\EmailLogEntry;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Security\Member;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;

abstract class EmailLogTestCase extends FunctionalTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(EmailLogger::class, 'throw_errors', true);
        Config::modify()->set(Email::class, 'admin_email', 'site@example.com');
        // Silverstripe's test mailer skips the transport, so use the real mailer with one which discards
        $this->useTransport(new NullTransport($this->dispatcher()));
        $this->logOut();
    }

    protected function useTransport(TransportInterface $transport): void
    {
        Injector::inst()->registerService(new Mailer($transport), MailerInterface::class);
    }

    protected function dispatcher(): object
    {
        return Injector::inst()->get(EventDispatcherInterface::class . '.mailer');
    }

    protected function email(string $to = 'to@example.com', string $subject = 'Hello'): Email
    {
        return Email::create()
            ->setTo($to)
            ->setSubject($subject)
            ->html('<p>Hi there</p>')
            ->text('Hi there');
    }

    protected function last(): EmailLogEntry
    {
        $entry = EmailLogEntry::get()->sort('ID', 'DESC')->first();
        $this->assertNotNull($entry, 'Nothing was logged');
        return $entry;
    }

    protected function member(string $email): Member
    {
        $member = Member::create(['FirstName' => 'Sam', 'Email' => $email]);
        $member->write();
        return $member;
    }
}
