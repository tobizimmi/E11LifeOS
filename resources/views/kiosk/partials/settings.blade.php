{{-- What the family screen shows; the same for the whole household. --}}
<div class="fixed inset-0 z-40 overflow-y-auto bg-black/75 p-4" wire:key="kiosk-settings" x-on:keydown.escape.window="$wire.set('showSettings', false)">
    <form wire:submit="saveSettings" role="dialog" aria-modal="true" aria-label="{{ __('Set up the family screen') }}" class="mx-auto my-4 max-w-2xl space-y-6 rounded-3xl bg-gray-900 p-6 shadow-2xl ring-1 ring-white/10">
        <h2 class="text-2xl font-semibold text-white">{{ __('Set up the family screen') }}</h2>

        <fieldset>
            <legend class="mb-2 text-lg font-medium text-gray-100">{{ __('Beside today and the shopping list') }}</legend>
            <div class="grid gap-2 sm:grid-cols-2">
                @foreach ($panels as $key => $panel)
                    <label class="flex min-h-12 cursor-pointer items-center gap-3 rounded-xl bg-white/5 px-4 text-gray-100"><input type="checkbox" wire:model="settings.panels" value="{{ $key }}" class="h-5 w-5 rounded-sm border-gray-500 bg-gray-800 text-indigo-600"> {{ $panel['icon'] }} {{ $panel['label'] }}</label>
                @endforeach
            </div>
            <p class="mt-2 text-sm text-gray-400">{{ __('The weather is for the place in your profile. Birthdays, meals and trips appear only when they are shared with the household.') }}</p>
        </fieldset>

        <label class="block text-gray-100">📌 {{ __('Note for everybody') }}
            <textarea wire:model="settings.note" rows="2" maxlength="300" placeholder="{{ __('e.g. Grandma comes on Sunday. Put the bins out!') }}" class="mt-1 w-full rounded-xl border-gray-600 bg-gray-800 text-white"></textarea>
            <x-input-error :messages="$errors->get('settings.note')" />
        </label>

        <fieldset class="space-y-3">
            <legend class="mb-2 text-lg font-medium text-gray-100">🔄 {{ __('Change the views by itself') }}</legend>
            <select wire:model="settings.rotate" aria-label="{{ __('Change the views by itself') }}" class="w-full rounded-xl border-gray-600 bg-gray-800 text-white">
                @foreach (\App\Support\Kiosk\FamilyScreen::ROTATES as $seconds)
                    <option value="{{ $seconds }}">{{ $seconds === 0 ? __('Never') : ($seconds < 60 ? trans_choice('every :count second|every :count seconds', $seconds) : trans_choice('every minute|every :count minutes', intdiv($seconds, 60))) }}</option>
                @endforeach
            </select>
            <div class="grid gap-2 sm:grid-cols-2">
                @foreach ($views as $key => $label)
                    <label wire:key="rotation-{{ $key }}" class="flex min-h-12 cursor-pointer items-center gap-3 rounded-xl bg-white/5 px-4 text-gray-100"><input type="checkbox" wire:model="settings.rotation" value="{{ $key }}" class="h-5 w-5 rounded-sm border-gray-500 bg-gray-800 text-indigo-600"> {{ $label }}</label>
                @endforeach
            </div>
            <p class="text-sm text-gray-400">{{ __('A long list runs through first, then the next view comes. After a touch it waits a minute.') }}</p>
        </fieldset>

        <label class="flex min-h-12 cursor-pointer items-center gap-3 rounded-xl bg-white/5 px-4 text-gray-100"><input type="checkbox" wire:model="settings.nav" class="h-5 w-5 rounded-sm border-gray-500 bg-gray-800 text-indigo-600"> {{ __('Always show the bar with the views') }}</label>

        <fieldset class="space-y-2">
            <label class="flex min-h-12 cursor-pointer items-center gap-3 rounded-xl bg-white/5 px-4 py-2 text-gray-100"><input type="checkbox" wire:model="settings.party" class="h-5 w-5 shrink-0 rounded-sm border-gray-500 bg-gray-800 text-indigo-600"> 🎆 {{ __('Celebrate every minute for a moment at the turn of the year and on birthdays') }}</label>
            <p class="text-sm text-gray-400">{{ __('Birthdays come from “People” (shared with the household) and from the children. Everything stays usable meanwhile.') }}</p>
            <div class="flex flex-wrap gap-2">
                <button type="button" x-on:click="party('fireworks')" class="min-h-11 rounded-xl bg-white/10 px-4 text-gray-100">{{ __('Preview: fireworks') }}</button>
                <button type="button" x-on:click="party('birthday')" class="min-h-11 rounded-xl bg-white/10 px-4 text-gray-100">{{ __('Preview: birthday') }}</button>
            </div>
        </fieldset>

        <fieldset class="space-y-3">
            <legend class="mb-2 text-lg font-medium text-gray-100">🖼️ {{ __('Photos in the background') }}</legend>
            <label class="flex min-h-12 cursor-pointer items-center gap-3 rounded-xl bg-white/5 px-4 text-gray-100"><input type="checkbox" wire:model="settings.photos" class="h-5 w-5 rounded-sm border-gray-500 bg-gray-800 text-indigo-600"> {{ __('Show photos') }}</label>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="text-gray-100">{{ __('Each photo stays') }}
                    <select wire:model="settings.seconds" class="mt-1 w-full rounded-xl border-gray-600 bg-gray-800 text-white">
                        @foreach (\App\Support\Kiosk\FamilyScreen::SECONDS as $seconds)
                            <option value="{{ $seconds }}">{{ $seconds < 60 ? trans_choice(':count second|:count seconds', $seconds) : trans_choice(':count minute|:count minutes', intdiv($seconds, 60)) }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="text-gray-100">{{ __('Darken the photos') }}
                    <select wire:model="settings.dim" class="mt-1 w-full rounded-xl border-gray-600 bg-gray-800 text-white">
                        @foreach ([30 => __('a little'), 50 => __('medium'), 70 => __('strongly')] as $dim => $label)
                            <option value="{{ $dim }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <div class="grid grid-cols-3 gap-2 sm:grid-cols-5">
                @foreach ($images as $image)
                    <div wire:key="photo-{{ $image->id }}" class="relative aspect-square overflow-hidden rounded-xl bg-gray-800">
                        <img src="{{ route('kiosk.image', $image->id) }}" alt="" loading="lazy" class="h-full w-full object-cover">
                        <button type="button" wire:click="deletePhoto({{ $image->id }})" wire:confirm="{{ __('Delete this photo?') }}" class="absolute end-1 top-1 flex h-9 w-9 items-center justify-center rounded-full bg-black/70 text-white" aria-label="{{ __('Delete photo') }}"><x-icon name="trash" class="h-5 w-5" /></button>
                    </div>
                @endforeach
                <label class="flex aspect-square cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-gray-600 text-sm text-gray-300 hover:bg-white/5">
                    <span class="text-3xl" aria-hidden="true">+</span> {{ __('Add photos') }}
                    <input type="file" wire:model="photos" multiple accept="image/*" class="sr-only">
                </label>
            </div>
            <p wire:loading wire:target="photos" class="text-sm text-indigo-300" role="status">{{ __('Photos are being uploaded …') }}</p>
            <x-input-error :messages="[...$errors->get('photos'), ...\Illuminate\Support\Arr::flatten($errors->get('photos.*'))]" />
        </fieldset>

        <div class="flex gap-3">
            <button type="button" wire:click="$set('showSettings', false)" class="{{ $button }} flex-1 bg-white/10 text-gray-100">{{ __('Cancel') }}</button>
            <button type="submit" class="{{ $button }} flex-1 bg-indigo-600 text-white">{{ __('Save') }}</button>
        </div>
    </form>
</div>
