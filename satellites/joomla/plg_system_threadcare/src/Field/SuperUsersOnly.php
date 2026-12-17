<?php

namespace ThreadCare\Joomla\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

/**
 * A setting of the connector that only a Super User changes. Joomla lets the group "Administrator" edit plugins, but whoever
 * pairs this site or widens what ThreadCare may do decides about updates of the whole site, core included.
 *
 * The check sits in filter(), which Joomla calls on every save through the form, also while the plugin is disabled (an event of
 * the plugin would not run then): for anybody else the stored value is what gets saved.
 */
trait SuperUsersOnly
{
    public function filter($value, $group = null, ?Registry $input = null)
    {
        return self::isSuperUser() ? parent::filter($value, $group, $input) : $this->stored();
    }

    protected function getInput()
    {
        if (self::isSuperUser()) {
            return parent::getInput();
        }
        // the key must still be sent: Joomla drops a parameter that is missing from the form data
        return '<input type="hidden" name="' . htmlspecialchars($this->name, ENT_QUOTES, 'UTF-8') . '" value="'
            . htmlspecialchars((string) $this->stored(), ENT_QUOTES, 'UTF-8') . '">'
            . '<p>' . Text::_('PLG_SYSTEM_THREADCARE_SUPER_USERS_ONLY') . '</p>';
    }

    private static function isSuperUser(): bool
    {
        // without an asset: the group "Administrator" has core.admin on com_plugins
        $user = Factory::getApplication()->getIdentity();

        return $user !== null && $user->authorise('core.admin');
    }

    private function stored()
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . " = 'plugin'")
            ->where($db->quoteName('folder') . " = 'system'")
            ->where($db->quoteName('element') . " = 'threadcare'");
        $params = new Registry((string) $db->setQuery($query)->loadResult());

        return $params->get((string) $this->element['name'], (string) $this->element['default']);
    }
}
