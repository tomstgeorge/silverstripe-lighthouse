<?php

declare(strict_types=1);

namespace DiveShop365\Lighthouse\Job;

use DiveShop365\Lighthouse\Extension\LighthouseExtension;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

/**
 * Weekly full-site Lighthouse rescan.
 *
 * Queues a mobile + desktop {@see LighthouseJob} for every published record
 * that carries {@see LighthouseExtension} and passes canLighthouseScan(),
 * spacing records `record_spacing_seconds` apart so other queued work runs in
 * between. Re-queues itself for `schedule` in afterComplete(); the defaultJobs
 * entry in _config/lighthouse.yml recreates it if that chain ever breaks.
 */
class LighthouseWeeklyRescanJob extends AbstractQueuedJob implements QueuedJob
{
    use Configurable;

    public const TITLE = 'Lighthouse — Weekly full-site rescan';

    private static int $record_spacing_seconds = 60;

    /** strtotime() expression, relative to the current run, for the next run. */
    private static string $schedule = 'next sunday 02:00';

    private const PENDING_STATUSES = [
        QueuedJob::STATUS_NEW,
        QueuedJob::STATUS_INIT,
        QueuedJob::STATUS_RUN,
        QueuedJob::STATUS_WAIT,
    ];

    public function getTitle(): string
    {
        return self::TITLE;
    }

    public function getJobType(): string
    {
        return (string) QueuedJob::QUEUED;
    }

    public function process(): void
    {
        $this->isComplete = true;

        if (!SiteConfig::current_site_config()->LighthouseApiKey) {
            $this->addMessage('Skipped: no Lighthouse API key set.');
            return;
        }

        $pending = QueuedJobDescriptor::get()->filter([
            'Implementation' => LighthouseJob::class,
            'JobStatus'      => self::PENDING_STATUSES,
        ])->count();
        if ($pending > 0) {
            $this->addMessage(sprintf('Skipped: %d scans from an earlier run are still queued.', $pending));
            return;
        }

        $spacing = (int) static::config()->get('record_spacing_seconds');
        $start = DBDatetime::now()->getTimestamp();
        $queued = 0;
        foreach ($this->scannableRecords() as $record) {
            $startAfter = date('Y-m-d H:i:s', $start + $queued * $spacing);
            foreach (['mobile', 'desktop'] as $strategy) {
                LighthouseJob::queue((int) $record->ID, $strategy, get_class($record), $startAfter);
            }
            $queued++;
        }

        $this->addMessage(sprintf('Queued scans for %d records, %d seconds apart.', $queued, $spacing));
    }

    public function afterComplete(): void
    {
        $next = strtotime((string) static::config()->get('schedule'), DBDatetime::now()->getTimestamp());
        Injector::inst()->get(QueuedJobService::class)->queueJob(new self(), date('Y-m-d H:i:s', $next));
    }

    /** @return iterable<DataObject> */
    private function scannableRecords(): iterable
    {
        foreach ($this->rootScannableClasses() as $class) {
            $list = $class::has_extension(Versioned::class)
                ? Versioned::get_by_stage($class, Versioned::LIVE)
                : $class::get();
            foreach ($list->sort('ID') as $record) {
                if ($record->canLighthouseScan()) {
                    yield $record;
                }
            }
        }
    }

    /**
     * Classes carrying LighthouseExtension whose parent does not, so a record
     * is never picked up twice through an inherited list.
     *
     * @return list<class-string<DataObject>>
     */
    private function rootScannableClasses(): array
    {
        $roots = [];
        foreach (ClassInfo::subclassesFor(DataObject::class, false) as $class) {
            if (!$class::has_extension(LighthouseExtension::class)) {
                continue;
            }
            $parent = get_parent_class($class);
            if ($parent && $parent !== DataObject::class && $parent::has_extension(LighthouseExtension::class)) {
                continue;
            }
            $roots[] = $class;
        }

        return $roots;
    }
}
