{{-- Sender, address of the tenant and date of a letter. --}}
@php
    $flat = ($tenant->unit ? $tenant->unit.', ' : '').($realEstate->address() ?: $realEstate->name);
@endphp
<p class="small muted">{{ $realEstate->landlordNames() }}@if ($realEstate->landlord_address) · {{ $realEstate->landlord_address }}@endif</p>
<p style="margin: 18pt 0;">{{ $tenant->name }}<br>{{ ($newAddress ?? false) && $tenant->new_address ? $tenant->new_address : $flat }}</p>
<p style="text-align: right;">{{ ($date ?? today())->format('d.m.Y') }}</p>
