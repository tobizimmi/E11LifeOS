<?php

namespace App\Support\Calendar;

use App\Models\CalendarConnection;
use App\Models\CalendarExport;
use App\Models\Collection;
use App\Models\Item;
use App\Models\User;
use App\Support\CalendarEvents;
use App\Support\Security\Vault;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Http;

/**
 * Writes the member's own dates to their Google calendar and takes back what they change there.
 *
 * Only for sources the member switched on. Each entry has a fixed event id, so a repeated or
 * interrupted run never creates it twice. A task moved in Google moves in the app as well, unless it
 * was changed here in the meantime. An event deleted in Google stays away until its entry changes.
 * Events are marked private: others who may see the calendar only see "busy".
 */
class GoogleExport
{
    /** Sources that can be written; subscribed and Google's own events never go back. */
    public const SOURCES = [CalendarEvents::TASKS, CalendarEvents::DATES, CalendarEvents::LIFE, CalendarEvents::REAL_ESTATE, CalendarEvents::BUSINESS];

    /** Mark of our events in Google (private extended property). */
    public const MARK = 'e11';

    /** Days ahead that are written. */
    public const DAYS = 60;

    /** Writes per run, the rest follows with the next one. */
    private const MAX_WRITES = 80;

    private int $writes = 0;

    private function __construct(private readonly CalendarConnection $connection, private readonly string $token) {}

    /**
     * @param  list<array<string, mixed>>  $items  Events of Google from today on
     * @param  bool  $complete  false when Google had more than was read
     */
    public static function run(CalendarConnection $connection, string $token, array $items, bool $complete): void
    {
        $user = $connection->user;
        $household = $user?->currentHousehold();
        $exports = CalendarExport::where('calendar_connection_id', $connection->id)->get()->keyBy('event_id')->toBase();

        if (! $user || (! $household && $exports->isEmpty()) || ($exports->isEmpty() && $connection->exportSources() === [])) {
            return;
        }

        $export = new self($connection, $token);

        if ($household) {
            $export->takeBack($user, $household->id, collect($items), $exports, $complete);
        }

        $wanted = $household && $connection->exportSources() !== []
            ? Vault::unmasked(fn (): array => CalendarEvents::between($user, $household->id, today(), today()->addDays(self::DAYS), $connection->exportSources()))
            : [];
        $export->write($wanted, $exports->keyBy('key'));
    }

    /**
     * Removes everything written from today on, before the connection ends.
     */
    public static function clear(CalendarConnection $connection, string $token): void
    {
        $export = new self($connection, $token);
        $export->write([], CalendarExport::where('calendar_connection_id', $connection->id)->get()->keyBy('key')->toBase());
    }

    /**
     * What the member changed in Google.
     *
     * @param  BaseCollection<int, array<string, mixed>>  $items
     * @param  BaseCollection<string, CalendarExport>  $exports  by event id
     */
    private function takeBack(User $user, int $householdId, BaseCollection $items, BaseCollection $exports, bool $complete): void
    {
        $items = $items->filter(fn (array $item): bool => isset($item['extendedProperties']['private'][self::MARK]))->keyBy('id');
        $until = today()->addDays(self::DAYS);

        foreach ($exports as $id => $export) {
            $item = $items->get($id);

            if ($item === null) {
                if ($complete && ! $export->dismissed && $export->date->betweenIncluded(today(), $until)) {
                    $export->update(['dismissed' => true]);
                }

                continue;
            }

            $start = GoogleCalendar::startOf($item);

            if ($start === null || ($start['date'] === $export->date->toDateString() && $start['time'] === $export->time)) {
                continue;
            }

            $task = str_starts_with($export->key, 'task:') ? $this->task($user, $householdId, (int) substr($export->key, 5)) : null;

            if ($task && $task->dueDate() === $export->date->toDateString() && ($task->start_time ?: $task->due_time) === $export->time) {
                $this->move($task, $start['date'], $start['time']);
            }

            // Written again below when Google and the app still differ.
            $export->update(['date' => $start['date'], 'time' => $start['time'], 'hash' => '']);
        }
    }

    private function task(User $user, int $householdId, int $id): ?Item
    {
        return Item::query()->forHousehold($householdId)->visibleTo($user)
            ->where('collection_id', Collection::tasksFor($householdId)->id)->where('done', false)->find($id);
    }

    private function move(Item $task, string $date, ?string $time): void
    {
        $property = Collection::tasksFor((int) $task->household_id)->load('properties')->systemProperty('due');
        $task->setPropertyValue($property, $property->normalizeValue($date, []));

        if ($task->start_time && $time !== null) {
            $minutes = $task->end_time ? (int) Carbon::parse($task->start_time)->diffInMinutes(Carbon::parse($task->end_time)) : null;
            $end = $minutes !== null ? Carbon::parse($time)->addMinutes($minutes) : null;
            $task->start_time = $time;
            $task->end_time = $end !== null && $end->isSameDay(Carbon::parse($time)) ? $end->format('H:i') : null;
        } elseif ($time === null) {
            $task->fill(['start_time' => null, 'end_time' => null, 'due_time' => null]);
        } else {
            $task->due_time = $time;
        }

        $task->save();
    }

