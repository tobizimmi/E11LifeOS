{{-- In the reader: one tap decides about the mail ($msg). While going through the mails the next one follows. --}}
@use('App\Enums\MailMark')
@use('App\Support\Mail\MailMarks')
@php
    $choice = 'flex min-h-12 flex-col items-center justify-center gap-0.5 rounded-xl px-1 font-medium active:scale-[0.98] disabled:opacity-60'.($walking ? '' : ' sm:flex-row sm:gap-2');
    $plain = 'bg-gray-100 text-gray-800 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-100 dark:hover:bg-gray-700';
    $key = 'ms-1.5 hidden rounded bg-black/5 px-1 text-xs opacity-70 dark:bg-white/10 pointer-fine:sm:inline';
@endphp
@if ($msg->folder === 'INBOX')
    <div wire:key="marks-{{ $msg->id }}" @if ($walking) x-data="{
            busy: false,
            go(method, ...args) { if (this.busy) return; this.busy = true; $wire[method](...args).finally(() => this.busy = false) },
            press(event) {
                if (event.repeat || event.ctrlKey || event.metaKey || event.altKey || event.target.closest('input, textarea, select, [contenteditable], [role=dialog]')) return;
                const keys = { 1: ['mark', {{ $msg->id }}, 'todo'], 2: ['mark', {{ $msg->id }}, 'later'], 3: ['mark', {{ $msg->id }}, 'unimportant'], 4: ['archive', {{ $msg->id }}], 5: ['trash', {{ $msg->id }}], ArrowRight: ['skip', {{ $msg->id }}], Escape: ['stopWalking'] };
                if (keys[event.key]) { event.preventDefault(); this.go(...keys[event.key]) }
            },
        }" x-on:keydown.window="press($event)" @endif>
        @if ($walking)
            <div class="mb-2 flex items-center gap-4 text-sm">
                <span class="min-w-0 flex-1 text-gray-600 dark:text-gray-300">{{ __(':number of :total', ['number' => min($walked + 1, $walkTotal), 'total' => $walkTotal]) }}</span>
                <button type="button" x-on:click="go('skip', {{ $msg->id }})" class="min-h-9 text-indigo-600 underline dark:text-indigo-300">{{ __('Skip') }}</button>
                <button type="button" x-on:click="go('stopWalking')" class="min-h-9 text-gray-600 underline dark:text-gray-300">{{ __('Stop') }}</button>
            </div>
            <div class="mb-3 h-1 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700" aria-hidden="true"><div class="h-full rounded-full bg-indigo-600" style="width: {{ $walkTotal ? round(min($walked, $walkTotal) / $walkTotal * 100) : 0 }}%"></div></div>
        @endif
        <div @class(['mb-4 grid gap-2 text-sm', 'grid-cols-3' => ! $walking, 'grid-cols-6' => $walking]) role="group" aria-label="{{ __('What about this mail?') }}">
            @foreach (MailMark::cases() as $mark)
                <button type="button" @if ($walking) x-on:click="go('mark', {{ $msg->id }}, '{{ $mark->value }}')" :disabled="busy" @else wire:click="mark({{ $msg->id }}, '{{ $mark->value }}')" wire:loading.attr="disabled" wire:target="mark" @endif aria-pressed="{{ $msg->mark === $mark ? 'true' : 'false' }}" @class([$choice, 'col-span-2' => $walking, 'bg-indigo-600 text-white' => $msg->mark === $mark, $plain => $msg->mark !== $mark])><span aria-hidden="true">{{ $mark->icon() }}@if ($walking)<kbd class="{{ $key }}">{{ $loop->iteration }}</kbd>@endif</span>{{ $mark->label() }}</button>
            @endforeach
            @if ($walking)
                <button type="button" x-on:click="go('archive', {{ $msg->id }})" :disabled="busy" class="{{ $choice }} {{ $plain }} col-span-3"><span aria-hidden="true">🗄️<kbd class="{{ $key }}">4</kbd></span>{{ __('Archive') }}</button>
                <button type="button" x-on:click="go('trash', {{ $msg->id }})" :disabled="busy" class="{{ $choice }} col-span-3 bg-rose-50 text-rose-700 hover:bg-rose-100 dark:bg-rose-900/30 dark:text-rose-200"><span aria-hidden="true">🗑️<kbd class="{{ $key }}">5</kbd></span>{{ __('Delete') }}</button>
            @endif
        </div>
    </div>
    @if ($msg->mark === MailMark::Todo)
        @php($due = $msg->task && ! $msg->task->done ? $msg->task->dueDate() : null)
        <div class="mb-4 rounded-xl bg-emerald-50 px-4 py-2 text-sm text-emerald-950 dark:bg-emerald-900/30 dark:text-emerald-100">
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                <span class="min-w-0 flex-1 basis-40">{{ $msg->task?->done ? __('The task is done.') : __('Waiting as a task.') }}@if ($due) {{ __('Due') }}: {{ \Illuminate\Support\Carbon::parse($due)->isoFormat('dd, D. MMM') }}@endif</span>
                @if ($msg->task)<a href="{{ route('tasks.index', ['task' => $msg->task_id]) }}" wire:navigate class="inline-flex min-h-9 items-center underline">{{ __('Open task') }}</a>@endif
                <button type="button" wire:click="finishTodo({{ $msg->id }})" wire:loading.attr="disabled" class="min-h-9 font-semibold underline">{{ $msg->task?->done ? __('Archive mail') : __('Done, archive mail') }}</button>
            </div>
            @if ($msg->task && ! $msg->task->done && ! $due)
                <div class="flex flex-wrap items-center gap-x-3" role="group" aria-label="{{ __('Until when?') }}"><span>{{ __('Until when?') }}</span>@foreach (MailMarks::dueOptions() as $when => $option)<button type="button" wire:click="setTodoDue({{ $msg->id }}, '{{ $when }}')" wire:loading.attr="disabled" class="min-h-9 underline">{{ $option['label'] }}</button>@endforeach</div>
            @endif
        </div>
    @endif
@endif
