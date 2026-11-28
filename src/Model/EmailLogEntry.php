<?php

namespace BradTipper\EmailLog\Model;

use BradTipper\EmailLog\Admin\EmailLogAdmin;
use SilverStripe\Core\Convert;
use SilverStripe\Forms\DateField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\Tab;
use SilverStripe\Forms\TabSet;
use SilverStripe\Forms\TextareaField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Filters\ExactMatchFilter;
use SilverStripe\ORM\Filters\PartialMatchFilter;
use SilverStripe\ORM\Filters\WithinRangeFilter;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * One email. Read-only in the CMS; removed only by pruning.
 *
 * @property string $Status sent or failed
 * @property string $Subject
 * @property string $From
 * @property string $To
 * @property string $Cc
 * @property string $Bcc
 * @property string $ReplyTo
 * @property string $OriginalTo
 * @property string $HTMLBody
 * @property string $TextBody
 * @property bool $BodyHidden
 * @property string $Attachments
 * @property string $ExtraData
 * @property string $EmailClass
 * @property string $Template
 * @property string $MessageID
 * @property string $Error
 * @property int $ActorID
 * @property string $ActorName
 * @property string $ActorEmail
 * @property string $IP
 * @property string $UserAgent
 * @property string $Source
 * @property string $URL
 * @method Member Actor()
 */
class EmailLogEntry extends DataObject
{
    private static string $table_name = 'EmailLogEntry';

    private static string $singular_name = 'Email';

    private static string $plural_name = 'Emails';

    private static array $db = [
        'Status' => 'Varchar(10)',
        'Subject' => 'Varchar(998)',
        'From' => 'Text',
        'To' => 'Text',
        'Cc' => 'Text',
        'Bcc' => 'Text',
        'ReplyTo' => 'Text',
        'OriginalTo' => 'Text',
        'HTMLBody' => 'Text',
        'TextBody' => 'Text',
        'BodyHidden' => 'Boolean',
        'Attachments' => 'Text',
        'ExtraData' => 'Text',
        'EmailClass' => 'Varchar(255)',
        'Template' => 'Varchar(255)',
        'MessageID' => 'Varchar(255)',
        'Error' => 'Text',
        'ActorName' => 'Varchar(255)',
        'ActorEmail' => 'Varchar(255)',
        'IP' => 'Varchar(45)',
        'UserAgent' => 'Varchar(500)',
        'Source' => 'Varchar(10)',
        'URL' => 'Varchar(2048)',
    ];

    private static array $has_one = [
        'Actor' => Member::class,
    ];

    private static array $has_many = [
        'Recipients' => EmailLogRecipient::class . '.Entry',
    ];

    private static array $cascade_deletes = ['Recipients'];

    private static array $indexes = [
        'Created' => true,
        'Status' => true,
        'ActorID' => true,
    ];

    private static string $default_sort = '"EmailLogEntry"."Created" DESC, "EmailLogEntry"."ID" DESC';

    private static array $summary_fields = [
        'Created.Nice' => 'When',
        'StatusTitle' => 'Status',
        'ToSummary' => 'To',
        'Subject' => 'Subject',
    ];

    private static array $statuses = [
        'sent' => 'Sent',
        'failed' => 'Failed',
    ];

    public function canView($member = null)
    {
        $extended = $this->extendedCan(__FUNCTION__, $member);
        if ($extended !== null) {
            return $extended;
        }
        return Permission::check('CMS_ACCESS_' . EmailLogAdmin::class, 'any', $member);
    }

    public function canCreate($member = null, $context = [])
    {
        return false;
    }

    public function canEdit($member = null)
    {
        return false;
    }

    public function canDelete($member = null)
    {
        return false;
    }

    public function getTitle()
    {
        return $this->Subject ?: '(no subject)';
    }

    public function getStatusTitle(): string
    {
        return static::config()->get('statuses')[$this->Status] ?? ucfirst((string) $this->Status);
    }

    /**
     * Every recipient, shortened for a grid column.
     */
    public function getToSummary(): string
    {
        $all = implode(', ', array_filter([$this->To, $this->Cc, $this->Bcc]));
        return mb_strlen($all) > 80 ? mb_substr($all, 0, 79) . '…' : $all;
    }

    public function getJSON(string $field): array
    {
        $value = json_decode((string) $this->getField($field), true);
        return is_array($value) ? $value : [];
    }

    public function setJSON(string $field, array $value): static
    {
        $this->setField($field, $value
            ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
            : null);
        return $this;
    }

