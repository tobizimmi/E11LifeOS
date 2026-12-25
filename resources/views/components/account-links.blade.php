@props(['supportUnread' => 0, 'currentRoute' => ''])

{{-- Profile, subscription, help, news and administration – the same in the sidebar menu and on "All areas". --}}
<x-sidebar-link :href="route('profile')" icon="user-circle" :active="$currentRoute === 'profile'" wire:navigate>{{ __('Profile & settings') }}</x-sidebar-link>
@if (collect(\App\Support\Modules\ModuleAccess::plans())->isNotEmpty())
    <x-sidebar-link :href="route('modules.index')" icon="key" :active="$currentRoute === 'modules.index'" wire:navigate>{{ __('Modules & subscription') }}</x-sidebar-link>
@endif
<x-sidebar-link :href="route('guide.index')" icon="question-mark-circle" :active="str_starts_with($currentRoute, 'guide.')" wire:navigate>{{ __('Guide') }}</x-sidebar-link>
<x-sidebar-link :href="route('support.index', ['from' => request()->path()])" icon="lifebuoy" :badge="$supportUnread ?: null" :active="str_starts_with($currentRoute, 'support.')" wire:navigate>{{ __('Help & support') }}</x-sidebar-link>
<x-sidebar-link :href="route('changelog')" icon="megaphone" :active="$currentRoute === 'changelog'" wire:navigate>{{ __('What\'s new') }}</x-sidebar-link>
@can('admin')
    <x-sidebar-link :href="route('admin.overview')" icon="cog-6-tooth" :active="str_starts_with($currentRoute, 'admin.')" wire:navigate>{{ __('Administration') }}</x-sidebar-link>
@endcan
