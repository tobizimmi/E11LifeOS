<?php

namespace App\Models;

use App\Support\Finance\DashboardCards;
use App\Support\Finance\FinanceScope;
use Database\Factories\FinanceDashboardFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a member's finance dashboards: its cards in order and what is counted on it.
 *
 * @property list<array{key: string, size: string}> $widgets
 * @property ?array<string, mixed> $scope
 */
#[Fillable(['user_id', 'name', 'icon', 'widgets', 'scope', 'range', 'position'])]
class FinanceDashboard extends Model
{
    /** @use HasFactory<FinanceDashboardFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'widgets' => 'array',
            'scope' => 'array',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function financeScope(): FinanceScope
    {
        return FinanceScope::fromArray($this->scope);
    }

    /**
     * The cards that exist and that the member may see.
     *
     * @return list<array{key: string, size: string}>
     */
    public function cards(User $user): array
    {
        return DashboardCards::clean($user, $this->widgets);
    }
}
