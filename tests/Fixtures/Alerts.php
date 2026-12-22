<?php

namespace Iquesters\Notifications\Support;

/** Stands in for iquesters/notifications, which this module doesn't need: keeps what was raised. */
class Alerts
{
    /** @var array<int, array{key: string, title: string, details: array}> */
    public static array $raised = [];

    public static function raise(string $key, string $title, array $details = []): bool
    {
        self::$raised[] = compact('key', 'title', 'details');

        return true;
    }
}
