{{-- The colour above a page (PageLook). Expects: $page. --}}
@if ($cover = \App\Support\PageLook::cover($page))
    <div class="-mx-6 -mt-6 mb-6 h-24 sm:-mx-8 sm:-mt-8 sm:h-36 {{ $cover }}" aria-hidden="true"></div>
@endif
