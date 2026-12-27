<x-guest-layout>
    <div class="flex flex-col items-center text-center">
        <span class="flex size-14 items-center justify-center rounded-full bg-indigo-50 text-indigo-600 dark:bg-indigo-900/40 dark:text-indigo-300"><x-icon name="shield-check" class="size-7" /></span>
        <h1 class="mt-3 text-lg font-semibold text-gray-900 dark:text-gray-100">{{ __('Set up the protection first') }}</h1>
        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('Finances, health, documents and the smart home are only open to members who set up the protected areas. It takes two minutes; tasks, shopping and the calendar work without it.') }}</p>
        <a href="{{ route('profile') }}#vault" class="mt-5 flex min-h-12 w-full items-center justify-center rounded-xl bg-indigo-600 px-4 font-semibold text-white hover:bg-indigo-700">{{ __('Set up now') }}</a>
        <a href="{{ route('dashboard') }}" class="mt-2 inline-flex min-h-11 items-center text-sm text-gray-600 underline dark:text-gray-400">{{ __('Back to the overview') }}</a>
    </div>
</x-guest-layout>
