<?php

use App\Livewire\Concerns\InteractsWithHousehold;
use App\Models\Collection;
use App\Models\Item;
use App\Support\NoteMarkdown;
use App\Support\QuickCapture;
use App\Support\TaskInput;
use App\Support\TaskLists;
use App\Support\TaskPages;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * Tasks inside a page: those linked to it, or one of the task lists. Ticking and adding work in place.
 */
new class extends Component
{
    use InteractsWithHousehold;

    #[Locked]
    public int $pageId;

    /** "page" or one of NoteMarkdown::TASK_SCOPES. */
    #[Locked]
    public string $scope = 'page';

    public string $text = '';

    public bool $all = false;

    #[On('task-updated')]
    public function refreshAfterTaskChange(): void {}

    public function add(): void
    {
        $this->validate(['text' => ['required', 'string', 'max:500']]);
        $user = Auth::user();

        if ($this->scope === 'page') {
            TaskPages::createOnPage($this->findVisibleItem(Item::TYPE_NOTE, $this->pageId), $user, $this->text);
        } else {
            QuickCapture::task($user, (int) $this->householdId, $this->text, $this->scope === TaskLists::TODAY ? now()->toDateString() : null);
        }

        $this->reset('text');
    }

    public function toggle(int $id): void
    {
        $task = Item::query()->forHousehold((int) $this->householdId)->visibleTo(Auth::user())
            ->where('collection_id', Collection::tasksFor((int) $this->householdId)->id)->findOrFail($id);
        $task->update(['done' => ! $task->done]);

        if ($task->rescheduledTo) {
            $this->announceReschedule($task);
        } elseif ($task->done && $this->scope !== 'page') {
            // The task leaves the list, so offer the way back.
            $this->dispatch('toast', message: __('Done: :title', ['title' => Str::limit($task->title, 40)]), action: ['label' => __('Undo'), 'event' => 'embed-task-undo', 'params' => ['taskId' => $task->id]]);
        }
    }

    #[On('embed-task-undo')]
    public function undo(int $taskId): void
    {
        Item::query()->forHousehold((int) $this->householdId)->visibleTo(Auth::user())
            ->where('collection_id', Collection::tasksFor((int) $this->householdId)->id)->whereKey($taskId)->where('done', true)
            ->first()?->update(['done' => false]);
    }

    public function with(): array
    {
        $user = Auth::user();
        $lists = new TaskLists(Collection::tasksFor((int) $this->householdId)->load('properties'), $user);
        $page = $this->scope === 'page' ? $this->visibleItems(Item::TYPE_NOTE)->find($this->pageId) : null;
        $tasks = $this->scope === 'page'
            ? collect($page ? TaskPages::tasksOf($page, $user) : [])
            : collect($lists->groups($this->scope))->flatMap(fn (array $group) => $group['tasks']);

        return ['total' => $tasks->count(), 'tasks' => $this->all ? $tasks : $tasks->take(15), 'lists' => $lists, 'title' => NoteMarkdown::taskTitle($this->scope)];
    }
}; ?>

<section class="page-live">
    <div class="flex items-center justify-between gap-3 px-3 pt-3">
        <a href="{{ route('tasks.index', $scope === 'page' ? [] : ['list' => $scope]) }}" wire:navigate class="min-w-0 truncate text-sm font-semibold text-gray-700 hover:underline dark:text-gray-200">{{ $title }}</a>
        @if ($total > 0)<span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">{{ $total }}</span>@endif
    </div>
    <ul class="px-1 py-1">
        @forelse ($tasks as $task)
            <li wire:key="embed-task-{{ $task->id }}-{{ (int) $task->done }}" class="flex min-h-[2.75rem] items-center gap-3 rounded-lg px-2 hover:bg-gray-50 dark:hover:bg-gray-700/40">
                <input type="checkbox" wire:click="toggle({{ $task->id }})" @checked($task->done) class="h-5 w-5 rounded-sm border-gray-300 text-indigo-600 dark:border-gray-600" aria-label="{{ __('Done') }}: {{ $task->title }}">
                <a href="{{ route('tasks.index', ['task' => $task->id]) }}" data-open-task="{{ $task->id }}" @class(['min-w-0 flex-1 break-words text-sm', 'text-gray-400 line-through dark:text-gray-500' => $task->done, 'text-gray-900 dark:text-gray-100' => ! $task->done])>{{ $task->title }}</a>
                @if (! $task->done && ($due = $lists->due($task)) !== '')
                    <span @class(['shrink-0 text-xs', 'text-red-600 dark:text-red-400' => $lists->isOverdue($task), 'text-gray-500 dark:text-gray-400' => ! $lists->isOverdue($task)])>{{ TaskInput::dueLabel($due) }}</span>
                @endif
            </li>
        @empty
            <li class="px-2 py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('No tasks here.') }}</li>
        @endforelse
    </ul>
    @if ($total > $tasks->count())
        <button type="button" wire:click="$set('all', true)" class="px-3 pb-1 text-sm text-indigo-600 dark:text-indigo-400">{{ __('Show all :count', ['count' => $total]) }}</button>
    @endif
    <form wire:submit="add" class="flex items-center gap-2 border-t border-gray-100 px-3 py-2 dark:border-gray-700">
        <input type="text" wire:model="text" maxlength="500" enterkeyhint="done" placeholder="{{ __('Add a task, e.g. “Order wood tomorrow”') }}" aria-label="{{ __('New task') }}" class="min-w-0 flex-1 border-0 bg-transparent p-1 text-sm text-gray-900 placeholder:text-gray-400 focus:ring-0 dark:text-gray-100">
        <button type="submit" class="shrink-0 rounded-full p-2 text-indigo-600 hover:bg-indigo-50 dark:text-indigo-400 dark:hover:bg-gray-700" aria-label="{{ __('Add') }}"><x-icon name="plus" class="h-5 w-5" /></button>
    </form>
</section>
