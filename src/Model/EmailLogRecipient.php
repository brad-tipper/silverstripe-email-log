<?php

namespace BradTipper\EmailLog\Model;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * One address an email went to.
 *
 * @property string $Type to, cc or bcc
 * @property string $Address
 * @property int $MemberID the member who had that address when it was sent
 * @property int $EntryID
 */
class EmailLogRecipient extends DataObject
{
    private static string $table_name = 'EmailLogRecipient';

    private static array $db = [
        'Type' => 'Varchar(3)',
        'Address' => 'Varchar(254)',
    ];

    private static array $has_one = [
        'Entry' => EmailLogEntry::class,
        'Member' => Member::class,
    ];

    private static array $indexes = [
        'Address' => true,
        'MemberID' => true,
    ];

    public function canView($member = null)
    {
        return EmailLogEntry::singleton()->canView($member);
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
}
