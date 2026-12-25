<h3 class="{{ $heading }}">{{ __('Free until the next salary') }}</h3>
@if ($until)
    @include('finance.until-salary')
@else
    <p class="mt-2 text-sm {{ $muted }}">{{ __('Needs an account balance and at least two salaries in your bookings.') }}</p>
@endif
