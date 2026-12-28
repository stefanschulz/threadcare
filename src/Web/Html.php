<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Core\Version;
use ThreadCare\Release\Home;

/** The frame of every page. Addresses are relative ("?page=..."), so that any directory and any server works. */
final class Html
{
    /** The mark: the same as public/favicon.svg (see .design/README.md). */
    public const LOGO_MARK = '<rect width="24" height="24" rx="4" fill="#1b232c"/><circle cx="12" cy="12" r="9" fill="none" stroke="#e0a13d" stroke-width="1.4"/><circle cx="8.6" cy="8.6" r="1.8" fill="none" stroke="#e0a13d" stroke-width="0.9"/><circle cx="15.4" cy="8.6" r="1.8" fill="none" stroke="#e0a13d" stroke-width="0.9"/><circle cx="8.6" cy="15.4" r="1.8" fill="none" stroke="#e0a13d" stroke-width="0.9"/><circle cx="15.4" cy="15.4" r="1.8" fill="none" stroke="#e0a13d" stroke-width="0.9"/><path d="M8.6 15.4L15.4 8.6M15.4 15.4L8.6 8.6" fill="none" stroke="#e0a13d" stroke-width="1.15" stroke-linecap="round"/>';
    private const LOGO = '<svg class="logo" viewBox="0 0 24 24" aria-hidden="true">' . self::LOGO_MARK . '</svg>';

    /** Icons of the menu, from ThreadSafe. */
    private const ICONS = [
        'sites' => '<rect x="3.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.5"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.5"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.5"/>',
        'presence' => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c0-4 3-6 7-6s7 2 7 6"/>',
        'updates' => '<path d="M12 19V6M6.5 11.5L12 6l5.5 5.5M5 20h14"/>',
        'security' => '<path d="M12 3l7 3v5c0 4.6-3 8.3-7 10-4-1.7-7-5.4-7-10V6z"/><path d="M12 8v5M12 16v.5"/>',
        'schedule' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
        'system' => '<path d="M4 7h9M17 7h3M4 17h3M11 17h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/>',
        'logout' => '<path d="M9 4.5H6.5A1.5 1.5 0 0 0 5 6v12a1.5 1.5 0 0 0 1.5 1.5H9M14 8l4 4-4 4M18 12H9.5"/>',
        'fold' => '<path d="M14.5 6l-6 6 6 6"/>',
    ];

    /** Whether the menu is folded to its icons, as chosen; set by {@see App} for every request. */
    private static bool $folded = false;

    /** Takes the value of the cookie. */
    public static function menu(?string $cookie): void
    {
        self::$folded = $cookie === 'collapsed';
    }

    private static function icon(string $name): string
    {
        return '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true">' . self::ICONS[$name] . '</svg>';
    }

    /** The colour schemes of the switch, with the icons of ThreadSafe. */
    private const THEMES = [
        'auto' => ['Auto', '<rect x="3" y="4.5" width="18" height="12" rx="1.5"/><path d="M8.5 20h7M12 16.5V20"/>'],
        'light' => ['Light', '<circle cx="12" cy="12" r="4"/><path d="M12 3v2M12 19v2M3 12h2M19 12h2M5.6 5.6L7 7M17 17l1.4 1.4M5.6 18.4L7 17M17 7l1.4-1.4"/>'],
        'dark' => ['Dark', '<path d="M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5z"/>'],
    ];

    /** The chosen scheme of the request that is being answered; {@see App} sets it for every request. */
    private static string $theme = 'auto';

    /** Takes the value of the cookie; anything but "light" and "dark" (none, a forged one) is automatic. */
    public static function theme(?string $cookie): void
    {
        self::$theme = $cookie === 'light' || $cookie === 'dark' ? $cookie : 'auto';
    }

