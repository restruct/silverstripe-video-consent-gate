<?php

namespace Restruct\Silverstripe\VideoConsentGate\Model;

use SilverStripe\ORM\DataObject;

/**
 * The poster-link signing secret, when neither config nor the environment provides one: 32 random bytes (hex),
 * generated on first use and kept in the database, so it survives releases and is the same on every server of a
 * site. One row; if two processes race on the first use, the lowest ID wins for everybody.
 *
 * @property string $Secret
 */
class VideoGateSecret extends DataObject
{
    private static string $table_name = 'VideoConsentGate_Secret';

    private static array $db = [
        'Secret' => 'Varchar(64)',
    ];

    # Never edited or shown in the CMS; nobody but the module needs it
    public function canView($member = null)
    {
        return false;
    }

    public function canEdit($member = null)
    {
        return false;
    }

    public function canDelete($member = null)
    {
        return false;
    }

    public function canCreate($member = null, $context = [])
    {
        return false;
    }

    /**
     * The stored secret, created when there is none yet
     */
    public static function current(): string
    {
        $existing = static::get()->sort('ID', 'ASC')->first();
        if ($existing && strlen((string) $existing->Secret) === 64) {
            return (string) $existing->Secret;
        }
        $record = static::create(['Secret' => bin2hex(random_bytes(32))]);
        $record->write();

        # Re-read: a concurrent first use may have written an earlier row
        return (string) static::get()->sort('ID', 'ASC')->first()->Secret;
    }
}
