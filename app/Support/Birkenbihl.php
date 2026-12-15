<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Learning impulses in the spirit of Vera F. Birkenbihl's publicly known methods ("gehirn-gerechtes
 * Lernen"). The texts are short original summaries, not verbatim quotes, and are attributed as
 * "nach Ansätzen von Vera F. Birkenbihl". Used for the learning area and the daily dashboard impulse.
 */
class Birkenbihl
{
    /**
     * The method cards for the learning area.
     *
     * @return list<array{key: string, icon: string, title: string, summary: string, tip: string}>
     */
    public static function methods(): array
    {
        return [
            ['key' => 'brain_friendly', 'icon' => '🧠', 'title' => __('Learn brain-friendly'), 'summary' => __('Learn the way the brain actually works: understand first, then remember. Meaning and context beat rote memorising.'), 'tip' => __('Ask "why?" before you memorise – understood things stick almost on their own.')],
            ['key' => 'abc_list', 'icon' => '🔤', 'title' => __('ABC list'), 'summary' => __('Use the alphabet as a scaffold: for a topic, jot an association for as many letters as you can. It activates what you already know.'), 'tip' => __('Pick a topic and fill an ABC list in three minutes – you know more than you think.')],
            ['key' => 'kawa', 'icon' => '🔡', 'title' => __('KaWa (word associations)'), 'summary' => __('Take a key word and find a fitting term for each of its letters. It helps you really grasp a concept.'), 'tip' => __('Turn an important word into a KaWa to understand it more deeply.')],
            ['key' => 'kaga', 'icon' => '🎨', 'title' => __('KaGa (draw it)'), 'summary' => __('Connect content visually and graphically instead of writing linear notes. Pictures and links are remembered better.'), 'tip' => __('Sketch instead of note – images stay.')],
            ['key' => 'no_non_learners', 'icon' => '🌱', 'title' => __('There are no non-learners'), 'summary' => __('People are not incapable of learning – only the method is often unsuitable. Change the approach, not your self-worth.'), 'tip' => __('Not working? Switch the method, don\'t doubt yourself.')],
            ['key' => 'humor', 'icon' => '😄', 'title' => __('Learn with joy & humour'), 'summary' => __('Positive emotions anchor knowledge. What is fun is remembered; pressure and boredom block it.'), 'tip' => __('Make learning light and playful – what brings joy stays.')],
            ['key' => 'stress_blocks', 'icon' => '🧘', 'title' => __('Stress blocks the brain'), 'summary' => __('Under fear or pressure the thinking brain shuts down. Calm comes before clever.'), 'tip' => __('Take a short pause before hard tasks – settle first, then think.')],
            ['key' => 'knowledge_islands', 'icon' => '🧩', 'title' => __('Connect knowledge islands'), 'summary' => __('New knowledge sticks when it docks onto what you already know. Linking beats cramming.'), 'tip' => __('Ask "what does this remind me of?" and connect it to something familiar.')],
            ['key' => 'decode', 'icon' => '🗣️', 'title' => __('De-/encode vocabulary'), 'summary' => __('For languages, decode word-for-word literally instead of just translating. The foreign grammar suddenly makes sense.'), 'tip' => __('Translate word by word first – the structure becomes logical.')],
            ['key' => 'pygmalion', 'icon' => '✨', 'title' => __('The expectation effect'), 'summary' => __('Expectations shape outcomes (Pygmalion effect). What we expect from ourselves and others tends to come true.'), 'tip' => __('Expect good things of yourself and others – expectation works.')],
            ['key' => 'aha', 'icon' => '💡', 'title' => __('AHA instead of OHO'), 'summary' => __('A conclusion you reach yourself (AHA) anchors far deeper than merely being amazed (OHO).'), 'tip' => __('Don\'t just consume – draw your own conclusion from what you learn.')],
            ['key' => 'self_motivation', 'icon' => '🔥', 'title' => __('Motivation from within'), 'summary' => __('Learning from your own drive carries much further than learning under pressure. Find your "what for".'), 'tip' => __('Name your personal reason – inner motivation lasts.')],
            ['key' => 'spaced', 'icon' => '🔁', 'title' => __('Repeat with spacing'), 'summary' => __('Your inner archive keeps what you revisit in intervals. Short but regular beats long and rare.'), 'tip' => __('Review after 10 minutes, one day, one week – briefly, but regularly.')],
            ['key' => 'chunks', 'icon' => '⏱️', 'title' => __('Small chunks, focused'), 'summary' => __('Short and frequent beats long and draining. Attention works in waves, not marathons.'), 'tip' => __('Work and learn in 20–30 minute blocks with real breaks.')],
        ];
    }

    /**
     * Today's impulse (one method card), rotating deterministically by the day of the year.
     *
     * @return array{key: string, icon: string, title: string, summary: string, tip: string}
     */
    public static function impulseFor(Carbon $date): array
    {
        $methods = self::methods();

        return $methods[$date->dayOfYear % count($methods)];
    }

    /**
     * @return array{key: string, icon: string, title: string, summary: string, tip: string}|null
     */
    public static function method(string $key): ?array
    {
        foreach (self::methods() as $method) {
            if ($method['key'] === $key) {
                return $method;
            }
        }

        return null;
    }
}
