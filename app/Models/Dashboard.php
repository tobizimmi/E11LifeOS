<?php

namespace App\Models;

use App\Support\DashboardWidgets;
use Database\Factories\DashboardFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a member's named dashboards: a title, an icon, the device it is meant for (any / mobile /
 * desktop) and its own ordered list of card keys. Personal to the member.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property ?string $icon
 * @property string $device
 * @property ?array<int, string> $widgets
 * @property int $position
 */
#[Fillable(['user_id', 'name', 'icon', 'device', 'widgets', 'position'])]
class Dashboard extends Model
{
    /** @use HasFactory<DashboardFactory> */
    use HasFactory;

    public const DEVICES = ['any', 'mobile', 'desktop'];

    protected function casts(): array
    {
        return [
            'widgets' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The stored card keys, keeping only the ones that still exist.
     *
     * @return list<string>
     */
    public function widgetKeys(): array
    {
        $all = DashboardWidgets::all();
        $keys = is_array($this->widgets) ? $this->widgets : [];

        return array_values(array_unique(array_filter($keys, fn ($key) => is_string($key) && array_key_exists($key, $all))));
    }
}
