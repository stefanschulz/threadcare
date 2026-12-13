<?php
// THROW-AWAY (spike 4). In a Joomla test site: php make.php <port>
// tcdlid uses Joomla's download key; tchook gets its key from an installer plugin of the vendor (tchookkey).
declare(strict_types=1);

$url = 'http://localhost:' . (int) $argv[1] . '/spike4/server.php';
$web = '/var/www/html/spike4';
@mkdir($web);
copy(__DIR__ . '/server.php', "$web/server.php");
@unlink("$web/requests.log");

$zip = static function (string $file, array $files): void {
    @unlink($file);
    $archive = new PharData($file);
    foreach ($files as $name => $content) {
        $archive->addFromString($name, $content);
    }
    unset($archive);
};

foreach (['tcdlid' => '<dlid prefix="dlid=" suffix=""/>', 'tchook' => ''] as $element => $dlid) {
    $manifest = static fn (string $v): string => '<?xml version="1.0" encoding="utf-8"?>'
        . "<extension type=\"plugin\" group=\"content\" method=\"upgrade\"><name>plg_content_$element</name><version>$v</version>"
        . "<files><filename plugin=\"$element\">$element.php</filename></files>$dlid"
        . "<updateservers><server type=\"extension\" name=\"$element\">$url?what=xml&amp;element=$element</server></updateservers></extension>";
    foreach (['1.0.0' => "/tmp/$element.zip", '1.1.0' => "$web/$element-1.1.0.zip"] as $version => $file) {
        $zip($file, ["$element.xml" => $manifest($version), "$element.php" => "<?php\n\\defined('_JEXEC') or die;\n"]);
    }
}

$zip('/tmp/tchookkey.zip', [
    'tchookkey.xml' => '<?xml version="1.0" encoding="utf-8"?><extension type="plugin" group="installer" method="upgrade">'
        . '<name>plg_installer_tchookkey</name><version>1.0.0</version><namespace path="src">ThreadCare\Spike\HookKey</namespace>'
        . '<files><folder plugin="tchookkey">services</folder><folder>src</folder></files></extension>',
    'services/provider.php' => <<<'PHP'
<?php
\defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use ThreadCare\Spike\HookKey\Extension\HookKey;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(PluginInterface::class, static function (Container $c) {
            $plugin = new HookKey($c->get(DispatcherInterface::class), (array) PluginHelper::getPlugin('installer', 'tchookkey'));
            $plugin->setApplication(\Joomla\CMS\Factory::getApplication());

            return $plugin;
        });
    }
};
PHP,
    'src/Extension/HookKey.php' => <<<'PHP'
<?php
namespace ThreadCare\Spike\HookKey\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\SubscriberInterface;

final class HookKey extends CMSPlugin implements SubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return ['onInstallerBeforePackageDownload' => 'addKey'];
    }

    public function addKey($event): void
    {
        $url = $event->getUrl();
        if (str_contains($url, 'element=tchook')) {
            $event->updateUrl($url . '&key=good');
        }
    }
}
PHP,
]);
