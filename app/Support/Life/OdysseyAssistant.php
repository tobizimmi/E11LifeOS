<?php

namespace App\Support\Life;

use App\Models\OdysseyPlan;
use App\Support\AiFeatures;
use App\Support\StructuredAi;

/**
 * Optional AI help for the Odyssey plan: suggests guiding questions and brainstorms a draft (title,
 * description and five-year timeline) for one of the three life designs. Uses the Second Brain AI
 * switch; when that is off, the buttons disappear and nothing is sent.
 */
class OdysseyAssistant extends StructuredAi
{
    protected const FEATURE = AiFeatures::BRAIN;

    /**
     * Suggest open questions this plan should raise.
     *
     * @param  array<string, mixed>  $context
     * @return list<string>
     */
    public function questions(string $variant, array $context): array
    {
        $result = $this->ask(
            [['type' => 'text', 'text' => $this->describe($variant, $context)."\n\nSchlage drei kurze, konkrete offene Fragen (auf Deutsch) vor, die dieser Lebensentwurf aufwirft – Dinge, die die Person herausfinden oder ausprobieren müsste."]],
            ['type' => 'object', 'properties' => ['questions' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 3]], 'required' => ['questions']],
            maxTokens: 1000,
            system: $this->system(),
        );

        $items = is_array($result['questions'] ?? null) ? $result['questions'] : [];
        $clean = array_values(array_filter(array_map(fn ($q) => mb_substr(trim((string) $q), 0, 1000), $items), fn (string $q) => $q !== ''));

        return array_slice($clean, 0, OdysseyPlan::QUESTIONS);
    }

    /**
     * Brainstorm a draft for the plan: a title, a short description and five-year lines.
     *
     * @param  array<string, mixed>  $context
     * @return array{title: string, summary: string, years: list<string>}
     */
    public function brainstorm(string $variant, array $context): array
    {
        $result = $this->ask(
            [['type' => 'text', 'text' => $this->describe($variant, $context)."\n\nEntwirf einen inspirierenden, aber realistischen Vorschlag für dieses Leben: eine kurze Überschrift, eine Beschreibung (3–5 Sätze) und für jedes der fünf Jahre eine konkrete Zeile (Meilenstein). Alles auf Deutsch, in der Du-Form."]],
            [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string'],
                    'summary' => ['type' => 'string'],
                    'years' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => OdysseyPlan::YEARS, 'maxItems' => OdysseyPlan::YEARS],
                ],
                'required' => ['title', 'summary', 'years'],
            ],
            maxTokens: 2000,
            system: $this->system(),
        );

        $rawYears = is_array($result['years'] ?? null) ? $result['years'] : [];
        $years = array_slice(array_values(array_map(fn ($line) => mb_substr(trim((string) $line), 0, 500), $rawYears)), 0, OdysseyPlan::YEARS);

        return [
            'title' => mb_substr(trim((string) ($result['title'] ?? '')), 0, 255),
            'summary' => mb_substr(trim((string) ($result['summary'] ?? '')), 0, 5000),
            'years' => array_pad($years, OdysseyPlan::YEARS, ''),
        ];
    }

    private function system(): string
    {
        return 'Du bist ein einfühlsamer Lebens- und Karrierecoach nach der Methode "Designing Your Life" von Bill Burnett und Dave Evans. '
            .'Du hilfst dabei, drei mögliche Zukünfte durchzuspielen, ohne zu bewerten oder zu drängen. Antworte ausschließlich im geforderten JSON-Schema.';
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function describe(string $variant, array $context): string
    {
        $variants = OdysseyPlan::variants();
        $meta = $variants[$variant] ?? null;
        $lines = [];

        if ($meta !== null) {
            $lines[] = 'Lebensentwurf: '.$meta['label'].' – '.$meta['prompt'];
        }

        $title = trim((string) ($context['title'] ?? ''));
        $summary = trim((string) ($context['summary'] ?? ''));
        $years = is_array($context['years'] ?? null) ? array_filter(array_map(fn ($line) => trim((string) $line), $context['years'])) : [];

        if ($title !== '') {
            $lines[] = 'Bisherige Überschrift: '.$title;
        }

        if ($summary !== '') {
            $lines[] = 'Bisherige Beschreibung: '.$summary;
        }

        if ($years !== []) {
            $lines[] = 'Bisherige Jahres-Stichpunkte: '.implode(' | ', $years);
        }

        if (count($lines) <= 1) {
            $lines[] = 'Es gibt noch keine Eingaben – hilf beim leeren Blatt.';
        }

        return implode("\n", $lines);
    }
}
