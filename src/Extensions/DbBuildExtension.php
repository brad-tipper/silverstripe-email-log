<?php

namespace BradTipper\EmailLog\Extensions;

use BradTipper\EmailLog\Jobs\PruneEmailLogJob;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\Command\DbBuild;
use SilverStripe\PolyExecution\PolyOutput;

/**
 * Schedules the prune job after a database build.
 *
 * @extends Extension<DbBuild>
 */
class DbBuildExtension extends Extension
{
    protected function onAfterBuild(PolyOutput $output, bool $populate = true, bool $testMode = false): void
    {
        if (!$testMode) {
            PruneEmailLogJob::ensureScheduled();
        }
    }
}
