<?php

namespace ThreadCare\Joomla\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Form\Field\RadioField;

/** The switch for pairing. */
final class PairingField extends RadioField
{
    use SuperUsersOnly;

    protected $type = 'Pairing';
}
