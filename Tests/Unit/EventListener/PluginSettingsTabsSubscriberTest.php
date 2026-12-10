<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\CustomContentEvent;
use MauticPlugin\MauticMaisaMirrorBundle\EventListener\PluginSettingsTabsSubscriber;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class PluginSettingsTabsSubscriberTest extends TestCase
{
    public function testSubscribesToCustomContentInjection(): void
    {
        $this->assertArrayHasKey(CoreEvents::VIEW_INJECT_CUSTOM_CONTENT, PluginSettingsTabsSubscriber::getSubscribedEvents());
    }

    public function testInjectsBothTabScriptsOnPageHeader(): void
    {
        $event = new CustomContentEvent('page.header', 'page.header.left');
        (new PluginSettingsTabsSubscriber())->injectViewCustomContent($event);
        $content = implode('', $event->getContent());

        $this->assertStringContainsString('mauticMaisaMirrorAboutTabApi.install(', $content);
        $this->assertStringContainsString('mauticMaisaMirrorChangelogTabApi.install(', $content);
    }

    public function testInjectsNothingInOtherContexts(): void
    {
        $event = new CustomContentEvent('page.header', 'page.header.right');
        (new PluginSettingsTabsSubscriber())->injectViewCustomContent($event);

        $this->assertSame([], $event->getContent());
    }
}
