<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\CustomContentEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * The "Sobre" block and the change log of the plugin (CHANGELOG.md) are drawn by Integration\MauticMaisaMirrorIntegration on the first tab of its
 * settings modal; core lets a plugin add no tab, so the two scripts of Resources/js move them into tabs of their own. The few rules for their
 * look are injected with the scripts, as classes of core and layout only, so both themes work.
 *
 * Injected through CoreEvents::VIEW_INJECT_CUSTOM_CONTENT on 'page.header.left'.
 */
class PluginSettingsTabsSubscriber implements EventSubscriberInterface
{
    private const SCRIPTS = [
        'plugin-about-tab.js'     => 'mauticMaisaMirrorAboutTabApi',
        'plugin-changelog-tab.js' => 'mauticMaisaMirrorChangelogTabApi',
        'contact-search-test.js'  => 'mauticMaisaMirrorContactSearchTestApi',
    ];

    public static function getSubscribedEvents(): array
    {
        return [
            CoreEvents::VIEW_INJECT_CUSTOM_CONTENT => 'injectViewCustomContent',
        ];
    }

    public function injectViewCustomContent(CustomContentEvent $customContentEvent): void
    {
        if ('page.header.left' !== $customContentEvent->getContext()) {
            return;
        }

        $scripts = '';
        foreach (self::SCRIPTS as $file => $api) {
            $script = file_get_contents(__DIR__.'/../Resources/js/'.$file);
            if (false === $script) {
                return;
            }
            $scripts .= $script.';'.$api.'.install(mQuery,Mautic);';
        }

        $customContentEvent->addContent(
            // the plugin's settings modal is core's 600px: widened to 780px, and only the modal that holds the About block
            '<style>.modal-dialog:has(.maisamirror-about-block){width:780px;max-width:95vw}'
            .'.maisamirror-about{padding:24px 16px}.maisamirror-about__icon{height:160px;margin:0 auto 16px}.maisamirror-about__title{margin:0 0 8px}.maisamirror-about__text{max-width:520px;margin:0 auto}'
            .'.maisamirror-changelog{max-height:60vh;overflow-y:auto}.maisamirror-changelog__day{margin-bottom:12px}'
            .'.maisamirror-changelog__day ul{margin:4px 0 0;padding-left:20px}'
            // Contact Search row: the idle badge is a bare question mark (no circle) that gets its circle on hover
            .'.maisamirror-test-row{display:flex;align-items:center}.maisamirror-test-row .btn{width:100%;height:33px;padding:0 8px;box-sizing:border-box;text-align:center;justify-content:center}.maisamirror-test-row .col-sm-1{display:flex;align-items:center;justify-content:flex-start}.maisamirror-test-badge[data-state=idle]:not(:hover){background-color:transparent;color:var(--badge-gray)}</style>'
            .'<script>'.$scripts.'</script>'
        );
    }
}
