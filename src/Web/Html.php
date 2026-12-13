<?php

declare(strict_types=1);

namespace ThreadCare\Web;

/** The frame of every page. Addresses are relative ("?page=..."), so that any directory and any server works. */
final class Html
{
    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param string|null $csrf  the token of a session, which can be ended
     * @param bool        $links whether the second factor is given, so that there is somewhere to go
     */
    public static function page(string $title, string $body, ?string $csrf = null, int $status = 200, bool $links = false): Response
    {
        $nav = $csrf === null ? '' : '<nav>' . ($links ? '<a href="./">Sites</a><a href="?page=add">Add a site</a><a href="?page=mail">Mail</a>' : '')
            . '<form method="post" action="?page=logout">' . self::token($csrf) . '<button class="link">Log out</button></form></nav>';

        return Response::html(
            '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::e($title) . ' · ThreadCare</title><link rel="stylesheet" href="app.css"></head><body>'
            . '<header><a class="brand" href="./">ThreadCare</a>' . $nav . '</header>'
            . '<main><h1>' . self::e($title) . '</h1>' . $body . '</main></body></html>',
            $status
        );
    }

    public static function token(string $csrf): string
    {
        return '<input type="hidden" name="' . Csrf::FIELD . '" value="' . self::e($csrf) . '">';
    }

    /** @param string $kind "error", "warning" or "ok" */
    public static function notice(string $text, string $kind = 'error'): string
    {
        return $text === '' ? '' : '<p class="notice ' . $kind . '" role="alert">' . self::e($text) . '</p>';
    }

    public static function time(?int $time): string
    {
        return $time === null ? 'never' : gmdate('Y-m-d H:i', $time) . ' UTC';
    }
}
