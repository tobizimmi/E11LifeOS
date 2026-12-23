<?php

namespace App\Models\Concerns;

use App\Models\ExternalLink;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Records with linked documents (paperless, mails, files): the links go when the record is deleted. The
 * link type is the snake-case class name, see ExternalLinks::TYPES.
 */
trait HasDocumentLinks
{
    public static function bootHasDocumentLinks(): void
    {
        static::deleted(function (Model $record): void {
            ExternalLink::where('linkable_type', Str::snake(class_basename($record)))->where('linkable_id', $record->getKey())->get()->each->delete();
        });
    }
}
