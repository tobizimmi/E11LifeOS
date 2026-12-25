{{-- Tags and source; kept with the last step, so they never stand alone on a page. --}}
@php($tags = $layout['tags'] ? $recipe->tags->pluck('name') : collect())
@if (($layout['source'] && $recipe->source_url) || $tags->isNotEmpty())
    <p class="meta">
        @if ($tags->isNotEmpty())
            <span class="tag">{{ $tags->map(fn ($tag) => '#'.$tag)->implode('  ') }}</span>@if ($layout['source'] && $recipe->source_url) &nbsp;·&nbsp; @endif
        @endif
        @if ($layout['source'] && $recipe->source_url)
            {{ __('Source') }}: {{ \Illuminate\Support\Str::limit($recipe->source_url, 90) }}
        @endif
    </p>
@endif
