<?php

namespace BradTipper\EmailLog;

use BradTipper\EmailLog\Model\EmailLogEntry;
use BradTipper\EmailLog\Model\EmailLogRecipient;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\Email\Email as SilverstripeEmail;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\NullHTTPRequest;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLDelete;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Writes email log entries. Emails are logged automatically; use this to add data or skip logging:
 *
 *     EmailLogger::singleton()->withData(['order' => 'A1'], fn () => $email->send());
 */
class EmailLogger
{
    use Configurable;
    use Extensible;
    use Injectable;

    private const REDACTED = '[redacted]';

    private static bool $enabled = true;

    private int $suspended = 0;

    private bool $writing = false;

    private array $data = [];

    /**
     * Send emails without logging them.
     */
    public function withoutLogging(callable $callback): mixed
    {
        $this->suspended++;
        try {
            return $callback();
        } finally {
            $this->suspended--;
        }
    }

    /**
     * Attach custom data to any email sent by the callback.
     */
    public function withData(array $data, callable $callback): mixed
    {
        $previous = $this->data;
        $this->data = array_merge($previous, $data);
        try {
            return $callback();
        } finally {
            $this->data = $previous;
        }
    }

    /**
     * Record an email as 'sent' or 'failed'. Returns null if it was not logged.
     * By default this never throws, as the caller is in the middle of sending.
     */
    public function record(
        Email $email,
        string $status,
        ?Throwable $error = null,
        string $messageId = ''
    ): ?EmailLogEntry {
        // `writing` stops providers and hooks which send email from logging recursively
        if ($this->suspended > 0 || $this->writing || !static::config()->get('enabled')) {
            return null;
        }

        $this->writing = true;
        try {
            return $this->write($email, $status, $error, $messageId);
        } catch (Throwable $e) {
            if (static::config()->get('throw_errors')) {
                throw $e;
            }
            Injector::inst()->get(LoggerInterface::class)->error(
                "Email log: could not record an email: {$e->getMessage()}",
                ['exception' => $e]
            );
            return null;
        } finally {
            $this->writing = false;
        }
    }

