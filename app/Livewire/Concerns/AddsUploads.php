<?php

namespace App\Livewire\Concerns;

use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Uploads for fields that take several files: files chosen one after another are added. Livewire
 * itself replaces the earlier ones, so on a phone only the last photo was left. The view shows them
 * with x-chosen-files, or has a button of its own that removes a single file.
 */
trait AddsUploads
{
    use WithFileUploads {
        _finishUpload as private finishUploadOfLivewire;
    }

    /**
     * @param  string  $name
     * @param  array<int, string>  $tmpPath
     * @param  bool  $isMultiple
     * @param  bool  $append
     */
    public function _finishUpload($name, $tmpPath, $isMultiple, $append = false): void
    {
        $this->finishUploadOfLivewire($name, $tmpPath, $isMultiple, $append || $isMultiple);
    }

    /** The button of x-chosen-files; only for fields that hold uploads. */
    public function removeUpload(string $field, int $index): void
    {
        abort_unless(property_exists($this, $field) && is_array($this->{$field}) && ($this->{$field}[$index] ?? null) instanceof TemporaryUploadedFile, 422);

        unset($this->{$field}[$index]);
        $this->{$field} = array_values($this->{$field});
        $this->resetValidation();
    }
}
