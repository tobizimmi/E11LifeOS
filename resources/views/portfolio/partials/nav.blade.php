{{-- Sections of the portfolio ($active: route name of the current section). --}}
@php
    $section = fn (string $route, string $icon, string $label) => [$route => [$icon, $label, route($route)]];
@endphp
<x-section-nav two-level area="portfolio" :label="__('Portfolio')" :active="$active" :groups="[
    __('Depot') => $section('portfolio.index', '📈', __('Overview')) + $section('portfolio.transactions', '🧾', __('Transactions')) + $section('portfolio.dividends', '💰', __('Dividends')) + $section('portfolio.savings', '💶', __('Savings plans')),
    __('Check') => $section('portfolio.analysis', '📊', __('Analysis')) + $section('portfolio.rebalancing', '⚖', __('Rebalancing')) + $section('portfolio.strategy', '🎯', __('Strategy')) + $section('portfolio.taxes', '🧮', __('Taxes')),
    __('In view') => $section('portfolio.watchlist', '👀', __('Watchlist')) + $section('portfolio.alerts', '🔔', __('Alerts')) + $section('portfolio.news', '📰', __('News')),
    __('Ideas') => $section('portfolio.recommendations', '🔎', __('Recommendations')) + $section('portfolio.market', '🧭', __('Market analysis')) + $section('portfolio.insights', '🕵️', __('Insiders & analysts')) + $section('portfolio.discover', '🌍', __('Discover')) + $section('portfolio.instagram', '📸', __('Instagram')),
    __('Data') => $section('portfolio.banking', '🏦', __('Bank sync')) + $section('portfolio.import', '📥', __('Import')) + $section('portfolio.settings', '⚙', __('Settings')),
]" />