    /**
     * @param  list<array{date: string, end: ?string, time: ?string, source: string, title: string, url: string, task_id: ?int, overdue: bool}>  $wanted
     * @param  BaseCollection<string, CalendarExport>  $exports  by key
     */
    private function write(array $wanted, BaseCollection $exports): void
    {
        $keys = [];

        foreach ($wanted as $event) {
            $key = $event['task_id'] ? 'task:'.$event['task_id'] : $event['source'].':'.substr(hash('sha256', $event['date'].'|'.$event['title'].'|'.self::path($event['url'])), 0, 32);
            $keys[$key] = true;
            $payload = $this->payload($event, $key);
            $hash = hash('sha256', (string) json_encode($payload));
            $export = $exports->get($key);

            if ($export?->hash === $hash || $this->writes >= self::MAX_WRITES) {
                continue;
            }

            $id = $export->event_id ?? self::MARK.substr(hash_hmac('sha256', $this->connection->id.'|'.$key, (string) config('app.key')), 0, 40);
            $this->put($id, $payload, new: $export === null);
            CalendarExport::updateOrCreate(
                ['calendar_connection_id' => $this->connection->id, 'key' => $key],
                ['event_id' => $id, 'date' => $event['date'], 'time' => $event['time'], 'hash' => $hash, 'dismissed' => false],
            );
        }

        foreach ($exports as $key => $export) {
            if (isset($keys[$key]) || $this->writes >= self::MAX_WRITES) {
                continue;
            }

            // What is over stays in the calendar as a memory.
            if (! $export->dismissed && $export->date->gte(today())) {
                $this->delete($export->event_id);
            }

            $export->delete();
        }
    }

    /**
     * @param  array{date: string, end: ?string, time: ?string, title: string, url: string}  $event
     * @return array<string, mixed>
     */
    private function payload(array $event, string $key): array
    {
        $zone = (string) config('app.timezone');

        if ($event['time']) {
            $start = Carbon::parse($event['date'].' '.$event['time'], $zone);
            $end = $event['end'] ? Carbon::parse($event['date'].' '.$event['end'], $zone) : null;
            $end = $end?->gt($start) ? $end : $start->copy()->addMinutes(30);
            // "date" is emptied: an event that lasted all day before must not keep it.
            $times = ['start' => ['dateTime' => $start->toRfc3339String(), 'timeZone' => $zone, 'date' => null], 'end' => ['dateTime' => $end->toRfc3339String(), 'timeZone' => $zone, 'date' => null]];
        } else {
            $times = ['start' => ['date' => $event['date'], 'dateTime' => null], 'end' => ['date' => Carbon::parse($event['date'])->addDay()->toDateString(), 'dateTime' => null]];
        }

        return $times + [
            'summary' => mb_substr($event['title'], 0, 250),
            'description' => __('From :app', ['app' => config('app.name')]).': '.rtrim((string) config('app.url'), '/').self::path($event['url']),
            'status' => 'confirmed',
            'visibility' => 'private',
            'transparency' => $event['time'] ? 'opaque' : 'transparent',
            // The app reminds by itself.
            'reminders' => ['useDefault' => false, 'overrides' => []],
            'extendedProperties' => ['private' => [self::MARK => $key]],
        ];
    }

    /**
     * A link without the address of the server: the hourly run and a request may see it differently.
     */
    private static function path(string $url): string
    {
        $path = (string) preg_replace('#^https?://[^/]+#i', '', $url);
        $prefix = rtrim((string) parse_url((string) config('app.url'), PHP_URL_PATH), '/');

        return $prefix !== '' && str_starts_with($path, $prefix.'/') ? substr($path, strlen($prefix)) : $path;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function put(string $id, array $payload, bool $new): void
    {
        $this->writes++;

        if ($new) {
            $response = $this->http()->post($this->url(), ['id' => $id] + $payload);

            // 409: written before, only our note of it is missing.
            if ($response->status() !== 409) {
                $response->throw();

                return;
            }
        }

        $this->http()->patch($this->url($id), $payload)->throw();
    }

    private function delete(string $id): void
    {
        $this->writes++;
        $this->http()->delete($this->url($id))->throwUnless(fn (Response $response): bool => $response->successful() || in_array($response->status(), [404, 410], true));
    }

    private function http(): PendingRequest
    {
        return Http::withToken($this->token)->timeout(20);
    }

    private function url(string $id = ''): string
    {
        return GoogleCalendar::eventsUrl($this->connection).($id === '' ? '' : '/'.$id);
    }
}
