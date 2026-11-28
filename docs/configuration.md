# Configuration and extending

All settings are YAML. Start your file with this header so it overrides the module, and flush after changing it:

```yaml
---
Name: email-log-project
After: 'silverstripe-email-log/*'
---
```

Defaults are in [`_config/`](../_config/). Silverstripe merges config: maps merge by key and **lists are appended to**. To remove a default, set its key to `false`.

## Logger

Under `BradTipper\EmailLog\EmailLogger`:

| Option | Default | Meaning |
| --- | --- | --- |
| `enabled` | `true` | Master switch |
| `retention_days` | `90` | How long entries are kept. `0` keeps everything |
| `prune_schedule` | `tomorrow 02:00` | When the prune job next runs; `false` turns it off. See [retention](../README.md#retention) |
| `record_body` | `true` | `false` stores no message bodies |
| `max_body_length` | `500000` | Longer bodies are truncated. `0` for no limit |
| `record_ip` | `true` | Store the IP address |
| `anonymise_ip` | `false` | Zero the last octet (IPv4) or last 80 bits (IPv6) |
| `record_user_agent` | `true` | Store the browser's user agent |
| `throw_errors` | `false` | Throw logging errors. For development only: the email may already be sent |

## What is stored

The options below are maps of `any_key: value`. Patterns ignore case and may use `*`. Set a key to `false` to remove it.

| Option | Matches | Effect |
| --- | --- | --- |
| `hide_body_templates` | HTML template or `Email` class name | Logged without the body |
| `hide_body_subjects` | Subject | Logged without the body |
| `exclude_templates` | HTML template or `Email` class name | Not logged |
| `exclude_subjects` | Subject | Not logged |
| `exclude_recipients` | Address | Not logged, if **every** recipient matches |
| `redact_params` | URL parameter name | Its value is replaced with `[redacted]` |
| `redact_patterns` | A regular expression | Each match is replaced with `[redacted]` |
| `redact_fields` | Custom data key | Its value is replaced with `[redacted]` |

`redact_params` and `redact_patterns` apply to subjects, bodies, errors and custom data. They do not apply to addresses. If a pattern is invalid or fails, the text is not stored at all.

```yaml
BradTipper\EmailLog\EmailLogger:
  hide_body_templates:
    invites: 'App\Email\InviteEmail'
  redact_patterns:
    one_time_code: '/\b\d{6}\b/'
    reset_path: '#(?<=/reset/)[A-Za-z0-9]+#'
  redact_params:
    code: false                   # stop redacting ?code=
```

## Views and columns

Under `BradTipper\EmailLog\Admin\EmailLogAdmin`. Each view is a tab with its own GridField.

```yaml
BradTipper\EmailLog\Admin\EmailLogAdmin:
  menu_title: Sent mail
  url_segment: sent-mail
  page_length: 100
  export: false                  # hide the CSV export button
  member_view: false             # hide the Emails tab on members
  columns:                       # applies to every view and the member grids
    Data.order: Order            # show a custom data value
  views:
    sent: false                  # remove a tab
    invoices:                    # add a tab
      title: Invoices
      filters:                   # any DataList filter
        Subject:PartialMatch: Invoice
      sort: '"EmailLogEntry"."Created" ASC'
      columns:                   # replaces the shared columns for this tab
        Created.Nice: When
        To: To
        Data.order: Order
```

Column names are `EmailLogEntry` fields (`Created.Nice`, `StatusTitle`, `ToSummary`, `To`, `From`, `Subject`, `ActorName`, `ActorEmail`, `Template`, `EmailClass`, `Error`, `Source`, `IP`) or `Data.<key>`. New columns appear after existing ones; to reorder, set `columns` on the view. `Data.<key>` columns cannot be sorted.

`export_columns` sets what the CSV contains. Add `TextBody: Message` to include bodies. Custom data is in `ExtraData`; do not use `Data` as a heading.

To hide a search filter, set it to `false`:

```yaml
BradTipper\EmailLog\Model\EmailLogEntry:
  search_filters:
    Template: false
```

## Custom data

Data is stored as JSON, shown on the detail view and included in the CSV. To show a value in a grid, add a `Data.<key>` column.

For particular emails:

```php
use BradTipper\EmailLog\EmailLogger;

EmailLogger::singleton()->withData(['order' => $order->Reference], fn () => $email->send());
```

For every email, register a provider:

```php
use BradTipper\EmailLog\EmailContextProvider;
use Symfony\Component\Mime\Email;

class TenantContext implements EmailContextProvider
{
    public function getEmailContext(Email $email, array $data): array
    {
        return ['tenant' => Tenant::current()?->Code];
    }
}
```

```yaml
BradTipper\EmailLog\EmailLogger:
  context_providers:
    tenant: App\Logging\TenantContext
```

To skip logging, such as for a bulk send:

```php
EmailLogger::singleton()->withoutLogging(fn () => $newsletter->send());
```

## Extension points

On an `EmailLogger` extension:

| Method | Use |
| --- | --- |
| `onBeforeEmailLog(EmailLogEntry $entry, Email $email)` | Change the entry, or return `false` to drop it |
| `onAfterEmailLog(EmailLogEntry $entry, Email $email)` | Alert on failures, forward elsewhere. It runs while sending, so queue slow work |

To store a value you can sort and search by, add a `$db` field with an `EmailLogEntry` extension, set it in `onBeforeEmailLog`, add it to `search_filters` and `columns`, then run `db:build`. It is not redacted.

On an `EmailLogAdmin` extension:

| Method | Use |
| --- | --- |
| `updateGridFieldConfig(GridFieldConfig $config)` | Add or remove GridField components |
| `updateGridField(GridField $grid)` | Adjust the grid |
| `updateList(DataList $list)` | Restrict what the tabs list. Reassign `$list`, declared as `&$list` |

To control who can open an entry, add `canView($member)` to an `EmailLogEntry` extension: return `false` to deny, or `null` to keep the default. It also decides who sees the member's Emails tab, where it is called on an empty entry.
