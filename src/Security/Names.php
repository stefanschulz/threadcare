<?php

declare(strict_types=1);

namespace ThreadCare\Security;

use ThreadCare\Protocol\Component;

/**
 * Under which keys a record and an installed component are looked for; they concern each other if they share one. The rules
 * are what the spike of stage 8 showed to be needed (docs/PHASE8.md): each of them stands for wrong findings.
 */
final class Names
{
    /** @return list<string> */
    public static function ofEntry(Entry $entry, string $system): array
    {
        $keys = $entry->slug === null ? [] : ["slug:$entry->slug"];
        foreach ($entry->products as $product) {
            $keys[] = self::key($product['name']);
            // "Short - Long name" is one product in Joomla; in WordPress the second part is often the plugin an add-on extends
            if ($system === 'joomla') {
                array_push($keys, ...array_map(self::key(...), explode(' - ', $product['name'])));
                if (preg_match('/\((?:plg|com|mod|pkg)_(?:system_)?([a-z0-9_]+)\)/', $product['name'], $m) === 1) {
                    $keys[] = "element:$m[1]";
                }
                // "Long Product Name (LPN)": the manifest often has only the short form
                if (preg_match('/\((\p{Lu}[\p{Lu}\p{N}]{2,})\)/u', $product['name'], $m) === 1) {
                    $keys[] = self::key($m[1]);
                }
            }
        }

        return self::usable($keys);
    }

    /** @return list<string> */
    public static function ofComponent(Component $component, string $system): array
    {
        if ($component->kind === 'translation') {
            return [];
        }
        if ($component->kind === 'core') {
            return [$system === 'joomla' ? self::key('Joomla! CMS') : 'wordpress'];
        }
        $keys = [self::key($component->name)];
        if ($system === 'joomla') {
            [$type, , $element] = explode(':', $component->id) + [1 => '', 2 => ''];
            // a plugin's element is often the product it connects to, not the product it is
            if (in_array($type, ['component', 'package', 'library', 'module', 'template'], true)) {
                $keys[] = self::key($element);
            }
            $keys[] = "element:$element";
        } else {
            $keys[] = 'slug:' . preg_replace('/\.php$/', '', explode('/', $component->id)[0]);
        }

        return self::usable($keys);
    }

    /** A name without what differs between a manifest and a record. */
    public static function key(string $name): string
    {
        $name = mb_strtolower(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $name = (string) preg_replace('/\s+(extension|plugin|theme)?\s*for\s+(joomla|wordpress).*$|\s+(wordpress )?(plugin|theme)$/u', '', $name);
        $name = (string) preg_replace('/^(plg|com|mod|pkg|tpl|lib)_(system_|content_|user_|editors-xtd_|search_|task_)?|^(system|content|button|search|editor) - /u', '', $name);
        $name = (string) preg_replace('/\s+(extension|component|plugin|module|template|package|free|pro)$/u', '', $name);

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $name);
    }

    /**
     * Keys of one or two letters would match by chance.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    private static function usable(array $keys): array
    {
        return array_values(array_unique(array_filter($keys, static fn (string $key): bool => mb_strlen($key) > 2)));
    }
}
