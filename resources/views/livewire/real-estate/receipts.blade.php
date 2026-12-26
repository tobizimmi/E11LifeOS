<?php

use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/** Receipts and documents of all properties. */
new #[Layout('layouts.app')] class extends Component {}; ?>

<div>
    <x-slot name="header">
        <x-page-header :title="__('Receipts and documents')" :back="[route('real-estate.index'), __('Real estate')]" />
    </x-slot>
    <div class="py-6"><div class="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8"><livewire:real-estate.receipt-list /></div></div>
</div>
