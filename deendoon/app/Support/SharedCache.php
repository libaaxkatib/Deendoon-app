<?php

namespace App\Support;

/**
 * Is the default cache shared between processes?
 *
 * The scheduler relies on it twice: `onOneServer()` locks and the heartbeat
 * the Web Panel reads are both written by the scheduler SERVICE and read by
 * another process (a second scheduler, or the web service). A per-container
 * store (`file`, `array`, `null`) silently breaks both: no cross-process lock
 * and a heartbeat nobody else can see. `database` (the default here) and
 * `redis` are shared; so are `memcached` and `dynamodb`.
 */
final class SharedCache
{
    private const SHARED_DRIVERS = ['database', 'redis', 'memcached', 'dynamodb'];

    public static function store(): string
    {
        return (string) config('cache.default');
    }

    public static function isShared(): bool
    {
        return in_array(config('cache.stores.'.self::store().'.driver'), self::SHARED_DRIVERS, true);
    }
}
