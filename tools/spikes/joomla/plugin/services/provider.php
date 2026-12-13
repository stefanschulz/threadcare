<?php

\defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use ThreadCare\Spike\Joomla\Extension\Spike;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(PluginInterface::class, function (Container $container) {
            $plugin = new Spike($container->get(\Joomla\Event\DispatcherInterface::class), (array) PluginHelper::getPlugin('system', 'tcspike'));
            $plugin->setApplication(Factory::getApplication());

            return $plugin;
        });
    }
};
