<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Events\QueryExecuted;

/**
 * Answers the whole page asks for again and again (which household does this member belong to?) are
 * looked up once per request or job. Any write to the household tables drops them, so a change is
 * seen right away; long-running processes look again after a minute.
 */
class RequestMemo
{
    private const TABLES = '/household|paperless_instances/i';

    /**
     * @template T
     *
     * @param  Closure(): T  $look
     * @return T
     */
    public static function remember(string $key, Closure $look): mixed
    {
        if (! app()->bound('request-memo')) {
            app()->scoped('request-memo', fn () => new \ArrayObject(['at' => now()->getTimestamp()]));
        }

        $memo = app('request-memo');

        if (abs(now()->getTimestamp() - $memo['at']) > 60) {
            $memo->exchangeArray(['at' => now()->getTimestamp()]);
        }

        if (! $memo->offsetExists($key)) {
            $memo[$key] = $look();
        }

        return $memo[$key];
    }

    public static function forget(): void
    {
        if (app()->resolved('request-memo')) {
            app()->forgetInstance('request-memo');
        }
    }

    /**
     * Listens to every query: writes to the tables behind the answers forget them.
     */
    public static function watch(QueryExecuted $query): void
    {
        if (strncasecmp(ltrim($query->sql), 'select', 6) !== 0 && preg_match(self::TABLES, $query->sql) === 1) {
            self::forget();
        }
    }
}
