<?php

namespace BradTipper\EmailLog\Tests;

use BradTipper\EmailLog\EmailLogger;
use BradTipper\EmailLog\Jobs\PruneEmailLogJob;
use BradTipper\EmailLog\Model\EmailLogEntry;
use BradTipper\EmailLog\Tests\Stubs\FailingLogger;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

class PruneJobTest extends EmailLogTestCase
{
    private const NOW = '2026-03-10 14:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        DBDatetime::set_mock_now(self::NOW);
        foreach (QueuedJobDescriptor::get() as $descriptor) {
            $descriptor->delete();
        }
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    private function configure(string $key, mixed $value): void
    {
        Config::modify()->set(EmailLogger::class, $key, $value);
    }

    /**
     * @return array<int, string> "status start-time" for each prune job, oldest first
     */
    private function jobs(): array
    {
        $jobs = [];
        $list = QueuedJobDescriptor::get()->filter('Implementation', PruneEmailLogJob::class)->sort('ID');
        foreach ($list as $descriptor) {
            $jobs[] = $descriptor->JobStatus . ' ' . $descriptor->StartAfter;
        }
        return $jobs;
    }

    private function pending(): QueuedJobDescriptor
    {
        return QueuedJobDescriptor::get()->filter([
            'Implementation' => PruneEmailLogJob::class,
            'JobStatus' => QueuedJob::STATUS_NEW,
        ])->first();
    }

    private function seedOldAndNew(): void
    {
        DBDatetime::set_mock_now('2020-01-01 00:00:00');
        $this->email(subject: 'old')->send();
        DBDatetime::set_mock_now(self::NOW);
        $this->email(subject: 'new')->send();
    }

    private function subjects(): array
    {
        return EmailLogEntry::get()->sort('ID')->column('Subject');
    }

    public function testSchedulesOneJob(): void
    {
        PruneEmailLogJob::ensureScheduled();
        PruneEmailLogJob::ensureScheduled();

        $this->assertSame(['New 2026-03-11 02:00:00'], $this->jobs());
        $this->assertSame(0, (int) $this->pending()->RunAsID);
    }

    public function testChangedScheduleReplacesTheWaitingJob(): void
    {
        PruneEmailLogJob::ensureScheduled();
        $this->configure('prune_schedule', '+6 hours');

        PruneEmailLogJob::ensureScheduled();

        $this->assertSame(['New 2026-03-10 20:00:00'], $this->jobs());
    }

    public function testTurningPruningOffRemovesTheWaitingJob(): void
    {
        foreach (['prune_schedule' => false, 'retention_days' => 0] as $key => $value) {
            Config::nest();
            PruneEmailLogJob::ensureScheduled();
            $this->assertCount(1, $this->jobs());

            $this->configure($key, $value);
            PruneEmailLogJob::ensureScheduled();

            $this->assertSame([], $this->jobs(), $key);
            Config::unnest();
        }
    }

    public function testRunningAndPausedJobsAreLeftAlone(): void
    {
        foreach ([QueuedJob::STATUS_RUN, QueuedJob::STATUS_PAUSED] as $status) {
            PruneEmailLogJob::ensureScheduled();
            $descriptor = $this->pending();
            $descriptor->JobStatus = $status;
            $descriptor->write();

            PruneEmailLogJob::ensureScheduled();

            $this->assertSame(["{$status} 2026-03-11 02:00:00"], $this->jobs());
            $descriptor->delete();
        }
    }

    public function testBrokenJobIsReplaced(): void
    {
        PruneEmailLogJob::ensureScheduled();
        $descriptor = $this->pending();
        $descriptor->JobStatus = QueuedJob::STATUS_BROKEN;
        $descriptor->write();

        PruneEmailLogJob::ensureScheduled();

        $this->assertSame(['Broken 2026-03-11 02:00:00', 'New 2026-03-11 02:00:00'], $this->jobs());
    }

    public function testRunPrunesAndRequeues(): void
    {
        $this->seedOldAndNew();
        PruneEmailLogJob::ensureScheduled();
        $first = $this->pending()->ID;

        DBDatetime::set_mock_now('2026-03-11 02:01:00');
        $this->assertTrue(QueuedJobService::singleton()->runJob($first));

        $this->assertSame(['new'], $this->subjects());
        $this->assertSame(['Complete 2026-03-11 02:00:00', 'New 2026-03-12 02:00:00'], $this->jobs());

        // The next run works the same way, so the chain keeps going
        DBDatetime::set_mock_now('2026-03-12 02:01:00');
        $this->assertTrue(QueuedJobService::singleton()->runJob($this->pending()->ID));
        $this->assertSame('New 2026-03-13 02:00:00', $this->jobs()[2]);
    }

    public function testJobDoesNothingOnceTurnedOff(): void
    {
        $this->seedOldAndNew();
        PruneEmailLogJob::ensureScheduled();
        $id = $this->pending()->ID;
        $this->configure('prune_schedule', false);

        QueuedJobService::singleton()->runJob($id);

        $this->assertSame(['old', 'new'], $this->subjects());
        $this->assertSame(['Complete 2026-03-11 02:00:00'], $this->jobs());
    }

    public function testFailedRunStillHasANextRun(): void
    {
        PruneEmailLogJob::ensureScheduled();
        $id = $this->pending()->ID;
        Injector::inst()->registerService(new FailingLogger(), EmailLogger::class);

        QueuedJobService::singleton()->runJob($id);

        $this->assertSame(['Broken 2026-03-11 02:00:00', 'New 2026-03-11 02:00:00'], $this->jobs());
    }

    public function testScheduleWhichIsNotInTheFutureFallsBack(): void
    {
        foreach (['today 02:00', 'not a time', '-1 day', 'now'] as $schedule) {
            $this->configure('prune_schedule', $schedule);
            $this->assertSame('2026-03-11 02:00:00', PruneEmailLogJob::nextRun(), $schedule);
        }
        $this->configure('prune_schedule', 'next sunday 03:30');
        $this->assertSame('2026-03-15 03:30:00', PruneEmailLogJob::nextRun());
    }
}
