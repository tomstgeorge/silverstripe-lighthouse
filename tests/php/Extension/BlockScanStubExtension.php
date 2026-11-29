<?php

declare(strict_types=1);

namespace DiveShop365\Lighthouse\Tests\Extension;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/** Vetoes scans for records titled "blocked", standing in for an app-side rule. */
class BlockScanStubExtension extends Extension implements TestOnly
{
    protected function updateCanLighthouseScan(bool &$can): void
    {
        if ($this->getOwner()->Title === 'blocked') {
            $can = false;
        }
    }
}
