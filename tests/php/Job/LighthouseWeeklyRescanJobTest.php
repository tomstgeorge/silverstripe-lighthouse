<?php

declare(strict_types=1);

namespace DiveShop365\Lighthouse\Tests\Job;

use DiveShop365\Lighthouse\Extension\LighthouseExtension;
use DiveShop365\Lighthouse\Job\LighthouseJob;
use DiveShop365\Lighthouse\Job\LighthouseWeeklyRescanJob;
use DiveShop365\Lighthouse\Tests\Extension\BlockScanStubExtension;
use DiveShop365\Lighthouse\Tests\Extension\ScannableStubRecord;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Model\List\SS_List;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\SiteConfig\SiteConfig;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\QueuedJob;

class LighthouseWeeklyRescanJobTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        ScannableStubRecord::class,
    ];

    protected static $required_extensions = [
        ScannableStubRecord::class => [LighthouseExtension::class, BlockScanStubExtension::class],
    ];

    private const NOW = '2026-12-06 02:00:00'; // a Sunday

    protected function setUp(): void
    {
        parent::setUp();
        DBDatetime::set_mock_now(self::NOW);
        Config::modify()->set(LighthouseWeeklyRescanJob::class, 'record_spacing_seconds', 60);
        Config::modify()->set(LighthouseWeeklyRescanJob::class, 'schedule', 'next sunday 02:00');
        $this->setApiKey('test-key');
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    public function testQueuesMobileAndDesktopForEachRecordSpacedApart(): void
    {
        $first = $this->makeRecord('first');
        $second = $this->makeRecord('second');

        $this->runJob();

        $this->assertSame([
            [$first->ID, 'mobile', '2026-12-06 02:00:00'],
            [$first->ID, 'desktop', '2026-12-06 02:00:00'],
            [$second->ID, 'mobile', '2026-12-06 02:01:00'],
            [$second->ID, 'desktop', '2026-12-06 02:01:00'],
        ], $this->stubScans());
    }

    public function testSkipsRecordsVetoedByHook(): void
    {
        $kept = $this->makeRecord('public');
        $this->makeRecord('blocked');

        $this->runJob();

        $this->assertSame([$kept->ID, $kept->ID], array_column($this->stubScans(), 0));
    }

    public function testSkipsRunWhileEarlierScansAreStillQueued(): void
    {
        $record = $this->makeRecord('first');
        LighthouseJob::queue((int) $record->ID, 'mobile', ScannableStubRecord::class);

        $this->runJob();

        $this->assertCount(1, $this->stubScans(), 'No new scans while a previous run is unfinished');
    }

    public function testQueuesNothingWithoutApiKey(): void
    {
        $this->makeRecord('first');
        $this->setApiKey('');

        $this->runJob();

        $this->assertCount(0, $this->stubScans());
    }

    public function testReschedulesItselfForNextWeek(): void
    {
        (new LighthouseWeeklyRescanJob())->afterComplete();

        $next = QueuedJobDescriptor::get()->filter('Implementation', LighthouseWeeklyRescanJob::class);
        $this->assertCount(1, $next);
        $this->assertSame('2026-12-13 02:00:00', $next->first()->StartAfter);
        $this->assertSame((string) QueuedJob::QUEUED, (string) $next->first()->JobType);
    }

    private function runJob(): void
    {
        $job = new LighthouseWeeklyRescanJob();
        $job->setup();
        $job->process();
        $this->assertTrue($job->jobFinished());
    }

    private function makeRecord(string $title): ScannableStubRecord
    {
        $record = ScannableStubRecord::create(['Title' => $title]);
        $record->write();
        // Saving a non-versioned record queues its own scans; start each test clean.
        QueuedJobDescriptor::get()->removeAll();

        return $record;
    }

    /** @return list<array{0:int,1:string,2:?string}> [recordID, strategy, startAfter] for stub scans, in queue order */
    private function stubScans(): array
    {
        /** @var SS_List<QueuedJobDescriptor> $jobs */
        $jobs = QueuedJobDescriptor::get()
            ->filter('Implementation', LighthouseJob::class)
            ->sort('ID');
        $rows = [];
        foreach ($jobs as $descriptor) {
            $data = unserialize((string) $descriptor->SavedJobData);
            if (($data->RecordClass ?? null) !== ScannableStubRecord::class) {
                continue;
            }
            $rows[] = [(int) $data->RecordID, (string) $data->Strategy, $descriptor->StartAfter];
        }

        return $rows;
    }

    private function setApiKey(string $key): void
    {
        $config = SiteConfig::current_site_config();
        $config->LighthouseApiKey = $key;
        $config->write();
    }
}
