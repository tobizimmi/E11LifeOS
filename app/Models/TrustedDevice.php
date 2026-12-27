<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A browser that may open the protected areas of its member (App\Support\Security\Vault). Only the
 * hash of the cookie and the public half of the browser's key are stored. Without approved_at it is a request waiting for another device.
 *
 * @property ?Carbon $approved_at
 * @property ?Carbon $last_used_at
 */
#[Fillable(['user_id', 'name', 'token', 'public_key', 'code', 'ip_address', 'approved_at', 'last_used_at'])]
#[Hidden(['token'])]
class TrustedDevice extends Model
{
    /** A request nobody approved in this time is void. */
    public const PENDING_MINUTES = 15;

    protected function casts(): array
    {
        return ['approved_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    /**
     * @param  Builder<TrustedDevice>  $query
     */
    public function scopeApproved(Builder $query): void
    {
        $query->whereNotNull('approved_at');
    }

    /**
     * Approved before browsers had a key of their own (1.280): opens nothing until approved again.
     */
    public function isOutdated(): bool
    {
        return $this->approved_at !== null && $this->public_key === null;
    }

    /**
     * @param  Builder<TrustedDevice>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('approved_at')->where('created_at', '>=', now()->subMinutes(self::PENDING_MINUTES));
    }

    public function isPending(): bool
    {
        return $this->approved_at === null && $this->created_at !== null && $this->created_at->gte(now()->subMinutes(self::PENDING_MINUTES));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
