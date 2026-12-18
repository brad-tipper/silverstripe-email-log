> **Beta:** this repo is considered beta and should not be used in production.

# silverstripe-email-log

[![CI](https://github.com/brad-tipper/silverstripe-email-log/actions/workflows/ci.yml/badge.svg)](https://github.com/brad-tipper/silverstripe-email-log/actions/workflows/ci.yml)

A log of every email a Silverstripe site sends: what, to whom, whether it failed and who triggered it. Configured in YAML. A sister module to [silverstripe-activity-log](https://github.com/brad-tipper/silverstripe-activity-log); each works without the other.

Silverstripe 6, PHP 8.3+. Uses [Queued Jobs](https://github.com/symbiote/silverstripe-queuedjobs), which Composer installs with it.

## Install

The package is not on Packagist, so add its repository first:

```sh
composer config repositories.email-log vcs https://github.com/brad-tipper/silverstripe-email-log
composer require bradtipper/silverstripe-email-log:^0.1
vendor/bin/sake db:build --flush
```

Emails are logged straight away, with no code changes. Find them under **Email log** in the CMS. To have old entries removed, make sure the [job queue runs](#retention).

## What is logged

Each email: status (sent or failed, with the error), subject, from, to, cc, bcc, reply-to, HTML and plain text bodies, attachment names, types and sizes (not the files), template, message ID, and the time, IP address, user agent and request path.

**Sent** means your mail transport accepted it. It does not prove delivery, and bounces are not tracked.

**Who triggered it** is the signed-in user, or the member a queued job runs as. Otherwise it is `System` (command line) or `Anonymous` (visitor). Their name and email are stored, so entries still read correctly after the account is deleted.

When `send_all_emails_to` redirects mail, the original recipient is kept too.

## In the CMS

- **Tabs** for All emails, Sent and Failed, each a GridField you can [change or add to](docs/configuration.md#views-and-columns).
- **Search** by date range, status, recipient, sender, subject, user or template.
- **Detail view** with a preview of the message. Scripts cannot run in it, and remote images are not loaded.
- **CSV export**, without message bodies by default.
- **Emails tab** on each member: **emails sent to this user** and **emails triggered by this user**. Emails are linked to the member who had the address when they were sent.

Access needs the "Access to 'Email log' section" permission (administrators have it). Entries cannot be added, edited or deleted in the CMS.

## Configure

Put your YAML in `app/_config/email-log.yml`. The `After` line is required, otherwise the module's defaults win.

```yaml
---
Name: email-log-project
After: 'silverstripe-email-log/*'
---
BradTipper\EmailLog\EmailLogger:
  retention_days: 30
  hide_body_templates:
    form_submissions: 'email/SubmittedFormEmail'
  exclude_subjects:
    monitoring: 'Health check*'
```

See [configuration](docs/configuration.md) for every option, custom data and extension points.

## Retention

Entries are kept for `retention_days` (default 90, `0` for ever). A queued job removes older ones. `db:build` queues it, and each run queues the next.

`prune_schedule` sets when, as a [PHP relative time](https://www.php.net/manual/en/datetime.formats.php#datetime.formats.relative) in PHP's time zone: `'tomorrow 02:00'` (the default), `'next sunday 03:00'` or `'+6 hours'`. It is not a cron expression. A value that does not give a future time is reported to the error log and the default is used. `false` turns the job off. Run `db:build` after changing it.

**Jobs only run if the queue is processed.** If your site does not already do this for Queued Jobs, add a cron entry:

```cron
* * * * * cd /path/to/site && vendor/bin/sake tasks:ProcessJobQueueTask
```

To prune by hand:

```sh
vendor/bin/sake tasks:prune-email-log --days=30    # omit --days to use retention_days
```

## Privacy and security

Anyone who can open the log can read the stored emails, so give access with care.

- Silverstripe's password reset email is logged **without its body**.
- URL parameters such as `token`, `t`, `key` and `signature` are stored as `[redacted]`, as are mail server passwords in errors.
- Redaction cannot recognise every secret. A one-time code, a generated password, or a token in a URL path will be stored. [Hide those bodies](docs/configuration.md#what-is-stored) or add a pattern.
- Other bodies are stored as sent. For example, UserForms notification emails contain what the visitor submitted. Set `record_body: false` to store no bodies at all.
- Addresses, subjects, bodies, IP addresses and user agents are personal data. Set `retention_days` and the recording options to suit your privacy policy.

## Limitations

- Only mail sent through Silverstripe's mailer is seen, such as `Email::send()`. PHP's `mail()` and direct calls to a mail provider's API are not.
- Failures before the mail transport, such as a template error or an invalid address, are not logged.
- A custom transport must dispatch Symfony's sent and failed events (those built on `AbstractTransport` do). With failover transports, each attempt is logged.
- An email sent inside a database transaction that is rolled back loses its entry, although it was sent.
- A logging failure is written to the error log and does not stop the email.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the tests and pull requests, and [SECURITY.md](SECURITY.md) to report a vulnerability.

## Licence

BSD-3-Clause. See [LICENSE](LICENSE).
