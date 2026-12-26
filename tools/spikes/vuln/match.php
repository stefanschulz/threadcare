<?php

// THROW-AWAY (stage 8, package 1). Usage: match.php <entries directory> <readings directory>
// Matches what is installed, as ThreadCare last read it (data/readings/ of an instance), against the entries fetch.php
// kept. The output names extensions of real sites: it is for looking at, not for the repository.
declare(strict_types=1);

[, $entries, $readings] = $argv;

/** A name without what differs between a manifest and a record: prefixes, "extension for Joomla", punctuation. */
$key = static function (string $name): string {
    $name = mb_strtolower(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $name = preg_replace('/\s+(extension|plugin|theme)?\s*for\s+(joomla|wordpress).*$|\s+(wordpress )?(plugin|theme)$/u', '', $name);
    $name = preg_replace('/^(plg|com|mod|pkg|tpl|lib)_(system_|content_|user_|editors-xtd_|search_|task_)?|^(system|content|button|search|editor) - /u', '', (string) $name);
    $name = preg_replace('/\s+(extension|component|plugin|module|template|package|free|pro)$/u', '', (string) $name);

    return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', (string) $name);
};

/** Whether the version lies in the range, or null if the range cannot be read. */
$within = static function (string $version, string $range): ?bool {
    $v = '\d+(?:\.\d+)*[0-9a-z.\-]*?';
    $known = false;
    foreach (preg_split('/\s*[&,]\s*/', trim($range)) ?: [] as $part) {
        if (preg_match("/^($v)\s*[-–]\s*($v)$/iu", $part, $m) === 1) {
            $hit = version_compare($version, $m[1], '>=') && version_compare($version, $m[2], '<=');
        } elseif (preg_match("/^(?:($v|n\/a)\s*)?(≤|<=|<)\s*≤?\s*($v)$/iu", $part, $m) === 1) {
            $hit = version_compare($version, $m[3], $m[2] === '<' ? '<' : '<=');
        } elseif (preg_match("/^($v)$/iu", $part, $m) === 1) {
            $hit = version_compare($version, $m[1], '==');
        } else {
            continue;
        }
        if ($hit) {
            return true;
        }
        $known = true;
    }

    return $known ? false : null;
};

// records by the key of the product and, for WordPress, by the slug their references name
$records = ['joomla' => [], 'wordpress' => []];
foreach (['joomla' => ['Joomla'], 'wordpress' => ['Wordfence', 'Patchstack', 'WPScan']] as $system => $assigners) {
    foreach ($assigners as $assigner) {
        foreach (json_decode((string) @file_get_contents("$entries/$assigner.json"), true) ?: [] as $entry) {
            preg_match_all('#wordpress\.org/(?:plugins/)?browser/([a-z0-9-]+)|wordpress\.org/(?:plugins|themes)/([a-z0-9-]+)|/wordpress/(?:plugin|theme)/([a-z0-9-]+)#', (string) ($entry['references'] ?? ''), $found);
            $slugs = array_filter(array_merge($found[1], $found[2], $found[3]));
            $often = array_count_values($slugs);
            arsort($often);
            $slugs = array_slice(array_keys($often), 0, 1);
            foreach ($entry['enisaIdProduct'] ?? [] as $affected) {
                $name = (string) ($affected['product']['name'] ?? '');
                $theme = preg_match('#themes\.trac\.wordpress\.org|wordpress\.org/themes/|/wordpress/theme/#', (string) ($entry['references'] ?? '')) === 1 || preg_match('/\btheme$/i', $name) === 1;
                $record = ['id' => $entry['id'], 'product' => $name, 'range' => (string) ($affected['product_version'] ?? ''), 'theme' => $theme];
                foreach (array_unique(array_merge([$key($name)], $system === 'joomla' ? array_map($key, explode(' - ', $name)) : [], array_map(static fn (string $s): string => "slug:$s", $slugs), preg_match('/\((plg|com|mod|pkg)_(?:system_)?([a-z0-9_]+)\)/', $name, $t) === 1 ? ["element:$t[2]"] : [])) as $k) {
                    if (mb_strlen($k) > 2) {
                        $records[$system][$k][$entry['id'] . $record['range']] = $record;
                    }
                }
            }
        }
    }
}

$pairs = [];
$affected = [];
foreach (glob("$readings/*.json") ?: [] as $n => $file) {
    $inventory = json_decode((string) file_get_contents($file), true)['inventory'] ?? null;
    if (is_string($inventory)) {
        $inventory = json_decode($inventory, true);
    }
    if (!is_array($inventory)) {
        continue;
    }
    $system = (string) $inventory['system'];
    $matched = $hits = $count = 0;
    foreach ($inventory['components'] as $c) {
        if ($c['kind'] === 'translation') {
            continue;
        }
        $count++;
        $keys = [$key((string) $c['name'])];
        if ($c['kind'] === 'core') {
            $keys = [$system === 'joomla' ? $key('Joomla! CMS') : 'wordpress'];
        } elseif ($system === 'joomla') {
            [$type, , $element] = explode(':', (string) $c['id']) + [1 => '', 2 => ''];
            if (in_array($type, ['component', 'package', 'library', 'module', 'template'], true)) {
                $keys[] = $key($element);
            }
            $keys[] = "element:$element";
        } else {
            $keys[] = 'slug:' . explode('/', (string) $c['id'])[0];
        }
        $found = [];
        foreach (array_filter(array_unique($keys), static fn (string $k): bool => mb_strlen($k) > 2) as $k) {
            $found += $records[$system][$k] ?? [];
        }
        if ($found === []) {
            continue;
        }
        if ($system === 'wordpress' && $c['kind'] !== 'core') {
            $found = array_filter($found, static fn (array $r): bool => $r['theme'] === ($c['kind'] === 'theme'));
            if ($found === []) {
                continue;
            }
        }
        $matched++;
        foreach ($found as $record) {
            $pairs["$system: {$c['name']} [{$c['id']}]  <->  {$record['product']}"] = true;
            $in = $within((string) $c['installed'], $record['range']);
            if ($in !== false) {
                $hits++;
                $affected[] = 'site ' . ($n + 1) . ": {$c['name']} {$c['installed']}, {$record['id']}, affected {$record['range']}" . ($in === null ? ' (range not read)' : '');
            }
        }
    }
    echo 'site ', $n + 1, " ($system): $count components, $matched with a record, $hits findings for the installed version\n";
}
echo "\nMatched names (look for wrong ones):\n  ", implode("\n  ", array_keys($pairs)), "\n";
echo "\nFindings:\n  ", implode("\n  ", $affected), "\n";
