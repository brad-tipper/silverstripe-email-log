<?php

namespace BradTipper\EmailLog;

use SilverStripe\Core\Injector\Injectable;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\FailedMessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mime\Email;

/**
 * Hears from the mail transport what happened to each email.
 */
class EmailLogSubscriber implements EventSubscriberInterface
{
    use Injectable;

    public static function getSubscribedEvents(): array
    {
        return [
            SentMessageEvent::class => 'onSent',
            FailedMessageEvent::class => 'onFailed',
        ];
    }

    public function onSent(SentMessageEvent $event): void
    {
        $sent = $event->getMessage();
        $message = $sent->getOriginalMessage();
        if ($message instanceof Email) {
            EmailLogger::singleton()->record($message, 'sent', messageId: $sent->getMessageId());
        }
    }

    public function onFailed(FailedMessageEvent $event): void
    {
        $message = $event->getMessage();
        if ($message instanceof Email) {
            EmailLogger::singleton()->record($message, 'failed', error: $event->getError());
        }
    }
}
