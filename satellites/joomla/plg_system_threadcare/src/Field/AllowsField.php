<?php

namespace ThreadCare\Joomla\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Form\Field\ListField;

/** What ThreadCare may do on this site. */
final class AllowsField extends ListField
{
    use SuperUsersOnly;

    protected $type = 'Allows';
}
