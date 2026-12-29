<?php

namespace App\Livewire\Concerns;

use Livewire\WithFileUploads;

/**
 * Uploads for fields that take several files: files chosen one after another are added. Livewire
 * itself replaces the earlier ones, so on a phone only the last photo was left. The view needs a
 * button that removes a single file.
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
}
