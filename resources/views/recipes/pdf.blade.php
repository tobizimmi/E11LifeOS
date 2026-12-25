{{-- Recipe PDF: layout and accent from the PDF editor. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $recipe->title }}</title>
    <style>
        {!! \App\Support\RecipePdfLayout::scale(view('recipes.partials.pdf-styles', ['theme' => $theme, 'layout' => $layout])->render(), (float) ($layout['fit'] ?? 1)) !!}
    </style>
</head>
<body>
    @include('recipes.partials.pdf-recipe')
</body>
</html>
