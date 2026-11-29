<?php

declare(strict_types=1);

namespace DiveShop365\Lighthouse\Tests\Extension;

use DiveShop365\Lighthouse\Extension\LighthouseExtension;
use DiveShop365\Lighthouse\Job\LighthouseJob;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\SiteConfig\SiteConfig;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;

class LighthouseExtensionTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        ScannableStubRecord::class,
    ];

    protected static $required_extensions = [
        ScannableStubRecord::class => [LighthouseExtension::class, BlockScanStubExtension::class],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $config = SiteConfig::current_site_config();
        $config->LighthouseApiKey = 'test-key';
        $config->write();
    }

    public function testSaveQueuesScansForScannableRecord(): void
    {
        ScannableStubRecord::create(['Title' => 'public'])->write();

        $this->assertSame(2, $this->queuedScans());
    }

    public function testHookCanVetoScansOnSave(): void
    {
        $record = ScannableStubRecord::create(['Title' => 'blocked']);
        $record->write();

        $this->assertFalse($record->canLighthouseScan());
        $this->assertSame(0, $this->queuedScans());
    }

    private function queuedScans(): int
    {
        return QueuedJobDescriptor::get()->filter('Implementation', LighthouseJob::class)->count();
    }
}
