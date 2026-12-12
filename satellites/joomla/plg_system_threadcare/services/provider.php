<?php

\defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use ThreadCare\Joomla\Extension\ThreadCare;

require_once \dirname(__DIR__) . '/shared/load.php';

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(PluginInterface::class, function (Container $container) {
            // Joomla before 5.3 wants the dispatcher first; later versions still accept it
            $plugin = new ThreadCare($container->get(DispatcherInterface::class), (array) PluginHelper::getPlugin('system', 'threadcare'));
            $plugin->setApplication(Factory::getApplication());

            return $plugin;
        });
    }
};
