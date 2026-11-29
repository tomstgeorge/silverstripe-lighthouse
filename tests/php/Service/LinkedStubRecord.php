<?php

declare(strict_types=1);

namespace DiveShop365\Lighthouse\Tests\Service;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

/** A scannable record whose public link already carries a query string. */
class LinkedStubRecord extends DataObject implements TestOnly
{
    private static string $table_name = 'Lighthouse_LinkedStubRecord';

    private static array $db = [
        'Path' => 'Varchar(255)',
    ];

    public function Link(): string
    {
        return (string) $this->Path;
    }
}
