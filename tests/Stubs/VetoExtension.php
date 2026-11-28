<?php

namespace BradTipper\EmailLog\Tests\Stubs;

use BradTipper\EmailLog\Model\EmailLogEntry;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

class VetoExtension extends Extension implements TestOnly
{
    protected function onBeforeEmailLog(EmailLogEntry $entry): ?bool
    {
        return $entry->Subject === 'veto me' ? false : null;
    }
}
