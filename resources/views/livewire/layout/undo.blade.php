<?php

use App\Support\UndoDelete;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * Takes back a deletion offered in a toast (DeletesWithUndo), on whatever page the member is by then.
 */
new class extends Component
{
    #[On('undo-delete')]
    public function restore(string $token): void
    {
        // Several entries at once come as one list, the last deleted first.
        $restored = false;

        foreach (array_reverse(array_slice(explode(',', $token), 0, 500)) as $one) {
            $restored = UndoDelete::restore(Auth::user(), $one) || $restored;
        }

        $this->dispatch('toast', message: $restored ? __('It is back.') : __('This can no longer be taken back.'));

        if ($restored) {
            $this->js("Livewire.all().filter((component) => component.id !== '{$this->getId()}').forEach((component) => component.\$wire.\$refresh())");
        }
    }
}; ?>

<div></div>
