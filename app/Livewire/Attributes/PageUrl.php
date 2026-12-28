<?php

namespace App\Livewire\Attributes;

use Livewire\Attributes\Url;

/**
 * Like Livewire's Url, but silent when the component stands inside a page (mounted with `embed`):
 * the address then belongs to the page, and several embedded components must not fight over it.
 */
#[\Attribute]
class PageUrl extends Url
{
    private bool $embedded = false;

    /**
     * @param  array<string, mixed>|null  $params
     */
    public function mount(?array $params = null): void
    {
        $this->embedded = isset($params['embed']);

        if (! $this->embedded) {
            parent::mount();
        }
    }

    public function dehydrate($context): void
    {
        if (! $this->embedded) {
            parent::dehydrate($context);
        }
    }
}
