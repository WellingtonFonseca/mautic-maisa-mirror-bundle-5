<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Service;

use MauticPlugin\MauticMaisaMirrorBundle\EventListener\DialogHsmMessageSubscriber;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorHsmMessage;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use MauticPlugin\MauticMaisaMirrorBundle\Service\HsmMessageRenderer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\MessageBusInterface;

/** The Mirror keeps working when DialogHSM is not installed (no resolver in the container, no DialogHSM message ever handled). */
#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class OptionalPluginsAbsentTest extends TestCase
{
    public function testHsmTextFallsBackToTemplateNameWithoutDialogHsmResolver(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturn(false);
        $container->expects($this->never())->method('get');

        $text = (new HsmMessageRenderer($container))->render('key', 'https://x', 'welcome_tpl', ['language' => 'pt_BR', 'vars' => 'name', 'name' => 'Ana']);

        $this->assertSame('welcome_tpl', $text);
    }

    public function testWorkerHandlingOtherMessagesQueuesNothingWhenDialogHsmIsAbsent(): void
    {
        $client = $this->createMock(ContactSearchClient::class);
        $client->method('isPublished')->willReturn(true);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        $subscriber = new DialogHsmMessageSubscriber($client, $bus, new NullLogger());
        $subscriber->onHandled(new WorkerMessageHandledEvent(new Envelope(new \stdClass()), 'async'));
        $subscriber->onHandled(new WorkerMessageHandledEvent(new Envelope(new MirrorHsmMessage(1, null, 't', 'k', 'u', [])), 'async'));

        $this->addToAssertionCount(1);
    }
}
