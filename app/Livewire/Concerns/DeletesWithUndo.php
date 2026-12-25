<?php

namespace App\Livewire\Concerns;

use App\Support\UndoDelete;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Delete at once and offer "Undo" (App\Support\UndoDelete; taken back by the undo-delete component
 * of the layout). In the view: no wire:confirm, or :wire:confirm with UndoDelete::question() where a
 * record may have files.
 */
trait DeletesWithUndo
{
    /**
     * @param  bool  $leaving  the page changes afterwards: the message is shown on the next one
     */
    protected function deleteWithUndo(?Model $record, ?string $message = null, bool $leaving = false): void
    {
        if (! $record) {
            return;
        }

        $token = UndoDelete::delete(Auth::user(), $record);
        $toast = ['message' => $message ?? __('Deleted.'), 'action' => $token ? ['label' => __('Undo'), 'event' => 'undo-delete', 'params' => ['token' => $token]] : null];

        if ($leaving) {
            session()->flash('toast', $toast);

            return;
        }

        $this->dispatch('toast', ...$toast);
    }
}
