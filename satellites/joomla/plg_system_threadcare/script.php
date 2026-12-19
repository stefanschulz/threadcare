<?php

/**
 * @package     ThreadCare connector
 * @copyright   Copyright (C) 2026 Stefan Schulz
 * @license     GPL-3.0-or-later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

// After the first installation: what is left to do, with the way to the settings of the plugin.
return new class () implements InstallerScriptInterface {
    public function install(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        $app = Factory::getApplication();
        if (($type !== 'install' && $type !== 'discover_install') || !$app instanceof CMSApplicationInterface || !$app->isClient('administrator')) {
            return true;
        }
        $app->getLanguage()->load('plg_system_threadcare', $adapter->getParent()->getPath('source'));

        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName('extension_id'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('threadcare'));
        $id = (int) $db->setQuery($query)->loadResult();
        if ($id > 0) {
            echo '<p>' . Text::_('PLG_SYSTEM_THREADCARE_INSTALLED') . '</p><p><a class="btn btn-primary" style="color:#fff;text-decoration:none" href="index.php?option=com_plugins&amp;task=plugin.edit&amp;extension_id='
                . $id . '">' . Text::_('PLG_SYSTEM_THREADCARE_SETUP') . '</a></p>';
        }

        return true;
    }
};
