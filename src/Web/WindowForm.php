<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Rules\Window;

/** The fields of a time window, and the window they were sent as. */
final class WindowForm
{
    private const DAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    public static function fields(Window $window): string
    {
        $days = '';
        foreach (self::DAYS as $n => $name) {
            $days .= '<label class="check"><input type="checkbox" name="d' . $n . '" value="1"' . (in_array($n, $window->days, true) ? ' checked' : '') . "> $name</label>";
        }

        return '<div class="days">' . $days . '</div>'
            . '<label>From <input type="time" name="from" value="' . Html::e($window->from) . '" required></label>'
            . '<label>To <input type="time" name="to" value="' . Html::e($window->to) . '" required></label>';
    }

    /** Null for what is not a window, or one without a day. */
    public static function read(Request $request): ?Window
    {
        $days = array_values(array_filter(array_keys(self::DAYS), static fn (int $n): bool => $request->post("d$n") === '1'));
        $window = Window::fromArray(['days' => $days, 'from' => $request->post('from'), 'to' => $request->post('to')]);

        return $window === null || $window->days === [] ? null : $window;
    }

    public static function describe(Window $window): string
    {
        $days = count($window->days) === 7 ? 'daily' : implode(', ', array_map(static fn (int $n): string => self::DAYS[$n] ?? '', $window->days));

        return "$days $window->from to $window->to";
    }
}
