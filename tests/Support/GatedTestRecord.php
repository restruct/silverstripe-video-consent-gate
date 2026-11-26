<?php

namespace Restruct\Silverstripe\VideoConsentGate\Tests\Support;

use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

/**
 * @property string $Body
 * @property string $Other
 */
class GatedTestRecord extends DataObject implements TestOnly
{
    private static $table_name = 'VideoConsentGate_GatedTestRecord';

    private static $db = [
        'Body' => 'HTMLText',
        'Other' => 'HTMLText',
    ];
}
