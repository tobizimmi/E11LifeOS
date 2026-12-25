<?php

use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component {}; ?>

<div>
    <x-slot name="header">
        <x-page-header :title="__('Recipe categories')" :back="[route('recipes.index'), __('All recipes')]" />
    </x-slot>

    <div class="py-4 sm:py-6">
        <div class="mx-auto max-w-2xl px-4 sm:px-6 lg:px-8">
            <section class="rounded-2xl bg-white p-4 shadow-xs sm:p-6 dark:bg-gray-800"><livewire:recipes.category-list /></section>
        </div>
    </div>
</div>
