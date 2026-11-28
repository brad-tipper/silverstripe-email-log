<?php

namespace BradTipper\EmailLog\Tests;

use BradTipper\EmailLog\EmailLogger;
use BradTipper\EmailLog\Model\EmailLogEntry;
use BradTipper\EmailLog\Model\EmailLogRecipient;
use BradTipper\EmailLog\Tasks\PruneEmailLogTask;
use BradTipper\EmailLog\Tests\Stubs\ContextProvider;
use BradTipper\EmailLog\Tests\Stubs\FailingTransport;
use BradTipper\EmailLog\Tests\Stubs\VetoExtension;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Config;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Security\MemberAuthenticator\LostPasswordHandler;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Mailer\Exception\TransportException;

class LoggingTest extends EmailLogTestCase
{
    private function configure(string $key, mixed $value): void
    {
        Config::modify()->set(EmailLogger::class, $key, $value);
    }

    public function testSentEmailIsLoggedOnce(): void
    {
        $email = $this->email()
            ->setCC('cc@example.com')
            ->setBCC('bcc@example.com')
            ->setReplyTo('reply@example.com');
        $email->addAttachmentFromData('secret file contents', 'notes.txt', 'text/plain');
        $email->send();

        $this->assertSame(1, EmailLogEntry::get()->count());
        $entry = $this->last();
        $this->assertSame('sent', $entry->Status);
        $this->assertSame('Hello', $entry->Subject);
        $this->assertSame('site@example.com', $entry->From);
        $this->assertSame('to@example.com', $entry->To);
        $this->assertSame('cc@example.com', $entry->Cc);
        $this->assertSame('bcc@example.com', $entry->Bcc);
        $this->assertSame('reply@example.com', $entry->ReplyTo);
        $this->assertStringContainsString('Hi there', $entry->HTMLBody);
        $this->assertStringContainsString('Hi there', $entry->TextBody);
        $this->assertNotEmpty($entry->MessageID);
        $this->assertSame(
            [['name' => 'notes.txt', 'type' => 'text/plain', 'size' => 20]],
            $entry->getJSON('Attachments')
        );
        $this->assertStringNotContainsString('secret file contents', json_encode($entry->toMap()));
        $this->assertSame(['to', 'cc', 'bcc'], $entry->Recipients()->sort('ID')->column('Type'));
    }

    public function testFailedEmailIsLoggedAndStillThrows(): void
    {
        $this->useTransport(new FailingTransport($this->dispatcher()));

        try {
            $this->email()->send();
            $this->fail('The transport error should reach the caller');
        } catch (TransportException) {
        }

        $this->assertSame(1, EmailLogEntry::get()->count());
        $this->assertSame('failed', $this->last()->Status);
        // The mail server password in the error is not kept
        $this->assertSame('Cannot connect to smtp://[redacted]@mail.example.com', $this->last()->Error);
    }

    public function testRecordsWhoTriggeredTheEmail(): void
    {
        $sender = $this->member('sender@example.com');
        $this->logInAs($sender);

        $this->email()->send();

        $entry = $this->last();
        $this->assertSame((int) $sender->ID, (int) $entry->ActorID);
        $this->assertSame('Sam', $entry->ActorName);
        $this->assertSame('sender@example.com', $entry->ActorEmail);

        $sender->delete();
        $this->assertSame('Sam', $this->last()->ActorName);
    }

    public function testQueuedJobEmailsBelongToTheRunAsMember(): void
    {
        $runner = $this->member('runner@example.com');
        // How queuedjobs sets its "run as" member from the command line
        $_SESSION['loggedInAs'] = $runner->ID;
        try {
            $this->email()->send();
        } finally {
            unset($_SESSION['loggedInAs']);
        }
        $this->assertSame((int) $runner->ID, (int) $this->last()->ActorID);

        $this->email()->send();
        $this->assertSame('System', $this->last()->ActorName);
    }

