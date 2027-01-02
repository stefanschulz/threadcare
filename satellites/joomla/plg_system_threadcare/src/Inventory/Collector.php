<?php

namespace ThreadCare\Joomla\Inventory;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Extension\ExtensionHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Language\LanguageFactoryInterface;
use Joomla\CMS\Object\CMSObject;
use Joomla\Component\Installer\Administrator\Helper\InstallerHelper;
use Joomla\Database\DatabaseInterface;
use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;

/** Reads what is installed and what Joomla's own update check offers (docs/PHASE0.md, spike 2). */
final class Collector
{
    private const VERSION = '0.6.1';
    /** Seconds for which the result of the last search for updates is good enough. */
    private const CACHE = 3600;

    /** @param string $allows what the administrator set ({@see \ThreadCare\Protocol\Allows}) */
    public function collect(string $allows): Inventory
    {
        $app = Factory::getApplication();
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $problems = [];
        $before = \count($app->getMessageQueue());
        $core = null;

        try {
            $this->model('com_installer')->findUpdates(0, self::CACHE);
            $update = $this->model('com_joomlaupdate');
            $update->refreshUpdates();
            $core = $update->getUpdateInformation()['latest'] ?? null;
        } catch (\Throwable $e) {
            $problems[] = $e->getMessage();
        }
        foreach (\array_slice($app->getMessageQueue(), $before) as $message) {
            $problems[] = strip_tags((string) $message['message']);
        }

        $offers = [];
        foreach ($db->setQuery('SELECT extension_id, version FROM #__updates WHERE extension_id <> 0')->loadObjectList() as $row) {
            $id = (int) $row->extension_id;
            if (!isset($offers[$id]) || version_compare($row->version, $offers[$id], '>')) {
                $offers[$id] = (string) $row->version;
            }
        }

        // a paid extension's download key is kept with its update site
        $keys = [];
        $query = 'SELECT x.extension_id, s.extra_query FROM #__update_sites_extensions x INNER JOIN #__update_sites s ON s.update_site_id = x.update_site_id';
        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            if ((string) $row->extra_query !== '') {
                $keys[(int) $row->extension_id] = (string) $row->extra_query;
            }
        }

        $components = [new Component('core', 'joomla', 'Joomla', JVERSION, $core, true)];
        // English whatever the site speaks: the same names everywhere, and those of the vulnerability records
        $language = Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage('en-GB', false);
        $query = 'SELECT extension_id, package_id, name, type, element, folder, client_id, enabled, manifest_cache FROM #__extensions';
        // what comes with Joomla is updated with the core
        $rows = array_filter($db->setQuery($query)->loadObjectList(), static function (object $row): bool {
            return !ExtensionHelper::checkIfCoreExtension($row->type, $row->element, (int) $row->client_id, $row->folder);
        });
        // the packages that are reported, by their number: what came with one of them names it
        $packages = [];
        foreach ($rows as $row) {
            if ($row->type === 'package') {
                $packages[(int) $row->extension_id] = $this->id($row);
            }
        }
        foreach ($rows as $row) {
            $manifest = json_decode((string) $row->manifest_cache);
            $components[] = new Component(
                $row->type === 'template' ? 'theme' : 'extension',
                $this->id($row),
                mb_substr($this->name($language, $row, (string) ($manifest->name ?? $row->name)), 0, 200),
                mb_substr((string) ($manifest->version ?? ''), 0, 100),
                $offers[(int) $row->extension_id] ?? null,
                (bool) $row->enabled,
                !isset($offers[(int) $row->extension_id]) || $this->obtainable($row, $keys[(int) $row->extension_id] ?? ''),
                $packages[(int) $row->package_id] ?? null
            );
        }

        $checked = (int) $db->setQuery('SELECT MIN(last_check_timestamp) FROM #__update_sites WHERE enabled = 1')->loadResult();

        return new Inventory(
            self::VERSION,
            'joomla',
            JVERSION,
            PHP_VERSION,
            $this->bytes((string) \ini_get('memory_limit')),
            (int) \ini_get('max_execution_time'),
            $components,
            $checked > 0 ? $checked : null,
            array_values(array_unique($problems)),
            null,
            \in_array($allows, Allows::ALL, true) ? $allows : Allows::REPORT,
            // Joomla 5.4 and later can update the core by itself
            version_compare(JVERSION, '5.4', '>=') && (bool) ComponentHelper::getParams('com_joomlaupdate')->get('autoupdate')
        );
    }

    private function id(object $row): string
    {
        return implode(':', [$row->type, $row->folder, $row->element, $row->client_id]);
    }

    /**
     * A manifest may name its extension by a key of its language file (PLG_SYSTEM_X). The words for it are looked up
     * where Joomla's extension manager looks; a name that is no key stays as it is.
     */
    private function name(Language $language, object $row, string $name): string
    {
        $base = (int) $row->client_id === 1 ? JPATH_ADMINISTRATOR : JPATH_SITE;
        $element = (string) $row->element;
        [$extension, $path] = [
            'component' => [$element, JPATH_ADMINISTRATOR . '/components/' . $element],
            'plugin' => ['plg_' . $row->folder . '_' . $element, JPATH_PLUGINS . '/' . $row->folder . '/' . $element],
            'module' => [$element, $base . '/modules/' . $element],
            'template' => ['tpl_' . $element, $base . '/templates/' . $element],
            'library' => ['lib_' . $element, JPATH_SITE . '/libraries/' . $element],
        ][$row->type] ?? [$element, JPATH_SITE];
        $language->load($extension . '.sys', JPATH_ADMINISTRATOR) || $language->load($extension . '.sys', $path);

        return $language->_($name);
    }

    /** The rule of Joomla's own update list: an extension that takes a download key and has none cannot be fetched. */
    private function obtainable(object $extension, string $extraQuery): bool
    {
        $extension->extra_query = $extraQuery;
        // Joomla 5 asks for a CMSObject here, Joomla 6 for a stdClass; a CMSObject is both
        $key = InstallerHelper::getDownloadKey(class_exists(CMSObject::class) ? new CMSObject($extension) : $extension);

        return !$key['supported'] || $key['valid'];
    }

    private function model(string $component): object
    {
        return Factory::getApplication()->bootComponent($component)->getMVCFactory()
            ->createModel('Update', 'Administrator', ['ignore_request' => true]);
    }

    private function bytes(string $limit): int
    {
        $number = (int) $limit;
        $unit = strtoupper(substr(trim($limit), -1));

        return $number < 0 ? -1 : $number * (['K' => 1024, 'M' => 1048576, 'G' => 1073741824][$unit] ?? 1);
    }
}
