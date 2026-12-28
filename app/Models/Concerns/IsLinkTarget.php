<?php

namespace App\Models\Concerns;

use App\Support\Links;
use App\Support\LinkTargets;
use Illuminate\Database\Eloquent\Model;

/**
 * Records other places can link to (LinkTargets): their links go with them.
 */
trait IsLinkTarget
{
    protected static function bootIsLinkTarget(): void
    {
        static::deleted(function (Model $record): void {
            $type = LinkTargets::typeOf($record);
            $type !== null && Links::forget($type, (int) $record->getKey());
        });
    }
}
