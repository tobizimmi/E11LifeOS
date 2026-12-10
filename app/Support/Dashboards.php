<?php

namespace App\Support;

use App\Models\Dashboard;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * The member's named dashboards. On first use a default dashboard is created from their existing
 * card layout (the legacy single list) so nothing is lost.
 */
class Dashboards
{
    /**
     * @return EloquentCollection<int, Dashboard>
     */
    public static function forUser(User $user): EloquentCollection
    {
        $dashboards = Dashboard::where('user_id', $user->id)->orderBy('position')->orderBy('id')->get();

        if ($dashboards->isNotEmpty()) {
            return $dashboards;
        }

        $all = DashboardWidgets::all();
        $legacy = is_array($user->dashboard_widgets)
            ? array_values(array_filter($user->dashboard_widgets, fn ($key) => is_string($key) && array_key_exists($key, $all)))
            : [];

        $default = Dashboard::create([
            'user_id' => $user->id,
            'name' => __('My dashboard'),
            'icon' => '🏠',
            'device' => 'any',
            'widgets' => $legacy !== [] ? $legacy : DashboardWidgets::DEFAULT,
            'position' => 0,
        ]);

        return EloquentCollection::make([$default]);
    }
}
