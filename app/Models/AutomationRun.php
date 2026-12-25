<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One run of an automation: why it ran and what each action did.
 *
 * @property int $automation_id
 * @property string $reason
 * @property string $status done, partial, failed or skipped
 * @property list<array{ok: bool, message: string, check?: bool}>|null $log "check" marks a condition and whether it held
 * @property Carbon $created_at
 */
#[Fillable(['automation_id', 'reason', 'status', 'log'])]
class AutomationRun extends Model
{
    protected function casts(): array
    {
        return ['log' => 'array'];
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }
}
