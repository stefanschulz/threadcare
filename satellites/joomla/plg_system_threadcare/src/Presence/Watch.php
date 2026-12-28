<?php

namespace ThreadCare\Joomla\Presence;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseInterface;
use ThreadCare\Protocol\Presence;

/**
 * Who is at work on the site, from Joomla's own session table, as the dashboard reads it: people who may log in to the
 * backend or may create or edit content, seen within a quarter of an hour. The connector notes nothing itself.
 */
final class Watch
{
    private const WITHIN = 900;

    /** Null when Joomla keeps no session table to read: "nobody" would then be a guess. */
    public function presence(int $now): ?Presence
    {
        $config = Factory::getApplication();
        if ($config->get('session_handler') !== 'database' && !$config->get('session_metadata', true)) {
            return null;
        }
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $since = $now - self::WITHIN;
        $query = $db->getQuery(true)
            ->select([$db->quoteName('userid'), 'MAX(' . $db->quoteName('time') . ') AS ' . $db->quoteName('last')])
            ->from($db->quoteName('#__session'))
            ->where($db->quoteName('guest') . ' = 0')
            ->where($db->quoteName('userid') . ' > 0')
            ->where($db->quoteName('time') . ' >= ' . $since)
            ->group($db->quoteName('userid'));

        $users = Factory::getContainer()->get(UserFactoryInterface::class);
        $seen = [];
        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            if (self::counts($users->loadUserById((int) $row->userid))) {
                $seen[] = (int) $row->last;
            }
        }

        return new Presence(\count($seen), $seen === [] ? null : max($seen), self::WITHIN);
    }

    private static function counts(User $user): bool
    {
        if ($user->authorise('core.login.admin')) {
            return true;
        }
        foreach (['core.create', 'core.edit', 'core.edit.own'] as $action) {
            if ($user->authorise($action, 'com_content')) {
                return true;
            }
        }

        return false;
    }
}
