<?php

namespace App\Models;

use Database\Factories\OdysseySnapshotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A dated copy of a member's whole three-plan Odyssey set, kept so they can look back at how they
 * thought earlier. Taken manually or once a year automatically. Only the member sees their own.
 *
 * @property int $id
 * @property int $user_id
 * @property ?int $household_id
 * @property Carbon $captured_on
 * @property string $reason
 * @property ?array<int, array<string, mixed>> $payload
 */
#[Fillable(['user_id', 'household_id', 'captured_on', 'reason', 'payload'])]
class OdysseySnapshot extends Model
{
    /** @use HasFactory<OdysseySnapshotFactory> */
    use HasFactory;

    public const REASON_MANUAL = 'manual';

    public const REASON_AUTO = 'auto';

    protected function casts(): array
    {
        return [
            'captured_on' => 'date',
            'payload' => 'encrypted:array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