    public function testUrlTokensAreRedacted(): void
    {
        $this->email(subject: 'Open https://x.test/a?token=SUBJ123')
            ->html('<a href="https://x.test/Security/changepassword?m=5&amp;t=HTML123&amp;page=2">Reset</a>')
            ->text('https://x.test/invite?api_key=TEXT123&utm_source=news#top')
            ->send();

        $entry = $this->last();
        $stored = $entry->Subject . $entry->HTMLBody . $entry->TextBody;
        foreach (['SUBJ123', 'HTML123', 'TEXT123'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        $this->assertStringContainsString('?m=5&amp;t=[redacted]&amp;page=2', $entry->HTMLBody);
        $this->assertStringContainsString('api_key=[redacted]&utm_source=news#top', $entry->TextBody);
    }

    public function testCustomPatternsAndFailingClosed(): void
    {
        $this->configure('redact_patterns', ['pin' => '/PIN \d+/']);
        $this->email()->text('Your PIN 4821 is here')->send();
        $this->assertSame('Your [redacted] is here', $this->last()->TextBody);

        $this->configure('redact_patterns', ['broken' => '/(unclosed/']);
        $this->email()->text('Your PIN 4821 is here')->send();
        $this->assertSame('[not stored: redaction failed]', $this->last()->TextBody);
    }

    public function testPasswordResetBodyIsNeverStored(): void
    {
        $member = $this->member('forgetful@example.com');
        $handler = LostPasswordHandler::create('Security/lostpassword');
        $send = new \ReflectionMethod($handler, 'sendEmail');

        $send->invoke($handler, $member, 'LIVE-RESET-TOKEN');

        $entry = $this->last();
        $this->assertSame('forgetful@example.com', $entry->To);
        $this->assertTrue((bool) $entry->BodyHidden);
        $this->assertNull($entry->HTMLBody);
        $this->assertNull($entry->TextBody);
        $this->assertStringNotContainsString('LIVE-RESET-TOKEN', json_encode($entry->toMap()));

        // Even with the template switched back on, the token itself is redacted
        $this->configure('hide_body_templates', ['forgot_password' => false]);
        $send->invoke($handler, $member, 'LIVE-RESET-TOKEN');
        $this->assertNotEmpty($this->last()->HTMLBody);
        $this->assertStringNotContainsString('LIVE-RESET-TOKEN', json_encode($this->last()->toMap()));
    }

    public function testBodiesCanBeHiddenTruncatedOrSwitchedOff(): void
    {
        $this->configure('hide_body_subjects', ['codes' => 'your code*']);
        $this->email(subject: 'Your code is inside')->send();
        $this->assertTrue((bool) $this->last()->BodyHidden);
        $this->assertNull($this->last()->TextBody);

        $this->configure('max_body_length', 2);
        $this->email()->send();
        $this->assertSame('Hi…', $this->last()->TextBody);

        $this->configure('record_body', false);
        $this->email()->send();
        $this->assertNull($this->last()->HTMLBody);
        $this->assertNull($this->last()->TextBody);
    }

    public function testExclusions(): void
    {
        $this->configure('exclude_subjects', ['noise' => 'Health check*']);
        $this->configure('exclude_recipients', ['internal' => '*@internal.test']);
        $this->configure('exclude_templates', ['reset' => '*ForgotPasswordEmail']);

        $this->email(subject: 'Health check 1')->send();
        $this->email('bot@internal.test')->send();
        $this->email()->setHTMLTemplate('SilverStripe\\Control\\Email\\ForgotPasswordEmail')->send();
        $this->assertSame(0, EmailLogEntry::get()->count());

        // One outside recipient is enough to log it
        $this->email('bot@internal.test')->setCC('person@example.com')->send();
        $this->assertSame(1, EmailLogEntry::get()->count());

        $this->configure('enabled', false);
        $this->email()->send();
        EmailLogger::singleton()->withoutLogging(fn () => $this->email()->send());
        $this->assertSame(1, EmailLogEntry::get()->count());
    }

    public function testRedirectedEmailsKeepTheOriginalRecipient(): void
    {
        Config::modify()->set(Email::class, 'send_all_emails_to', 'dev@example.com');

        $this->email('customer@example.com')->send();

        $this->assertSame('dev@example.com', $this->last()->To);
        $this->assertSame('customer@example.com', $this->last()->OriginalTo);
    }

    public function testCustomData(): void
    {
        $this->configure('context_providers', ['tenant' => ContextProvider::class]);

        EmailLogger::singleton()->withData(
            ['order' => 'A1', 'api_token' => 'abc', 'link' => 'https://x.test/?token=abc'],
            fn () => $this->email()->send()
        );

        $this->assertSame(
            [
                'order' => 'A1',
                'api_token' => '[redacted]',
                'link' => 'https://x.test/?token=[redacted]',
                'tenant' => 'acme',
            ],
            $this->last()->getJSON('ExtraData')
        );
        // The data only applies inside the callback
        $this->email()->send();
        $this->assertSame(['tenant' => 'acme'], $this->last()->getJSON('ExtraData'));
    }

    public function testExtensionsCanVeto(): void
    {
        EmailLogger::add_extension(VetoExtension::class);
        try {
            EmailLogger::create()->record($this->email(subject: 'veto me'), 'sent');
            EmailLogger::create()->record($this->email(subject: 'keep me'), 'sent');
        } finally {
            EmailLogger::remove_extension(VetoExtension::class);
        }

        $this->assertSame(['keep me'], EmailLogEntry::get()->column('Subject'));
    }

    public function testLoggingFailureDoesNotBreakSending(): void
    {
        $this->configure('throw_errors', false);
        $this->configure('context_providers', ['bad' => \stdClass::class]);

        $this->email()->send();

        $this->assertSame(0, EmailLogEntry::get()->count());
    }

    public function testPruneRemovesEntriesAndTheirRecipients(): void
    {
        DBDatetime::set_mock_now('2020-01-01 00:00:00');
        $this->email(subject: 'old')->send();
        DBDatetime::clear_mock_now();
        $this->email(subject: 'new')->send();

        $buffer = new BufferedOutput();
        $task = PruneEmailLogTask::create();
        $input = new ArrayInput(['--days' => '30'], new InputDefinition($task->getOptions()));
        $exit = $task->run($input, new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: $buffer));

        $this->assertSame(0, $exit);
        $this->assertSame(['new'], EmailLogEntry::get()->column('Subject'));
        $this->assertSame(1, EmailLogRecipient::get()->count());
        $this->assertStringContainsString('Deleted 1 entries', $buffer->fetch());
    }
}
