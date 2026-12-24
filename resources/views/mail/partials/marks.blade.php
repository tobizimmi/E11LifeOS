{{-- In the reader: one tap decides about the mail ($msg). While going through the mails the next one follows. --}}
@use('App\Enums\MailMark')
@if ($walking)
    <div class="mb-3 flex items-center gap-4 text-sm">
        <span class="min-w-0 flex-1 text-gray-600 dark:text-gray-300">{{ __('What about this mail?') }}</span>
        <button type="button" wire:click="skip({{ $msg->id }})" class="min-h-9 text-indigo-600 underline dark:text-indigo-300">{{ __('Skip') }}</button>
        <button type="button" wire:click="stopWalking" class="min-h-9 text-gray-600 underline dark:text-gray-300">{{ __('Stop') }}</button>
    </div>
@endif
@if ($msg->folder === 'INBOX')
    <div class="mb-4 grid grid-cols-3 gap-2 text-sm" role="group" aria-label="{{ __('What about this mail?') }}">
        @foreach (MailMark::cases() as $mark)
            <button type="button" wire:click="mark({{ $msg->id }}, '{{ $mark->value }}')" wire:loading.attr="disabled" wire:target="mark" aria-pressed="{{ $msg->mark === $mark ? 'true' : 'false' }}" @class(['flex min-h-12 flex-col items-center justify-center gap-0.5 rounded-xl px-1 font-medium active:scale-[0.98] disabled:opacity-60 sm:flex-row sm:gap-2', 'bg-indigo-600 text-white' => $msg->mark === $mark, 'bg-gray-100 text-gray-800 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-100 dark:hover:bg-gray-700' => $msg->mark !== $mark])><span aria-hidden="true">{{ $mark->icon() }}</span>{{ $mark->label() }}</button>
        @endforeach
    </div>
    @if ($msg->mark === MailMark::Todo)
        <div class="mb-4 flex flex-wrap items-center gap-x-4 gap-y-1 rounded-xl bg-emerald-50 px-4 py-2 text-sm text-emerald-950 dark:bg-emerald-900/30 dark:text-emerald-100">
            <span class="min-w-0 flex-1 basis-40">{{ $msg->task?->done ? __('The task is done.') : __('Waiting as a task.') }}</span>
            @if ($msg->task)<a href="{{ route('tasks.index', ['task' => $msg->task_id]) }}" wire:navigate class="inline-flex min-h-9 items-center underline">{{ __('Open task') }}</a>@endif
            <button type="button" wire:click="finishTodo({{ $msg->id }})" wire:loading.attr="disabled" class="min-h-9 font-semibold underline">{{ $msg->task?->done ? __('Archive mail') : __('Done, archive mail') }}</button>
        </div>
    @endif
@endif
