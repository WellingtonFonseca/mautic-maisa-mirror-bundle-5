<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Integration;

use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Integration\AbstractIntegration;
use MauticPlugin\MauticMaisaMirrorBundle\Service\Changelog;

/**
 * Gives the plugin its tile on Settings > Plugins. The plugin has no keys and no features yet, so a new integration is born on, and
 * its tile is colored. Its settings modal exists to show the "Sobre" tab and the change log (CHANGELOG.md). The tile's icon is Assets/img/mauticmaisamirror.png (core looks for <integration name in lower case>.png, not for
 * icon.png; icon.png is the same file, for the plugin's own page).
 */
/**
 * Core names an integration after its file (<Name>Integration.php), and finds it by that name: file, NAME and service id must agree.
 */
class MauticMaisaMirrorIntegration extends AbstractIntegration
{
    public const NAME = 'MauticMaisaMirror';

    public const DOCS_URL = 'https://wellingtonfonseca.github.io/mautic-maisa-mirror-bundle-5/';

    public const ICON = 'plugins/MauticMaisaMirrorBundle/Assets/img/mauticmaisamirror.png';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getDisplayName(): string
    {
        return '+A Mirror';
    }

    /**
     * Core builds the row of a new integration (no id yet) and hands it here before saving it, unpublished. It is published here.
     */
    public function setIntegrationSettings(Integration $settings): void
    {
        if (null === $settings->getId()) {
            $settings->setIsPublished(true);
        }

        parent::setIntegrationSettings($settings);
    }

    public function getAuthenticationType(): string
    {
        return 'none';
    }

    /**
     * The About block and the change log under the fields of the first tab (core draws the 'custom' note there); the scripts of
     * EventListener/PluginSettingsTabsSubscriber.php move them into tabs of their own. Core asks for the other sections too, and wants
     * its own [text, type] pair for them.
     *
     * @return array<int|string, mixed>
     */
    public function getFormNotes($section)
    {
        if ('custom' !== $section) {
            return parent::getFormNotes($section);
        }

        return [
            'custom'     => true,
            'template'   => '@MauticMaisaMirror/Integration/_settings_tabs.html.twig',
            'parameters' => ['days' => Changelog::days(), 'icon' => self::ICON, 'version' => self::version(), 'docsUrl' => self::DOCS_URL],
        ];
    }

    /**
     * The installed version, read from Config/config.php so it is never repeated here.
     */
    private static function version(): string
    {
        $config = require __DIR__.'/../Config/config.php';

        return (string) ($config['version'] ?? '');
    }
}
