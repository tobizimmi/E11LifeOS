<x-guest-layout>
    <x-vault-lock :next="$next" :device-only="$deviceOnly" />
    <p class="mt-6 text-center text-sm"><a href="{{ route('dashboard') }}" class="inline-flex min-h-11 items-center text-gray-600 underline dark:text-gray-400">{{ __('Back to the overview') }}</a></p>
</x-guest-layout>
