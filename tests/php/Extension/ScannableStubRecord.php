<?php

declare(strict_types=1);

namespace DiveShop365\Lighthouse\Tests\Extension;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

/** A non-versioned public record (like a trip run) that carries LighthouseExtension in tests. */
class ScannableStubRecord extends DataObject implements TestOnly
{
    private static string $table_name = 'Lighthouse_ScannableStubRecord';

    private static array $db = [
        'Title' => 'Varchar(255)',
    ];

    public function Link(): string
    {
        return '/stub/' . $this->ID;
    }
}
