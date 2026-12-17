<?php

namespace ThreadCare\Joomla\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Uri\Uri;
use Joomla\Registry\Registry;
use ThreadCare\Protocol\Pairing;
use ThreadCare\Protocol\SecretFile;

/** Shows the pairing string in the settings of the plugin, to a Super User and to nobody else. */
final class PairingstringField extends FormField
{
    protected $type = 'Pairingstring';

    protected function getInput(): string
    {
        // the string is the key to the site's updates, and the group "Administrator" may open these settings
        $user = Factory::getApplication()->getIdentity();
        if ($user === null || !$user->authorise('core.admin')) {
            return '<p>' . Text::_('PLG_SYSTEM_THREADCARE_SUPER_USERS_ONLY') . '</p>';
        }

        require_once \dirname(__DIR__, 2) . '/shared/load.php';

        $plugin = PluginHelper::getPlugin('system', 'threadcare');
        if (!\is_object($plugin) || !(new Registry($plugin->params ?? ''))->get('pairing')) {
            return '<p>' . Text::_('PLG_SYSTEM_THREADCARE_SAVE_FIRST') . '</p>';
        }
        $secret = (new SecretFile(\dirname(__DIR__, 2) . '/data/secret.php'))->readOrCreate();
        $string = Pairing::encode(Uri::root() . 'index.php?threadcare=1', $secret);

        return '<textarea class="form-control" rows="4" readonly onclick="this.select()">' . htmlspecialchars($string, ENT_QUOTES, 'UTF-8')
            . '</textarea><p>' . Text::sprintf('PLG_SYSTEM_THREADCARE_FINGERPRINT', Pairing::fingerprint($secret)) . '</p>';
    }
}
