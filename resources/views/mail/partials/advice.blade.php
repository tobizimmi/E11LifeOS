{{-- In the reader: what the AI says about this mail, after the member asked for it ($msg). --}}
@use('App\Support\Mail\MailAdvisor')
@php
    $advice = MailAdvisor::known($msg);
    $target = $advice['target'] ?? null;
    $isThere = $target !== null && ($msg->mark ? $msg->mark->value === $target : ($msg->category?->value ?? 'personal') === $target);
@endphp
<p wire:loading wire:target="askAi" role="status" class="mt-4 text-sm text-gray-600 dark:text-gray-300">{{ __('The AI is reading this mail …') }}</p>
@if ($advice)
    <section class="mt-4 rounded-xl px-4 py-3 text-sm ring-1 ring-gray-200 dark:ring-gray-700" aria-label="{{ __('What the AI says') }}" wire:key="advice-{{ $msg->id }}">
        <div class="flex items-start gap-3">
            <x-icon name="sparkles" class="mt-0.5 size-5 shrink-0 text-indigo-600 dark:text-indigo-400" />
            <p class="min-w-0 flex-1 break-words text-gray-900 dark:text-gray-100">{{ $advice['summary'] }}</p>
        </div>
        <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2">
            @if ($target && ! $isThere && $msg->folder === 'INBOX')
                <button type="button" wire:click="followAdvice({{ $msg->id }})" class="min-h-10 rounded-lg bg-indigo-600 px-3 font-medium text-white hover:bg-indigo-500">{{ __('Sort into “:group”', ['group' => MailAdvisor::label($target)]) }}</button>
            @endif
            <button type="button" wire:click="dismissAdvice({{ $msg->id }})" class="min-h-10 text-gray-600 underline dark:text-gray-300">{{ __('Hide') }}</button>
        </div>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">@if ($advice['reason'] !== ''){{ __('Reason: :reason', ['reason' => $advice['reason']]) }} · @endif{{ __('Only this mail was sent to the AI. It can be wrong.') }}</p>
    </section>
@endif
