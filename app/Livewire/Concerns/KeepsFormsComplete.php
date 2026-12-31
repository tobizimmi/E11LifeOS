<?php

namespace App\Livewire\Concerns;

use ReflectionClass;

/**
 * A page left open during a deploy sends its form as it was before. Fields the new version added are filled
 * with their default, so the open page goes on instead of failing with "Undefined array key".
 */
trait KeepsFormsComplete
{
    public function hydrateKeepsFormsComplete(): void
    {
        foreach ((new ReflectionClass($this))->getDefaultProperties() as $name => $default) {
            // Only forms (named fields); a list is as long as the member made it.
            if (is_array($default) && $default !== [] && ! array_is_list($default) && is_array($this->{$name} ?? null)) {
                $this->{$name} += $default;
            }
        }
    }
}
