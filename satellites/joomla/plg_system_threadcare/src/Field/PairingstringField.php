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

        return $this->copyable($string) . '<p>' . Text::sprintf('PLG_SYSTEM_THREADCARE_FINGERPRINT', Pairing::fingerprint($secret)) . '</p>';
    }

    /** The pairing string as code, with a button that copies it. The colours suit a light and a dark backend. */
    private function copyable(string $text): string
    {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $copy = $e(Text::_('PLG_SYSTEM_THREADCARE_COPY'));

        return '<div style="display:flex;align-items:flex-start;gap:8px;padding:10px 10px 10px 12px;background:rgba(127,127,127,.08);border:1px solid rgba(127,127,127,.4);border-radius:4px">'
            . '<code id="threadcare-pairing" style="flex:1;min-width:0;padding:0;background:none;color:inherit;word-break:break-all;user-select:all">' . $e($text) . '</code>'
            . '<button type="button" id="threadcare-copy" class="btn btn-link p-0" title="' . $copy . '" aria-label="' . $copy . '"><span class="icon-copy" aria-hidden="true"></span></button></div>'
            . '<span id="threadcare-copied" role="status" class="visually-hidden" data-text="' . $e(Text::_('PLG_SYSTEM_THREADCARE_COPIED')) . '"></span>'
            // the clipboard API is there over https only; the older way does elsewhere
            . '<script>(function(){var b=document.getElementById("threadcare-copy"),s=document.getElementById("threadcare-pairing"),'
            . 'i=b.firstChild,r=document.getElementById("threadcare-copied"),done=function(){i.className="icon-check";r.textContent=r.getAttribute("data-text");'
            . 'setTimeout(function(){i.className="icon-copy";},2000);},'
            . 'old=function(){var a=document.createRange();a.selectNodeContents(s);var g=window.getSelection();g.removeAllRanges();g.addRange(a);'
            . 'if(document.execCommand("copy")){done();}};'
            . 'b.addEventListener("click",function(){if(navigator.clipboard){navigator.clipboard.writeText(s.textContent).then(done,old);}else{old();}});}());</script>';
    }
}
