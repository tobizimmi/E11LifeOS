<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An entry of the app that was written to a connected calendar, as it was sent last.
 *
 * @property int $calendar_connection_id
 * @property string $key
 * @property string $event_id
 * @property Carbon $date
 * @property string|null $time
 * @property string $hash
 * @property bool $dismissed
 */
#[Fillable(['calendar_connection_id', 'key', 'event_id', 'date', 'time', 'hash', 'dismissed'])]
class CalendarExport extends Model
{
    protected function casts(): array
    {
        return ['date' => 'date', 'dismissed' => 'boolean'];
    }

    /**
     * @return BelongsTo<CalendarConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(CalendarConnection::class, 'calendar_connection_id');
    }
}
