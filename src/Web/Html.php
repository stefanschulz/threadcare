<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Core\Version;

/** The frame of every page. Addresses are relative ("?page=..."), so that any directory and any server works. */
final class Html
{
    /** A placeholder until ThreadCare has a logo: a thread running round as an almost closed ring. */
    private const LOGO = '<svg class="logo" viewBox="0 0 24 24" aria-hidden="true"><rect width="24" height="24" rx="4" fill="#1b232c"/>'
        . '<circle cx="12" cy="12" r="6.5" fill="none" stroke="#e0a13d" stroke-width="2" stroke-dasharray="34 7"/></svg>';

    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param string|null $csrf  the token of a session, which can be ended
     * @param bool        $links whether the second factor is given, so that there is somewhere to go
     * @param string      $nav   the page to mark in the menu
     */
    public static function page(string $title, string $body, ?string $csrf = null, int $status = 200, bool $links = false, string $nav = ''): Response
    {
        $mark = '<a class="brand" href="./">' . self::LOGO . '<span>ThreadCare</span></a>';
        $main = '<main><h1>' . self::e($title) . '</h1>' . $body . '</main>';
        if ($csrf === null) {
            $frame = '<header class="bar">' . $mark . '</header>' . $main;
        } else {
            $menu = '';
            foreach ($links ? ['' => 'Sites', 'add' => 'Add a site', 'system' => 'System'] : [] as $page => $label) {
                $menu .= '<a href="' . ($page === '' ? './' : "?page=$page") . '"' . ($page === $nav ? ' aria-current="page"' : '') . ">$label</a>";
            }
            $frame = '<div class="app"><header class="side">' . $mark . '<span class="version">' . self::e(Version::CURRENT) . '</span>'
                . '<nav>' . $menu . '</nav><form method="post" action="?page=logout">' . self::token($csrf) . '<button class="link">Log out</button></form></header>'
                . $main . '</div>';
        }

        return Response::html(
            '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::e($title) . ' · ThreadCare</title><link rel="stylesheet" href="app.css"><script src="app.js" defer></script></head><body>' . $frame . '</body></html>',
            $status
        );
    }

    /** The parts of the page "System", one at a time. */
    public static function systemTabs(string $current): string
    {
        $tabs = '';
        foreach (['mail' => 'Mail', 'cron' => 'Cron'] as $part => $label) {
            $tabs .= '<a href="?page=system&amp;part=' . $part . '"' . ($part === $current ? ' aria-current="page"' : '') . ">$label</a>";
        }

        return '<div class="tabs">' . $tabs . '</div>';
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