    /**
     * A value from the custom data, by dotted key, as text.
     */
    public function dataValue(string $key): string
    {
        $value = $this->getJSON('ExtraData');
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return '';
            }
            $value = $value[$part];
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        return is_array($value) ? (string) json_encode($value, JSON_UNESCAPED_SLASHES) : (string) $value;
    }

    public function searchableFields()
    {
        $partial = fn (string $title) => ['title' => $title, 'filter' => PartialMatchFilter::class];
        $available = [
            'Created' => [
                'title' => 'Date',
                'filter' => WithinRangeFilter::class,
                'field' => DateField::class,
                'dataType' => DBDatetime::class,
                'rangeFromDefault' => DBDatetime::getMinValue(),
                'rangeToDefault' => DBDatetime::getMaxValue(),
            ],
            'Status' => ['title' => 'Status', 'filter' => ExactMatchFilter::class],
            'To' => $partial('To'),
            'From' => $partial('From'),
            'Subject' => $partial('Subject'),
            'ActorName' => $partial('Triggered by'),
            'Template' => $partial('Template'),
        ];
        $enabled = array_filter(static::config()->get('search_filters') ?? []);
        $fields = array_intersect_key($available, $enabled);

        // Fields added by your own extensions can be switched on in `search_filters` too
        foreach (array_diff_key($enabled, $available) as $name => $ignored) {
            if ($this->hasDatabaseField($name)) {
                $fields[$name] = $partial($this->fieldLabel($name));
            }
        }

        // Used by the quick search box
        foreach ($fields as $name => &$spec) {
            $spec['general'] = in_array($name, ['To', 'Subject', 'ActorName'], true);
        }
        unset($spec);

        $this->extend('updateSearchableFields', $fields);
        return $fields;
    }

    public function scaffoldSearchFields($_params = null)
    {
        $fields = parent::scaffoldSearchFields($_params);

        if ($field = $fields->dataFieldByName('Status')) {
            $statuses = static::config()->get('statuses');
            $dropdown = DropdownField::create('Status', $field->Title(), $statuses)->setEmptyString('Any');
            $fields->replaceField('Status', $dropdown);
        }

        return $fields;
    }

    public function getCMSFields()
    {
        $main = Tab::create('Main', 'Details');
        $fields = FieldList::create(TabSet::create('Root', $main));

        $actor = trim($this->ActorName . ($this->ActorEmail ? " <{$this->ActorEmail}>" : ''));
        $details = [
            'When' => $this->dbObject('Created')->Nice(),
            'Status' => $this->getStatusTitle(),
            'Error' => $this->Error,
            'Subject' => $this->Subject,
            'From' => $this->From,
            'To' => $this->To,
            'Cc' => $this->Cc,
            'Bcc' => $this->Bcc,
            'Reply to' => $this->ReplyTo,
            'Originally to' => $this->OriginalTo,
            'Attachments' => $this->attachmentList(),
            'Triggered by' => $actor,
            'IP address' => $this->IP,
            'Source' => $this->Source,
            'Request' => $this->URL,
            'User agent' => $this->UserAgent,
            'Template' => $this->Template,
            'Email class' => $this->EmailClass,
            'Message ID' => $this->MessageID,
        ];
        foreach ($details as $label => $value) {
            if ((string) $value !== '') {
                $name = 'Detail' . preg_replace('/\W/', '', $label);
                $main->push(ReadonlyField::create($name, $label, (string) $value));
            }
        }

        if ($this->BodyHidden) {
            $main->push(ReadonlyField::create('DetailBody', 'Message', 'The message body was not stored.'));
        }
        if ($this->HTMLBody) {
            $main->push(LiteralField::create('HTMLPreview', $this->preview()));
        }
        if ($this->TextBody) {
            $main->push(TextareaField::create('DetailTextBody', 'Plain text', $this->TextBody)
                ->setRows(12)
                ->setReadonly(true));
        }
        if ($data = $this->getJSON('ExtraData')) {
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $main->push(TextareaField::create('DetailData', 'Data', $json)
                ->setRows(min(20, substr_count($json, "\n") + 1))
                ->setReadonly(true));
        }

        $this->extend('updateCMSFields', $fields);
        return $fields;
    }

    /**
     * Email HTML is untrusted: it is shown in a sandboxed frame where scripts cannot run
     * and nothing, including tracking images, is loaded from elsewhere.
     */
    private function preview(): string
    {
        $document = '<meta charset="utf-8"><meta http-equiv="Content-Security-Policy" '
            . 'content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:">'
            . '<base target="_blank">'
            . $this->HTMLBody;

        return '<h3>Message</h3><iframe sandbox="" referrerpolicy="no-referrer" title="Email preview" '
            . 'style="width:100%;height:600px;border:1px solid #ced5e1;background:#fff" '
            . 'srcdoc="' . Convert::raw2att($document) . '"></iframe>';
    }

    private function attachmentList(): string
    {
        $list = [];
        foreach ($this->getJSON('Attachments') as $file) {
            $list[] = sprintf('%s (%s, %s bytes)', $file['name'], $file['type'], number_format($file['size']));
        }
        return implode('; ', $list);
    }
}
