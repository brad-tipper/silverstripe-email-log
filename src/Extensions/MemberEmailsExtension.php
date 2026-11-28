<?php

namespace BradTipper\EmailLog\Extensions;

use BradTipper\EmailLog\Admin\EmailLogAdmin;
use BradTipper\EmailLog\Admin\EmailLogGrid;
use BradTipper\EmailLog\Model\EmailLogEntry;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\Security\Member;

/**
 * Adds an Emails tab to members.
 *
 * @extends Extension<Member>
 */
class MemberEmailsExtension extends Extension
{
    protected function updateCMSFields(FieldList $fields): void
    {
        if (!$this->owner->isInDB() || !$fields->fieldByName('Root')) {
            return;
        }
        if (!EmailLogAdmin::config()->get('member_view') || !EmailLogEntry::singleton()->canView()) {
            return;
        }
        $fields->addFieldToTab('Root.Emails', EmailLogGrid::sentTo($this->owner));
        $fields->addFieldToTab('Root.Emails', EmailLogGrid::triggeredBy($this->owner));
    }
}