    private static function themeSwitch(string $csrf): string
    {
        $buttons = '';
        foreach (self::THEMES as $value => [$label, $icon]) {
            $buttons .= '<button name="theme" value="' . $value . '" aria-pressed="' . ($value === self::$theme ? 'true' : 'false') . '" title="' . $label . '" aria-label="' . $label . '">'
                . '<svg viewBox="0 0 24 24" aria-hidden="true">' . $icon . '</svg></button>';
        }

        return '<form method="post" action="?page=theme" class="theme" aria-label="Colour scheme">' . self::token($csrf) . $buttons . '</form>';
    }

    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param string|null $csrf  the token of a session, which can be ended
     * @param bool        $links whether the second factor is given, so that there is somewhere to go
     * @param string      $nav   the page to mark in the menu
     */
    public static function page(string $title, string $body, ?string $csrf = null, int $status = 200, bool $links = false, string $nav = '', string $action = '', int $refresh = 0): Response
    {
        $mark = '<a class="brand" href="./" title="ThreadCare">' . self::LOGO . '<span class="label">ThreadCare</span></a>';
        $heading = '<h1>' . self::e($title) . '</h1>';
        // what the whole page can do stands level with its title
        // without the menu (setup, log in, second factor) the page is one narrow column, so that its box stands in the middle
        $main = ($csrf === null ? '<main class="alone">' : '<main>') . ($action === '' ? $heading : '<div class="title">' . $heading . $action . '</div>') . $body . '</main>';
        if ($csrf === null) {
            $frame = '<header class="bar">' . $mark . '</header>' . $main;
        } else {
            $menu = '';
            foreach ($links ? ['' => ['Sites', 'sites'], 'pending' => ['Updates', 'updates'], 'schedule' => ['Schedule', 'schedule'], 'presence' => ['Presence', 'presence'], 'vulnerabilities' => ['Vulnerabilities', 'security'], 'system' => ['System', 'system']] : [] as $page => [$label, $icon]) {
                $menu .= '<a href="' . ($page === '' ? './' : "?page=$page") . '"' . ($page === $nav ? ' aria-current="page"' : '') . ' title="' . $label . '">' . self::icon($icon) . '<span class="label">' . $label . '</span></a>';
            }
            $frame = '<div class="app"><header class="side">' . $mark . '<span class="version">' . self::e(Version::CURRENT) . '</span>'
                . '<form method="post" action="?page=menu" class="fold">' . self::token($csrf) . '<button name="menu" value="' . (self::$folded ? 'open' : 'collapsed') . '" aria-expanded="'
                . (self::$folded ? 'false' : 'true') . '" title="' . (self::$folded ? 'Unfold the menu' : 'Fold the menu') . '">' . self::icon('fold') . '<span class="label">Fold the menu</span></button></form>'
                . '<nav>' . $menu . '</nav><div class="side-foot">' . self::themeSwitch($csrf) . '<form method="post" action="?page=logout">' . self::token($csrf)
                . '<button class="link" title="Log out">' . self::icon('logout') . '<span class="label">Log out</span></button></form></div></header>'
                . $main . '</div>';
        }

        return Response::html(
            '<!doctype html><html lang="en"' . (self::$theme === 'auto' ? '' : ' data-theme="' . self::$theme . '"') . (self::$folded ? ' data-nav="collapsed"' : '') . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' . ($refresh > 0 ? '<meta http-equiv="refresh" content="' . $refresh . '">' : '')
            . '<title>' . self::e($title) . ' · ThreadCare</title><link rel="icon" href="favicon.svg" type="image/svg+xml">' . self::preload() . '<link rel="stylesheet" href="' . self::asset('app.css') . '"><script src="' . self::asset('app.js') . '" defer></script></head><body>' . $frame . '</body></html>',
            $status
        );
    }

    /**
     * The fonts nearly every page uses, asked for before the styles name them. Without that, text stands in another
     * font for a moment and jumps, each time a page renews itself. The addresses are those of app.css.
     */
    private const array FONTS = ['sans-latin-400', 'sans-latin-600', 'sans-latin-700', 'mono-latin-400', 'mono-latin-500', 'mono-latin-600'];

    private static function preload(): string
    {
        return implode('', array_map(static fn (string $f): string => '<link rel="preload" href="fonts/ibm-plex-' . $f . '-normal.woff2?v=1" as="font" type="font/woff2" crossorigin>', self::FONTS));
    }

    /** The parts of the page "System", one at a time. */
    public static function systemTabs(string $current): string
    {
        $tabs = '';
        foreach (['mail' => 'Mail', 'backup' => 'Backup', 'automatic' => 'Automatic', 'cron' => 'Cron', 'security' => 'Sign-in', 'vulnerabilities' => 'Vulnerabilities', 'activity' => 'Activity', 'update' => 'Update'] as $part => $label) {
            $tabs .= '<a href="?page=system&amp;part=' . $part . '"' . ($part === $current ? ' aria-current="page"' : '') . ">$label</a>";
        }

        return '<div class="tabs">' . $tabs . '</div>';
    }

    /** The address of a file of public/, new with every change of it, so that no browser goes on with an old one. */
    private static function asset(string $file): string
    {
        // in a release the version says it; from a checkout the change of the file does
        return $file . '?v=' . (Home::isInstalled() ? Version::CURRENT : (string) (int) @filemtime(dirname(__DIR__, 2) . "/public/$file"));
    }

    /** A button with a pencil that opens the {@see editor()} of the same id. */
    public static function pen(string $id, string $label): string
    {
        return '<button type="button" class="pen" popovertarget="edit-' . $id . '" title="' . self::e($label) . '" aria-label="' . self::e($label) . '">'
            . '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<path d="M4 20l1-4L16 5l3 3L8 19z"/><path d="M14 7l3 3"/></svg></button>';
    }

    /** An overlay with a form of its own; the browser opens and closes it without any script. */
    public static function editor(string $id, string $title, string $action, string $fields, string $csrf): string
    {
        return '<div popover id="edit-' . $id . '" class="editor"><h2>' . self::e($title) . '</h2><form method="post" action="' . self::e($action) . '">'
            . self::token($csrf) . '<input type="hidden" name="part" value="' . $id . '">' . $fields
            . '<div class="row"><button>Save</button><button type="button" class="link" popovertarget="edit-' . $id . '" popovertargetaction="hide">Cancel</button></div></form></div>';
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
