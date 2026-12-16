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
     * @return list<array{key: string, icon: string, title: string, summary: string, tip: string, detail: string, practice: string}>
     */
    public static function methods(): array
    {
        return [
            [
                'key' => 'brain_friendly',
                'icon' => '🧠',
                'title' => __('Learn brain-friendly'),
                'summary' => __('Learn the way the brain actually works: understand first, then remember. Meaning and context beat rote memorising.'),
                'tip' => __('Ask "why?" before you memorise – understood things stick almost on their own.'),
                'detail' => __('The brain stores meaning, not letters. Once you grasp what something is really about, you build a structure that details slot into almost by themselves. Memorising without understanding falls apart fast.'),
                'practice' => __('Take a topic and explain it in your own words as if to a child. Wherever you stumble, you have not truly understood it yet.'),
            ],
            [
                'key' => 'abc_list',
                'icon' => '🔤',
                'title' => __('ABC list'),
                'summary' => __('Use the alphabet as a scaffold: for a topic, jot an association for as many letters as you can. It activates what you already know.'),
                'tip' => __('Pick a topic and fill an ABC list in three minutes – you know more than you think.'),
                'detail' => __('The letters give your mind fixed hooks. Going through them one by one pulls associations out of your long-term memory that free recall would miss. The empty letters show exactly where your knowledge is still thin.'),
                'practice' => __('Write the letters down the page, set a timer for three minutes and note one word per letter for your topic. Then revisit the blanks – they mark your next learning steps.'),
            ],
            [
                'key' => 'kawa',
                'icon' => '🔡',
                'title' => __('KaWa (word associations)'),
                'summary' => __('Take a key word and find a fitting term for each of its letters. It helps you really grasp a concept.'),
                'tip' => __('Turn an important word into a KaWa to understand it more deeply.'),
                'detail' => __('A KaWa spells a key word vertically and finds a meaningful term for each letter. Forcing one word per letter makes you circle the concept from several sides instead of memorising a dry definition.'),
                'practice' => __('Write a central word downwards and add one fitting term per letter. Read your KaWa aloud – it is your own personal definition.'),
            ],
            [
                'key' => 'kaga',
                'icon' => '🎨',
                'title' => __('KaGa (draw it)'),
                'summary' => __('Connect content visually and graphically instead of writing linear notes. Pictures and links are remembered better.'),
                'tip' => __('Sketch instead of note – images stay.'),
                'detail' => __('A KaGa replaces linear notes with a drawn picture: a central image, branches, symbols and connections. The brain remembers pictures and spatial links far better than lines of text.'),
                'practice' => __('Take one topic and draw it instead of writing it: a symbol in the middle, branches outward, arrows for relationships. Ugly drawings are fine – the drawing itself is what anchors it.'),
            ],
            [
                'key' => 'no_non_learners',
                'icon' => '🌱',
                'title' => __('There are no non-learners'),
                'summary' => __('People are not incapable of learning – only the method is often unsuitable. Change the approach, not your self-worth.'),
                'tip' => __('Not working? Switch the method, don\'t doubt yourself.'),
                'detail' => __('Nobody is "bad at" maths or languages by nature – usually the method simply did not fit the brain. Shifting the blame from yourself to the approach frees the energy you actually need to learn.'),
                'practice' => __('Think of something you "can\'t do". Write down three completely different ways to approach it and try the most unusual one first.'),
            ],
            [
                'key' => 'humor',
                'icon' => '😄',
                'title' => __('Learn with joy & humour'),
                'summary' => __('Positive emotions anchor knowledge. What is fun is remembered; pressure and boredom block it.'),
                'tip' => __('Make learning light and playful – what brings joy stays.'),
                'detail' => __('Emotions decide what gets stored. Material tied to laughter, curiosity or a good mood gets a priority tag, while pressure and boredom make the brain filter it out. Joy is not a nice extra – it is a memory mechanism.'),
                'practice' => __('Make the thing you are learning funny or absurd on purpose: an exaggerated image, a silly rhyme, a joke. The sillier, the stickier.'),
            ],
            [
                'key' => 'stress_blocks',
                'icon' => '🧘',
                'title' => __('Stress blocks the brain'),
                'summary' => __('Under fear or pressure the thinking brain shuts down. Calm comes before clever.'),
                'tip' => __('Take a short pause before hard tasks – settle first, then think.'),
                'detail' => __('Under fear or pressure the brain sends its energy to the survival regions and throttles the thinking cortex – the classic blackout. A little pressure helps focus, but too much blocks it. You cannot force your way through; you calm the system first.'),
                'practice' => __('Before a hard task, breathe out slowly for a count of six, twice. Only once your body has settled does the clever part of your brain come back online.'),
            ],
            [
                'key' => 'knowledge_islands',
                'icon' => '🧩',
                'title' => __('Connect knowledge islands'),
                'summary' => __('New knowledge sticks when it docks onto what you already know. Linking beats cramming.'),
                'tip' => __('Ask "what does this remind me of?" and connect it to something familiar.'),
                'detail' => __('New knowledge only sticks when it docks onto something you already know – an existing "knowledge island". Isolated facts drift off; connected ones become part of a growing network.'),
                'practice' => __('For anything new, ask: "What do I already know that this resembles?" Build a bridge to that island in one sentence before moving on.'),
            ],
            [
                'key' => 'decode',
                'icon' => '🗣️',
                'title' => __('De-/encode vocabulary'),
                'summary' => __('For languages, decode word-for-word literally instead of just translating. The foreign grammar suddenly makes sense.'),
                'tip' => __('Translate word by word first – the structure becomes logical.'),
                'detail' => __('The language method decodes a foreign sentence word-for-word into your own language first, keeping the foreign word order. The strange structure suddenly becomes visible and logical, and you absorb grammar without learning rules.'),
                'practice' => __('Take one foreign sentence and write the literal word-by-word meaning under each word. Notice how the foreign logic reveals itself.'),
            ],
            [
                'key' => 'pygmalion',
                'icon' => '✨',
                'title' => __('The expectation effect'),
                'summary' => __('Expectations shape outcomes (Pygmalion effect). What we expect from ourselves and others tends to come true.'),
                'tip' => __('Expect good things of yourself and others – expectation works.'),
                'detail' => __('Expectations quietly steer behaviour and results (the Pygmalion effect). People who expect good things of themselves, and those who believe in others, tend to get them – the expectation shapes the actions that follow.'),
                'practice' => __('Catch one negative expectation you hold about yourself today and rephrase it as a confident one. Watch how it changes the way you act.'),
            ],
            [
                'key' => 'aha',
                'icon' => '💡',
                'title' => __('AHA instead of OHO'),
                'summary' => __('A conclusion you reach yourself (AHA) anchors far deeper than merely being amazed (OHO).'),
                'tip' => __('Don\'t just consume – draw your own conclusion from what you learn.'),
                'detail' => __('An insight you reach yourself (AHA) carves a deep trace, while merely being told something impressive (OHO) fades quickly. The effort of concluding for yourself is exactly what makes it stick.'),
                'practice' => __('When you learn something, stop before the explanation and try to work out the "why" yourself first. Let yourself have the AHA.'),
            ],
            [
                'key' => 'self_motivation',
                'icon' => '🔥',
                'title' => __('Motivation from within'),
                'summary' => __('Learning from your own drive carries much further than learning under pressure. Find your "what for".'),
                'tip' => __('Name your personal reason – inner motivation lasts.'),
                'detail' => __('Motivation from pressure runs out fast; motivation from your own "what for" carries for years. Knowing why something matters to you personally turns a chore into a pull.'),
                'practice' => __('Write one sentence: "I am learning this because ___." If you cannot finish it honestly, find the real reason or drop the task.'),
            ],
            [
                'key' => 'spaced',
                'icon' => '🔁',
                'title' => __('Repeat with spacing'),
                'summary' => __('Your inner archive keeps what you revisit in intervals. Short but regular beats long and rare.'),
                'tip' => __('Review after 10 minutes, one day, one week – briefly, but regularly.'),
                'detail' => __('Your memory keeps what it meets again before it fades. Reviewing at growing intervals – minutes, a day, a week, a month – resets the forgetting curve each time and moves knowledge into long-term storage. Short and regular beats long and rare.'),
                'practice' => __('After learning something, plan three tiny reviews: after 10 minutes, after one day, after one week. Each takes about a minute.'),
            ],
            [
                'key' => 'chunks',
                'icon' => '⏱️',
                'title' => __('Small chunks, focused'),
                'summary' => __('Short and frequent beats long and draining. Attention works in waves, not marathons.'),
                'tip' => __('Work and learn in 20–30 minute blocks with real breaks.'),
                'detail' => __('Attention runs in waves, not marathons. Short, focused blocks with real breaks keep the mind fresh and use the memory boost that happens at the start and the end of each session.'),
                'practice' => __('Set a 25-minute timer, work on one thing only, then take a real 5-minute break away from the screen. Repeat.'),
            ],
            [
                'key' => 'inner_archive',
                'icon' => '🗄️',
                'title' => __('Your inner archive'),
                'summary' => __('Think of memory as an archive you keep filling, not a box that fills up. The more you file away well, the easier new things find a place.'),
                'tip' => __('File new knowledge consciously: where does it belong, what is it next to?'),
                'detail' => __('Memory is not a container that runs full – it is an archive that works better the more it holds, because new things attach to what is already filed. Good filing (clear context, links, images) is what makes retrieval easy later.'),
                'practice' => __('After learning, ask: "Under which drawer do I file this, and what is it next to?" The act of filing is the act of remembering.'),
            ],
            [
                'key' => 'w_questions',
                'icon' => '❓',
                'title' => __('Dig in with W-questions'),
                'summary' => __('Who, what, why, how, what-if: questions force the brain to process actively instead of just reading over the surface.'),
                'tip' => __('Turn a heading into questions before you read on.'),
                'detail' => __('A question puts the brain into search mode, and searching is what stores. Asking who/what/why/how/what-if about a topic turns passive reading into active understanding and surfaces exactly the gaps you still have.'),
                'practice' => __('Before reading a section, write three questions you expect it to answer. Read to answer them.'),
            ],
            [
                'key' => 'both_and',
                'icon' => '⚖️',
                'title' => __('Think "both-and"'),
                'summary' => __('Many things are not either-or but both-and. Complementary thinking opens solutions that a forced choice hides.'),
                'tip' => __('When stuck on "either A or B", ask: how could it be both?'),
                'detail' => __('Framing a question as either-or often hides the better answer. Complementary thinking asks how two seemingly opposite things can both be true or both have their place – which is where many creative solutions live.'),
                'practice' => __('Take a decision you framed as either-or and write one option that keeps the good of both sides.'),
            ],
        ];
    }

    /**
     * Today's impulse (one method card), rotating deterministically by the day of the year.
     *
     * @return array{key: string, icon: string, title: string, summary: string, tip: string, detail: string, practice: string}
     */
    public static function impulseFor(Carbon $date): array
    {
        $methods = self::methods();

        return $methods[$date->dayOfYear % count($methods)];
    }

    /**
     * @return array{key: string, icon: string, title: string, summary: string, tip: string, detail: string, practice: string}|null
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

    /**
     * A short intro to the idea behind the learning area (original wording, not a quote).
     *
     * @return array{title: string, body: string}
     */
    public static function intro(): array
    {
        return [
            'title' => __('Learning the brain-friendly way'),
            'body' => __('Vera F. Birkenbihl (1946–2011) was a German management trainer and author who made "brain-friendly learning" ("gehirn-gerechtes Lernen") popular. Her core idea: learning is easy when it fits how the brain works – understand before you memorise, connect to what you already know, use images and emotion, and drop the pressure. The impulses below turn that idea into small, practical steps (original summaries, not quotes).'),
        ];
    }

    /**
     * A worked example and a common mistake for a method, to make it concrete. Null for none.
     *
     * @return array{example: string, pitfall: string}|null
     */
    public static function extras(string $key): ?array
    {
        $extras = [
            'brain_friendly' => ['example' => __('Instead of memorising "capital of Australia = Canberra", you picture why: a planned compromise city between rival Sydney and Melbourne – now it sticks.'), 'pitfall' => __('Re-reading the same page feels like learning but mostly builds false confidence.')],
            'abc_list' => ['example' => __('Topic "healthy living": A = apples, B = breathing, C = cooking fresh, D = daily walk … you surprise yourself how much comes up.'), 'pitfall' => __('Forcing every single letter – skip the hard ones and come back; the point is flow, not completeness.')],
            'kawa' => ['example' => __('LERNEN → L = leicht, E = eigene Fragen, R = Ruhe, N = neu verknüpfen, E = Emotion, N = nochmal.'), 'pitfall' => __('Searching for the "perfect" word per letter – the first fitting association is usually the most telling.')],
            'kaga' => ['example' => __('For "photosynthesis" you draw a sun, an arrow to a leaf, bubbles for oxygen – the picture recalls the process at a glance.'), 'pitfall' => __('Trying to draw beautifully. Rough symbols anchor just as well – it is about the links, not the art.')],
            'no_non_learners' => ['example' => __('"I can\'t do languages" often means the school method (grammar drills) did not fit – decoding and listening may work far better.'), 'pitfall' => __('Mistaking "this method failed" for "I failed".')],
            'humor' => ['example' => __('To remember that "Nostalgie" fades rose-tinted memories, picture glasses with rose lenses that make everything look cosy.'), 'pitfall' => __('Forcing a joke onto dry content and giving up – start with a single playful image.')],
            'stress_blocks' => ['example' => __('Before a test the mind goes blank; two slow breaths bring the known answers back within seconds.'), 'pitfall' => __('Pushing harder when blocked – that deepens the block instead of clearing it.')],
            'knowledge_islands' => ['example' => __('A new word "benevolent" docks onto the known "bene" (good, as in benefit) – instantly meaningful.'), 'pitfall' => __('Learning a fact in isolation with no hook to anything you already know.')],
            'decode' => ['example' => __('"Je m\'appelle Anna" decodes word-for-word as "I me call Anna" – the reflexive structure becomes visible.'), 'pitfall' => __('Jumping straight to a smooth translation and losing the foreign structure you were trying to feel.')],
            'pygmalion' => ['example' => __('A teacher told that a class is gifted tends to teach more warmly – and the class really does better.'), 'pitfall' => __('Low expectations becoming a quiet self-fulfilling prophecy.')],
            'aha' => ['example' => __('Instead of being told the formula, you notice the pattern in three examples yourself – and never forget it.'), 'pitfall' => __('Skipping ahead to the solution and robbing yourself of the insight.')],
            'self_motivation' => ['example' => __('"I learn Spanish because I want to talk with my partner\'s family" carries far longer than "for the exam".'), 'pitfall' => __('Relying on willpower alone instead of a reason that actually pulls you.')],
            'spaced' => ['example' => __('A word reviewed after 10 min, a day and a week is remembered far longer than one crammed ten times in an hour.'), 'pitfall' => __('Cramming everything the night before – it fades almost as fast as it came.')],
            'chunks' => ['example' => __('Four focused 25-minute blocks get more done than two draining hours in one sitting.'), 'pitfall' => __('"Just finishing this one thing" until focus is long gone and the time was wasted.')],
            'inner_archive' => ['example' => __('You file a new recipe next to similar dishes you already cook – later it comes to mind with them.'), 'pitfall' => __('Dumping facts in without a drawer – unfiled, they are as good as lost.')],
            'w_questions' => ['example' => __('Heading "The water cycle" → "What drives it? Why does it rain? What if it stopped?" You now read with purpose.'), 'pitfall' => __('Reading passively and realising at the end you cannot say what it was about.')],
            'both_and' => ['example' => __('"Work or family?" reframed: a fixed focus block for work AND a protected evening for family – both get their place.'), 'pitfall' => __('Forcing an either-or and discarding a solution that could have held both.')],
        ];

        return $extras[$key] ?? null;
    }

    /**
     * An inline SVG "Schaubild" illustrating a method, or null when it has none.
     * Strokes/fills use currentColor so the diagram adapts to light and dark mode.
     */
    public static function diagram(string $key): ?string
    {
        return match ($key) {
            'spaced' => self::forgettingCurveSvg(),
            'stress_blocks' => self::stressCurveSvg(),
            'abc_list' => self::abcListSvg(),
            'knowledge_islands' => self::knowledgeIslandsSvg(),
            'chunks' => self::chunksSvg(),
            'kaga' => self::kagaSvg(),
            default => null,
        };
    }

    /**
     * Forgetting curve that flattens with each spaced review.
     */
    private static function forgettingCurveSvg(): string
    {
        $memory = __('Memory');
        $time = __('Time');
        $review = __('Review');

        return <<<SVG
            <svg viewBox="0 0 320 170" class="h-auto w-full" role="img" fill="none" xmlns="http://www.w3.org/2000/svg">
                <line x1="34" y1="14" x2="34" y2="140" stroke="currentColor" stroke-width="1.5" opacity="0.5"/>
                <line x1="34" y1="140" x2="312" y2="140" stroke="currentColor" stroke-width="1.5" opacity="0.5"/>
                <polyline points="34,20 55,70 78,100 100,116 118,122" stroke="currentColor" stroke-width="2.5"/>
                <polyline points="118,30 140,66 162,88 182,98" stroke="currentColor" stroke-width="2.5"/>
                <polyline points="182,34 206,58 230,72 250,78" stroke="currentColor" stroke-width="2.5"/>
                <polyline points="250,40 278,52 304,58" stroke="currentColor" stroke-width="2.5"/>
                <line x1="118" y1="122" x2="118" y2="30" stroke="currentColor" stroke-width="1.5" stroke-dasharray="3 3" opacity="0.7"/>
                <line x1="182" y1="98" x2="182" y2="34" stroke="currentColor" stroke-width="1.5" stroke-dasharray="3 3" opacity="0.7"/>
                <line x1="250" y1="78" x2="250" y2="40" stroke="currentColor" stroke-width="1.5" stroke-dasharray="3 3" opacity="0.7"/>
                <circle cx="118" cy="30" r="3.5" fill="currentColor"/>
                <circle cx="182" cy="34" r="3.5" fill="currentColor"/>
                <circle cx="250" cy="40" r="3.5" fill="currentColor"/>
                <text x="118" y="156" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.8">{$review}</text>
                <text x="182" y="156" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.8">{$review}</text>
                <text x="250" y="156" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.8">{$review}</text>
                <text x="6" y="24" font-size="10" fill="currentColor" opacity="0.8" transform="rotate(-90 12 70)">{$memory}</text>
                <text x="300" y="156" text-anchor="end" font-size="10" fill="currentColor" opacity="0.8">{$time}</text>
            </svg>
            SVG;
    }

    /**
     * Inverted-U: a little pressure helps, too much blocks performance.
     */
    private static function stressCurveSvg(): string
    {
        $performance = __('Performance');
        $stress = __('Stress');
        $calm = __('calm');
        $peak = __('focused');
        $block = __('blocked');

        return <<<SVG
            <svg viewBox="0 0 320 170" class="h-auto w-full" role="img" fill="none" xmlns="http://www.w3.org/2000/svg">
                <line x1="34" y1="14" x2="34" y2="140" stroke="currentColor" stroke-width="1.5" opacity="0.5"/>
                <line x1="34" y1="140" x2="312" y2="140" stroke="currentColor" stroke-width="1.5" opacity="0.5"/>
                <path d="M40 128 Q150 -6 300 128" stroke="currentColor" stroke-width="2.5"/>
                <circle cx="170" cy="36" r="4" fill="currentColor"/>
                <text x="60" y="150" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.8">{$calm}</text>
                <text x="170" y="26" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.9">{$peak}</text>
                <text x="286" y="150" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.8">{$block}</text>
                <text x="6" y="24" font-size="10" fill="currentColor" opacity="0.8" transform="rotate(-90 12 78)">{$performance}</text>
                <text x="300" y="156" text-anchor="end" font-size="10" fill="currentColor" opacity="0.8">{$stress}</text>
            </svg>
            SVG;
    }

    /**
     * ABC scaffold: letters as fixed hooks, some filled, some still blank.
     */
    private static function abcListSvg(): string
    {
        $rows = [
            ['A', '________'],
            ['B', '________'],
            ['C', ''],
            ['D', '________'],
            ['E', ''],
            ['F', '________'],
        ];

        $items = '';
        $y = 26;
        foreach ($rows as [$letter, $line]) {
            $items .= "<text x=\"44\" y=\"{$y}\" font-size=\"13\" font-weight=\"bold\" fill=\"currentColor\">{$letter}</text>";
            if ($line !== '') {
                $yl = $y - 4;
                $items .= "<line x1=\"64\" y1=\"{$yl}\" x2=\"150\" y2=\"{$yl}\" stroke=\"currentColor\" stroke-width=\"2\" opacity=\"0.6\"/>";
            } else {
                $yl = $y - 4;
                $items .= "<line x1=\"64\" y1=\"{$yl}\" x2=\"150\" y2=\"{$yl}\" stroke=\"currentColor\" stroke-width=\"2\" stroke-dasharray=\"3 4\" opacity=\"0.35\"/>";
            }
            $y += 23;
        }

        $gap = __('gaps = next steps');

        return <<<SVG
            <svg viewBox="0 0 320 170" class="h-auto w-full" role="img" fill="none" xmlns="http://www.w3.org/2000/svg">
                <rect x="30" y="10" width="140" height="150" rx="10" stroke="currentColor" stroke-width="1.5" opacity="0.4"/>
                {$items}
                <line x1="200" y1="40" x2="214" y2="40" stroke="currentColor" stroke-width="2" stroke-dasharray="3 4" opacity="0.5"/>
                <text x="222" y="44" font-size="11" fill="currentColor" opacity="0.8">{$gap}</text>
            </svg>
            SVG;
    }

    /**
     * Knowledge islands linked by bridges to a new fact.
     */
    private static function knowledgeIslandsSvg(): string
    {
        $known = __('known');
        $new = __('new');

        return <<<SVG
            <svg viewBox="0 0 320 170" class="h-auto w-full" role="img" fill="none" xmlns="http://www.w3.org/2000/svg">
                <line x1="78" y1="56" x2="168" y2="92" stroke="currentColor" stroke-width="2" stroke-dasharray="4 4" opacity="0.7"/>
                <line x1="104" y1="118" x2="168" y2="92" stroke="currentColor" stroke-width="2" stroke-dasharray="4 4" opacity="0.7"/>
                <line x1="238" y1="60" x2="168" y2="92" stroke="currentColor" stroke-width="2" stroke-dasharray="4 4" opacity="0.7"/>
                <circle cx="72" cy="50" r="26" stroke="currentColor" stroke-width="2" opacity="0.6"/>
                <circle cx="96" cy="124" r="22" stroke="currentColor" stroke-width="2" opacity="0.6"/>
                <circle cx="246" cy="54" r="24" stroke="currentColor" stroke-width="2" opacity="0.6"/>
                <circle cx="176" cy="94" r="30" fill="currentColor" opacity="0.14"/>
                <circle cx="176" cy="94" r="30" stroke="currentColor" stroke-width="2.5"/>
                <text x="72" y="54" text-anchor="middle" font-size="11" fill="currentColor" opacity="0.85">{$known}</text>
                <text x="96" y="128" text-anchor="middle" font-size="11" fill="currentColor" opacity="0.85">{$known}</text>
                <text x="246" y="58" text-anchor="middle" font-size="11" fill="currentColor" opacity="0.85">{$known}</text>
                <text x="176" y="98" text-anchor="middle" font-size="12" font-weight="bold" fill="currentColor">{$new}</text>
            </svg>
            SVG;
    }

    /**
     * Focus works in short waves with breaks, not one long marathon.
     */
    private static function chunksSvg(): string
    {
        $focus = __('focus');
        $break = __('break');

        return <<<SVG
            <svg viewBox="0 0 320 170" class="h-auto w-full" role="img" fill="none" xmlns="http://www.w3.org/2000/svg">
                <line x1="20" y1="120" x2="308" y2="120" stroke="currentColor" stroke-width="1.5" opacity="0.5"/>
                <path d="M30 120 Q54 40 78 120" fill="currentColor" opacity="0.16"/>
                <path d="M30 120 Q54 40 78 120" stroke="currentColor" stroke-width="2.5"/>
                <path d="M118 120 Q142 40 166 120" fill="currentColor" opacity="0.16"/>
                <path d="M118 120 Q142 40 166 120" stroke="currentColor" stroke-width="2.5"/>
                <path d="M206 120 Q230 40 254 120" fill="currentColor" opacity="0.16"/>
                <path d="M206 120 Q230 40 254 120" stroke="currentColor" stroke-width="2.5"/>
                <line x1="78" y1="120" x2="118" y2="120" stroke="currentColor" stroke-width="2" stroke-dasharray="3 4" opacity="0.5"/>
                <line x1="166" y1="120" x2="206" y2="120" stroke="currentColor" stroke-width="2" stroke-dasharray="3 4" opacity="0.5"/>
                <text x="54" y="138" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.85">{$focus}</text>
                <text x="98" y="138" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.6">{$break}</text>
                <text x="142" y="138" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.85">{$focus}</text>
                <text x="186" y="138" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.6">{$break}</text>
                <text x="230" y="138" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.85">{$focus}</text>
            </svg>
            SVG;
    }

    /**
     * KaGa-style mind map: a centre with branching, drawn nodes.
     */
    private static function kagaSvg(): string
    {
        $topic = __('topic');

        return <<<SVG
            <svg viewBox="0 0 320 170" class="h-auto w-full" role="img" fill="none" xmlns="http://www.w3.org/2000/svg">
                <line x1="160" y1="85" x2="70" y2="38" stroke="currentColor" stroke-width="2" opacity="0.7"/>
                <line x1="160" y1="85" x2="250" y2="34" stroke="currentColor" stroke-width="2" opacity="0.7"/>
                <line x1="160" y1="85" x2="58" y2="130" stroke="currentColor" stroke-width="2" opacity="0.7"/>
                <line x1="160" y1="85" x2="258" y2="132" stroke="currentColor" stroke-width="2" opacity="0.7"/>
                <circle cx="70" cy="38" r="14" stroke="currentColor" stroke-width="2" opacity="0.7"/>
                <rect x="232" y="20" width="40" height="28" rx="7" stroke="currentColor" stroke-width="2" opacity="0.7"/>
                <path d="M44 130 l14 -10 l14 10 l-14 10 z" stroke="currentColor" stroke-width="2" opacity="0.7"/>
                <circle cx="258" cy="132" r="15" stroke="currentColor" stroke-width="2" opacity="0.7"/>
                <circle cx="160" cy="85" r="34" fill="currentColor" opacity="0.14"/>
                <circle cx="160" cy="85" r="34" stroke="currentColor" stroke-width="2.5"/>
                <text x="160" y="89" text-anchor="middle" font-size="12" font-weight="bold" fill="currentColor">{$topic}</text>
            </svg>
            SVG;
    }
}
