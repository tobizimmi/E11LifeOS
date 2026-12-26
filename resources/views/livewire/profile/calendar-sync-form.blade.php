<?php

use App\Models\CalendarConnection;
use App\Support\Calendar\GoogleCalendar;
use App\Support\Calendar\GoogleExport;
use App\Support\CalendarEvents;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

/**
 * Connect a Google Calendar for two-way sync. Dormant until the Google OAuth credentials are
 * configured on the server; once connected, upcoming Google events appear in the LifeOS calendar,
 * and the member chooses which of their own dates are written to Google.
 */
new class extends Component
{
    public function connection(): ?CalendarConnection
    {
        return CalendarConnection::where('user_id', Auth::id())->where('provider', 'google')->first();
    }

    public function syncNow(): void
    {
        if ($connection = $this->connection()) {
            $this->sync($connection, __('Calendar synced.'));
        }
    }

    /**
     * Switches one kind of dates on or off that is written to Google.
     */
    public function toggleExport(string $source): void
    {
        $connection = $this->connection() ?? abort(404);
        abort_unless(isset($this->sources()[$source]), 422);
        $chosen = $connection->exportSources();
        $on = ! in_array($source, $chosen, true);
        $connection->update(['export_sources' => $on ? [...$chosen, $source] : array_values(array_diff($chosen, [$source]))]);
        $this->sync($connection, $on ? __('Your dates are now in Google too.') : __('Removed from Google again.'));
    }

    private function sync(CalendarConnection $connection, string $done): void
    {
        try {
            GoogleCalendar::sync($connection);
            $this->dispatch('toast', message: $done);
        } catch (Throwable $exception) {
            report($exception);
            $connection->forceFill(['last_error' => mb_substr($exception->getMessage(), 0, 250)])->save();
            $this->dispatch('toast', message: __('Google could not be reached. The app tries again every hour.'));
        }
    }

    /**
     * @return array<string, array{label: string, icon: string, color: string}>
     */
    private function sources(): array
    {
        return array_intersect_key(CalendarEvents::sources(Auth::user()), array_flip(GoogleExport::SOURCES));
    }

    public function disconnect(): void
    {
        if ($connection = $this->connection()) {
            GoogleCalendar::disconnect($connection);
        }

        $this->dispatch('toast', message: __('Google Calendar disconnected.'));
    }

    public function with(): array
    {
        return ['configured' => GoogleCalendar::configured(), 'connection' => $this->connection(), 'sources' => $this->sources()];
    }
}; ?>

<section class="max-w-xl space-y-4">
    <header>
        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">🗓️ {{ __('Google Calendar') }}</h2>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Connect your Google Calendar so its events appear in LifeOS.') }}</p>
    </header>

    @if (! $configured)
        <p class="rounded-lg bg-gray-50 px-4 py-3 text-sm text-gray-600 dark:bg-gray-900/40 dark:text-gray-400">
            {{ __('Prepared, but not yet available: the Google access credentials still need to be set on the server. Once they are, the connect button appears here.') }}
        </p>
    @elseif ($connection)
        <div class="rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-900 dark:bg-emerald-900/30 dark:text-emerald-100">
            {{ __('Connected') }}@if ($connection->google_email): {{ $connection->google_email }}@endif.
            @if ($connection->last_synced_at)<span class="block text-xs opacity-80">{{ __('Last synced :time', ['time' => $connection->last_synced_at->diffForHumans()]) }}</span>@endif
        </div>
        @if ($connection->last_error)
            <p class="rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:bg-amber-900/30 dark:text-amber-100" role="alert">{{ __('The last sync did not work. If this stays, disconnect Google and connect it again.') }}</p>
        @endif
        <fieldset class="space-y-1">
            <legend class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('Also enter in Google') }}</legend>
            @foreach ($sources as $key => $source)
                <label class="flex min-h-10 items-center gap-3 text-sm text-gray-700 dark:text-gray-300"><input type="checkbox" wire:click="toggleExport('{{ $key }}')" wire:loading.attr="disabled" wire:target="toggleExport" @checked(in_array($key, $connection->exportSources(), true)) class="size-5 rounded-sm border-gray-300 text-indigo-600"> {{ $source['label'] }}</label>
            @endforeach
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('The next :days days. If you move a task in Google, it moves here too; what you delete there stays away. People you share the Google calendar with only see that you are busy.', ['days' => GoogleExport::DAYS]) }}</p>
        </fieldset>
        <div class="flex flex-wrap gap-2">
            <x-primary-button type="button" wire:click="syncNow" wire:loading.attr="disabled" wire:target="syncNow">{{ __('Sync now') }}</x-primary-button>
            <x-secondary-button type="button" wire:click="disconnect" wire:confirm="{{ __('Disconnect Google Calendar?') }}">{{ __('Disconnect') }}</x-secondary-button>
        </div>
    @else
        <a href="{{ route('google-calendar.connect') }}" class="inline-flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">
            {{ __('Connect with Google') }}
        </a>
    @endif
</section>
