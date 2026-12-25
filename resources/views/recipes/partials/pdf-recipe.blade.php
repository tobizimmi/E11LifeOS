{{-- One recipe of the PDF: calm typography, clear hierarchy and plenty of white space. --}}
@php
    $small = $layout['paper'] === 'A5';
    $total = (int) $recipe->prep_time + (int) $recipe->cook_time;
    $facts = array_filter([
        $servings ? [__('Servings'), (string) $servings] : null,
        $recipe->prep_time ? [__('Prep'), $recipe->prep_time.' '.__('min')] : null,
        $recipe->cook_time ? [__('Cooking'), $recipe->cook_time.' '.__('min')] : null,
        $total && $recipe->prep_time && $recipe->cook_time ? [__('Total'), $total.' '.__('min')] : null,
        $recipe->difficultyLabel() ? [__('Difficulty'), $recipe->difficultyLabel()] : null,
    ]);
    $plainIngredients = collect($ingredients)->reject(fn ($ingredient) => $ingredient['isSection'])->count();
    $eyebrow = $recipe->categories->pluck('name')->implode(' · ');
@endphp
@if ($image && $layout['photo'] === 'large')
    <img src="{{ $image }}" alt="" class="photo">
@endif

<table class="layout">
    <tr>
        <td>
            @if ($eyebrow !== '')
                <p class="eyebrow">{{ $eyebrow }}</p>
            @endif
            <h1>{{ $recipe->title }}</h1>
            @if ($layout['description'] && $recipe->description)
                <p class="lead">{!! nl2br(e($recipe->description)) !!}</p>
            @endif
        </td>
        @if ($image && $layout['photo'] === 'small')
            <td style="width: {{ $small ? '36mm' : '50mm' }}; text-align: right;"><img src="{{ $image }}" alt="" class="photo-small"></td>
        @endif
    </tr>
</table>

@if ($facts !== [])
    <table @class(['facts', 'joined' => $layout['nutrition'] && $nutrition !== []])>
        <tr>
            @foreach ($facts as [$label, $value])
                <td><span class="fact-label">{{ $label }}</span><span class="fact-value">{{ $value }}</span></td>
            @endforeach
        </tr>
    </table>
@endif

@if ($layout['nutrition'] && $nutrition !== [])
    {{-- Up here, so the values never end up alone on a second page. --}}
    <table @class(['facts', 'below' => $facts !== []])>
        <tr>
            @foreach ($nutrition as $key => $value)
                <td style="width: {{ round(100 / count($nutrition), 2) }}%;"><span class="fact-label">{{ \App\Models\Recipe::nutritionLabel($key)[0] }}</span><span class="fact-value">{{ str_replace('.', ',', (string) $value) }} {{ \App\Models\Recipe::nutritionLabel($key)[1] }}</span></td>
            @endforeach
        </tr>
        <tr><td colspan="{{ count($nutrition) }}" class="facts-note">{{ __('Nutrition per serving') }}</td></tr>
    </table>
@endif

@php
    // The step number as a small picture: only there the renderer centers the figure exactly.
    $badge = function (int $number) use ($theme): string {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64"><circle cx="32" cy="32" r="32" fill="'.$theme['accent'].'"/>'
            .'<text x="32" y="'.($number > 9 ? 42 : 43.5).'" font-family="Helvetica" font-weight="bold" font-size="'.($number > 9 ? 28 : 32).'" fill="#ffffff" text-anchor="middle">'.$number.'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    };
    $amount = fn (array $ingredient): string => e(trim($ingredient['amount'].' '.$ingredient['unit']));
    $ingredients = array_values($ingredients);
    $half = (int) ceil(count($ingredients) / 2);
    $columns = $layout['layout'] === 'columns' && $ingredients !== [] && \App\Support\RecipePdfLayout::ingredientsFitBesideSteps($recipe, $ingredients, $layout, (bool) $image);
@endphp

@if ($columns)
    {{-- Beside the steps, but not as a table: a table row never breaks across pages and would move to page two as a whole. --}}
    <div class="columns">
    <div class="aside">
        <h2>{{ __('Ingredients') }}</h2>
        <div class="card">
            <table class="ingredients">
                @foreach ($ingredients as $ingredient)
                    @if ($ingredient['isSection'])
                        <tr><td colspan="2" class="group">{{ $ingredient['name'] }}</td></tr>
                    @else
                        <tr @class(['last' => $loop->last])><td class="amount">{!! $amount($ingredient) !!}</td><td>{{ $ingredient['name'] }}</td></tr>
                    @endif
                @endforeach
            </table>
        </div>
    </div>
@elseif ($ingredients !== [])
    <h2>{{ __('Ingredients') }}</h2>
    <div class="card">
        @if ($plainIngredients > 6)
            <table class="ingredients pairs">
                @for ($row = 0; $row < $half; $row++)
                    <tr @class(['last' => $row === $half - 1])>
                        @foreach ([$ingredients[$row], $ingredients[$row + $half] ?? null] as $ingredient)
                            @if ($ingredient === null)
                                <td colspan="2" class="empty"></td>
                            @elseif ($ingredient['isSection'])
                                <td colspan="2" class="group">{{ $ingredient['name'] }}</td>
                            @else
                                <td class="amount">{!! $amount($ingredient) !!}</td><td class="name">{{ $ingredient['name'] }}</td>
                            @endif
                        @endforeach
                    </tr>
                @endfor
            </table>
        @else
            <table class="ingredients">
                @foreach ($ingredients as $ingredient)
                    @if ($ingredient['isSection'])
                        <tr><td colspan="2" class="group">{{ $ingredient['name'] }}</td></tr>
                    @else
                        <tr @class(['last' => $loop->last])><td class="amount">{!! $amount($ingredient) !!}</td><td>{{ $ingredient['name'] }}</td></tr>
                    @endif
                @endforeach
            </table>
        @endif
    </div>
@endif

<div class="{{ $columns ? 'beside' : 'section' }}" @if ($columns) style="min-height: {{ \App\Support\RecipePdfLayout::listHeight($ingredients, $small) * ($layout['fit'] ?? 1) }}pt;" @endif>
    @foreach ($steps as $number => $step)
        {{-- The heading stays with the first step. --}}
        <div class="keep">
            @if ($loop->first)<h2>{{ __('Preparation') }}</h2>@endif
            <table class="step"><tr><td class="step-number"><img src="{{ $badge($number + 1) }}" alt="{{ $number + 1 }}" class="badge"></td><td>{!! nl2br(e($step)) !!}</td></tr></table>
            @includeWhen($loop->last, 'recipes.partials.pdf-meta')
        </div>
    @endforeach
</div>
@if ($columns)</div>@endif
@includeWhen($steps === [], 'recipes.partials.pdf-meta')

@if ($layout['notes'])
    <div class="section keep">
        <h2>{{ __('Notes') }}</h2>
        @for ($line = 0; $line < ($small ? 4 : 6); $line++)
            <div class="notes-line"></div>
        @endfor
    </div>
@endif