    /**
     * Delete entries older than the given number of days. Returns how many were deleted.
     */
    public function prune(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }
        $cutoff = date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() - $days * 86400);
        $entries = DataObject::getSchema()->tableName(EmailLogEntry::class);
        $recipients = DataObject::getSchema()->tableName(EmailLogRecipient::class);

        // Single queries, so pruning stays quick on large tables
        SQLDelete::create(
            "\"{$recipients}\"",
            ["\"EntryID\" IN (SELECT \"ID\" FROM \"{$entries}\" WHERE \"Created\" < ?)" => $cutoff]
        )->execute();
        SQLDelete::create("\"{$entries}\"", ['"Created" < ?' => $cutoff])->execute();

        return DB::affected_rows();
    }

    /**
     * Who is acting: the signed-in member, or on the command line the member a queued job runs as.
     */
    public function currentUser(): ?Member
    {
        $user = Security::getCurrentUser();
        // With no controller, queuedjobs only records its "run as" member in the session
        if (!$user && Director::is_cli() && !empty($_SESSION['loggedInAs'])) {
            $user = Member::get()->byID((int) $_SESSION['loggedInAs']);
        }
        return $user;
    }

    /**
     * Remove secrets from text. If a pattern cannot be applied, nothing is kept.
     */
    public function redact(string $text): string
    {
        $params = static::config()->get('redact_params') ?? [];
        $clean = preg_replace_callback(
            '/([?&](?:amp;)?)([\w.\-\[\]%]+)=([^&"\'<>\s#)]+)/',
            fn (array $match) => $this->matches(urldecode($match[2]), $params)
                ? $match[1] . $match[2] . '=' . self::REDACTED
                : $match[0],
            $text
        );
        // Credentials in a URL, such as a mail server address in an error message
        if ($clean !== null) {
            $clean = preg_replace('#(\w+://)[^/\s"\'<>@]+:[^/\s"\'<>@]+@#', '$1' . self::REDACTED . '@', $clean);
        }
        foreach (array_filter(static::config()->get('redact_patterns') ?? []) as $pattern) {
            if ($clean === null) {
                break;
            }
            $clean = @preg_replace($pattern, self::REDACTED, $clean);
        }
        if ($clean === null) {
            Injector::inst()->get(LoggerInterface::class)->error(
                'Email log: redaction failed, so the text was not stored. Check redact_patterns.'
            );
            return '[not stored: redaction failed]';
        }
        return $clean;
    }

    private function write(Email $email, string $status, ?Throwable $error, string $messageId): ?EmailLogEntry
    {
        $to = $email->getTo();
        $cc = $email->getCc();
        $bcc = $email->getBcc();
        $template = $this->templateOf($email);
        $names = array_filter([$template, get_class($email)]);
        $subject = (string) $email->getSubject();

        if ($this->isExcluded($names, $subject, array_merge($to, $cc, $bcc))) {
            return null;
        }

        $entry = EmailLogEntry::create();
        $entry->Status = $status;
        $entry->Subject = $this->clip($this->redact($subject), 998);
        $entry->From = $this->addresses($email->getFrom());
        $entry->To = $this->addresses($to);
        $entry->Cc = $this->addresses($cc);
        $entry->Bcc = $this->addresses($bcc);
        $entry->ReplyTo = $this->addresses($email->getReplyTo());
        // Set by Silverstripe when send_all_emails_to redirects mail
        $original = $email->getHeaders()->get('X-Original-To');
        $entry->OriginalTo = $original ? $original->getBodyAsString() : null;
        $entry->EmailClass = get_class($email);
        $entry->Template = $this->clip($template, 255);
        $entry->MessageID = $this->clip($messageId, 255);
        $entry->Error = $error ? $this->clip($this->redact($error->getMessage()), 5000) : null;
        $entry->setJSON('Attachments', $this->attachments($email));

        $hidden = !static::config()->get('record_body')
            || $this->matchesAny($names, static::config()->get('hide_body_templates') ?? [])
            || $this->matches($subject, static::config()->get('hide_body_subjects') ?? []);
        $entry->BodyHidden = $hidden;
        if (!$hidden) {
            $entry->HTMLBody = $this->body($email->getHtmlBody(), $email->getHtmlCharset());
            $entry->TextBody = $this->body($email->getTextBody(), $email->getTextCharset());
        }

        $this->describeRequest($entry);

        $data = $this->data;
        foreach (array_filter(static::config()->get('context_providers') ?? []) as $providerClass) {
            $provider = Injector::inst()->get($providerClass);
            if (!$provider instanceof EmailContextProvider) {
                throw new InvalidArgumentException("{$providerClass} must implement EmailContextProvider");
            }
            $data = array_merge($data, $provider->getEmailContext($email, $data));
        }
        $entry->setJSON('ExtraData', $this->sanitise($data));

        // Any extension returning false stops the entry being saved
        $results = $this->extend('onBeforeEmailLog', $entry, $email);
        if (in_array(false, $results, true)) {
            return null;
        }

        $entry->write();
        $this->writeRecipients($entry, ['to' => $to, 'cc' => $cc, 'bcc' => $bcc]);
        $this->extend('onAfterEmailLog', $entry, $email);

        return $entry;
    }

    /**
     * One row per address, linked to the member who has it, for the member's Emails tab.
     *
     * @param array<string, Address[]> $groups
     */
    private function writeRecipients(EmailLogEntry $entry, array $groups): void
    {
        $emails = [];
        foreach ($groups as $addresses) {
            foreach ($addresses as $address) {
                $emails[] = $address->getAddress();
            }
        }
        if (!$emails) {
            return;
        }
        $members = [];
        foreach (Member::get()->filter('Email', array_unique($emails)) as $member) {
            $members[strtolower($member->Email)] = (int) $member->ID;
        }

        foreach ($groups as $type => $addresses) {
            foreach ($addresses as $address) {
                $recipient = EmailLogRecipient::create();
                $recipient->Type = $type;
                $recipient->Address = $this->clip($address->getAddress(), 254);
                $recipient->MemberID = $members[strtolower($address->getAddress())] ?? 0;
                $recipient->EntryID = $entry->ID;
                $recipient->write();
            }
        }
    }

    private function describeRequest(EmailLogEntry $entry): void
    {
        $isCli = Director::is_cli();
        $actor = $this->currentUser();
        if ($actor) {
            $entry->ActorID = (int) $actor->ID;
            $entry->ActorName = $this->clip(trim((string) $actor->getName()) ?: (string) $actor->Email, 255);
            $entry->ActorEmail = $this->clip((string) $actor->Email, 255);
        } else {
            $entry->ActorName = $isCli ? 'System' : 'Anonymous';
        }

        $entry->Source = $isCli ? 'cli' : 'web';
        $request = Controller::curr()?->getRequest();
        if (!$request instanceof HTTPRequest || $request instanceof NullHTTPRequest) {
            return;
        }
        if (!$isCli) {
            // Path only: query strings can carry password reset and login tokens
            $path = ltrim((string) $request->getURL(), '/');
            $entry->URL = $this->clip('/' . $path, 2048);
            if (preg_match('#^admin(/|$)#', $path)) {
                $entry->Source = 'cms';
            }
        }
        $ip = (string) $request->getIP();
        if (static::config()->get('record_ip') && $ip !== '') {
            $entry->IP = static::config()->get('anonymise_ip') ? $this->anonymise($ip) : $ip;
        }
        if (static::config()->get('record_user_agent')) {
            $entry->UserAgent = $this->clip((string) $request->getHeader('User-Agent'), 500);
        }
    }

    private function isExcluded(array $names, string $subject, array $recipients): bool
    {
        if (
            $this->matchesAny($names, static::config()->get('exclude_templates') ?? [])
            || $this->matches($subject, static::config()->get('exclude_subjects') ?? [])
        ) {
            return true;
        }
        $patterns = array_filter(static::config()->get('exclude_recipients') ?? []);
        if (!$patterns || !$recipients) {
            return false;
        }
        foreach ($recipients as $address) {
            if (!$this->matches($address->getAddress(), $patterns)) {
                return false;
            }
        }
        return true;
    }

    private function templateOf(Email $email): string
    {
        if (!$email instanceof SilverstripeEmail) {
            return '';
        }
        // An array is the list of templates Silverstripe would try, not one that was chosen
        $template = $email->getHTMLTemplate();
        return is_string($template) ? $template : '';
    }

    /**
     * Names, types and sizes only; the files themselves are not kept.
     */
    private function attachments(Email $email): array
    {
        $attachments = [];
        foreach ($email->getAttachments() as $part) {
            $attachments[] = [
                'name' => (string) $part->getFilename(),
                'type' => $part->getContentType(),
                'size' => strlen($part->getBody()),
            ];
        }
        return $attachments;
    }

    private function body(mixed $body, ?string $charset): ?string
    {
        if (is_resource($body)) {
            rewind($body);
            $body = stream_get_contents($body);
        }
        if (!is_string($body) || $body === '') {
            return null;
        }
        if ($charset && strcasecmp($charset, 'utf-8') !== 0) {
            $body = mb_convert_encoding($body, 'UTF-8', $charset);
        }
        // Redact before truncating, so a cut cannot leave part of a token unmatched
        $body = $this->redact(mb_scrub($body, 'UTF-8'));
        $max = (int) static::config()->get('max_body_length');
        return $max > 0 && mb_strlen($body) > $max ? mb_substr($body, 0, $max) . '…' : $body;
    }

    private function sanitise(array $data): array
    {
        $clean = [];
        $fields = static::config()->get('redact_fields') ?? [];
        foreach ($data as $key => $value) {
            if (is_string($key) && $this->matches($key, $fields)) {
                $clean[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $clean[$key] = $this->sanitise($value);
            } elseif ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
                $clean[$key] = $value;
            } elseif (is_string($value) || $value instanceof \Stringable) {
                $clean[$key] = $this->redact(mb_scrub((string) $value, 'UTF-8'));
            } else {
                $clean[$key] = '[' . get_debug_type($value) . ']';
            }
        }
        return $clean;
    }

    /**
     * @param Address[] $addresses
     */
    private function addresses(array $addresses): ?string
    {
        return implode(', ', array_map(fn (Address $address) => $address->toString(), $addresses)) ?: null;
    }

    private function matches(string $value, array $patterns): bool
    {
        foreach (array_filter($patterns) as $pattern) {
            // No escaping, so the backslashes in class names are matched literally
            if (fnmatch(strtolower($pattern), strtolower($value), FNM_NOESCAPE)) {
                return true;
            }
        }
        return false;
    }

    private function matchesAny(array $values, array $patterns): bool
    {
        foreach ($values as $value) {
            if ($this->matches($value, $patterns)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Zero the last octet of IPv4, or the last 80 bits of IPv6.
     */
    private function anonymise(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return '';
        }
        $zeroBytes = strlen($packed) === 4 ? 1 : 10;
        return (string) inet_ntop(substr($packed, 0, -$zeroBytes) . str_repeat("\0", $zeroBytes));
    }

    private function clip(string $value, int $length): string
    {
        return mb_substr(mb_scrub($value, 'UTF-8'), 0, $length);
    }
}
