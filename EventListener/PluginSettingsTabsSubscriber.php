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
        'plugin-log-tab.js'       => 'mauticMaisaMirrorLogTabApi',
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
            // Log tab: the date fields and the download buttons in one row
            .'.maisamirror-event-log-filter{align-items:flex-end;display:flex;flex-wrap:wrap;gap:12px}'
            // Contact Search row: a flex row, so the badge that opens on hover pushes the input (like the segment filters) instead of leaving the modal
            .'.maisamirror-test-row{display:flex;align-items:center;flex-wrap:nowrap}.maisamirror-test-row>div{float:none;width:auto;flex:0 0 auto}.maisamirror-test-row>div:first-child{flex:1 1 0;min-width:0}'
            .'.maisamirror-test-row>div:nth-child(2){width:16.66667%}.maisamirror-test-row .btn{width:100%;height:33px;padding:0;box-sizing:border-box;justify-content:center;line-height:normal}.maisamirror-test-alert{margin:8px 0 0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.maisamirror-test-row>div:last-child{display:flex;align-items:center}</style>'
            .'<script>'.$scripts.'</script>'
        );
    }
}
