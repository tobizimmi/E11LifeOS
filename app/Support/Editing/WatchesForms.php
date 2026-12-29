<?php

namespace App\Support\Editing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Livewire\ComponentHook;

/**
 * Notices in every Livewire page when a form is opened ("edit…") and saved ("save…"), so that
 * {@see OverwriteGuard} can compare. A form that is filled while the page is built calls
 * OverwriteGuard::opened($this->getId(), $record) in mount().
 */
class WatchesForms extends ComponentHook
{
    private const OPENS = '/^(edit|startEdit)/';

    private const SAVES = '/^(save|update(?!d))/';

    /** An action that loads more than this is no form. */
    private const MOST_RECORDS = 25;

    /**
     * @param  array<int, mixed>  $params
     */
    public function call(string $method, array $params = []): callable
    {
        $form = (string) $this->component->getId();
        OverwriteGuard::run($form, preg_match(self::SAVES, $method) === 1);

        if (preg_match(self::OPENS, $method) !== 1) {
            return fn () => OverwriteGuard::run(null);
        }

        $loaded = [];
        Event::listen('eloquent.retrieved: *', function (string $event, array $data) use (&$loaded): void {
            if (($data[0] ?? null) instanceof Model && count($loaded) <= self::MOST_RECORDS) {
                $loaded[] = $data[0];
            }
        });

        return function () use (&$loaded, $form): void {
            Event::forget('eloquent.retrieved: *');
            OverwriteGuard::run(null);

            foreach (count($loaded) <= self::MOST_RECORDS ? $loaded : [] as $record) {
                OverwriteGuard::opened($form, $record);
            }
        };
    }

    public function exception(\Throwable $exception, callable $stopPropagation): void
    {
        Event::forget('eloquent.retrieved: *');
        OverwriteGuard::run(null);

        if ($exception instanceof ChangedMeanwhile) {
            $this->component->dispatch('toast', message: $exception->getMessage(), stay: true);
            $stopPropagation();
        }
    }
}
