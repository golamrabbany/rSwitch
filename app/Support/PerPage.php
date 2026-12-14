<?php

namespace App\Support;

/**
 * Rows per page for web lists: ?per_page=N when N is one of the allowed sizes,
 * otherwise the page's own default. Used with <x-list-bar>'s "N per page".
 */
class PerPage
{
    public const OPTIONS = [10, 20, 25, 50, 100, 200];

    public static function resolve(int $default): int
    {
        $n = (int) request()->query('per_page', 0);

        return in_array($n, self::OPTIONS, true) ? $n : $default;
    }
}
