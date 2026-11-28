<?php

namespace BradTipper\EmailLog\Tests\Stubs;

use BradTipper\EmailLog\EmailLogger;
use RuntimeException;
use SilverStripe\Dev\TestOnly;

class FailingLogger extends EmailLogger implements TestOnly
{
    public function prune(int $days): int
    {
        throw new RuntimeException('Prune failed');
    }
}
