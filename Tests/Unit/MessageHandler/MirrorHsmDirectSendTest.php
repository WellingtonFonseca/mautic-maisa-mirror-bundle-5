<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectRepository;
use MauticPlugin\MauticMaisaMirrorBundle\EventListener\DialogHsmMessageSubscriber;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorHsmMessage;
use MauticPlugin\MauticMaisaMirrorBundle\MessageHandler\MirrorHsmMessageHandler;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use MauticPlugin\MauticMaisaMirrorBundle\Service\HsmMessageRenderer;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class MirrorHsmDirectSendTest extends TestCase
{
    /** @var list<object> */
    private array $dispatched = [];

    private function subscriber(bool $published = true): DialogHsmMessageSubscriber
    {
        $this->dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $m): Envelope {
            $this->dispatched[] = $m;

            return new Envelope($m);
        });
        $client = $this->createMock(ContactSearchClient::class);
        $client->method('isPublished')->willReturn($published);

        return new DialogHsmMessageSubscriber($client, $bus, new NullLogger());
    }

    /** @param array<string, mixed> $args */
    private function event(array $args, ?object $subject = null): GenericEvent
    {
        return new GenericEvent($subject, $args);
    }

    public function testSubscribesToTheDirectSendEventByName(): void
    {
        $this->assertSame('onDirectSend', DialogHsmMessageSubscriber::getSubscribedEvents()['mautic.n8ndispatch.on_provider_hsm_sent']);
    }

    public function testDirectSendQueuesMirrorMessageWithWamidNumberAndPayload(): void
    {
        $subject = new \stdClass();
        $subject->language  = 'pt_BR';
        $subject->variables = [1 => 'Ana', 2 => '10'];
        $this->subscriber()->onDirectSend($this->event(['contact_id' => 367, 'wamid' => 'wamid.D', 'template' => 'tpl', 'number_id' => 4], $subject));

        $this->assertCount(1, $this->dispatched);
        $m = $this->dispatched[0];
        $this->assertSame([367, 'tpl', 'wamid.D', 4, ''], [$m->leadId, $m->templateName, $m->wamid, $m->numberId, $m->apiKey]);
        $this->assertSame(['language' => 'pt_BR', 'vars' => '1,2', '1' => 'Ana', '2' => '10'], $m->payloadData);
    }

    public function testUnpublishedIntegrationQueuesNothing(): void
    {
        $this->subscriber(false)->onDirectSend($this->event(['contact_id' => 367, 'wamid' => 'w', 'template' => 't']));
        $this->assertCount(0, $this->dispatched);
    }

    public function testSendWithoutWamidOrWithBadContractQueuesNothing(): void
    {
        $s = $this->subscriber();
        $s->onDirectSend($this->event(['contact_id' => 367, 'wamid' => '', 'template' => 't']));
        $s->onDirectSend($this->event(['contact_id' => 0, 'wamid' => 'w', 'template' => 't']));
        $s->onDirectSend($this->event(['contact_id' => 367, 'wamid' => 'w']));
        $s->onDirectSend(new \stdClass());
        $this->assertCount(0, $this->dispatched);
    }

    public function testBusFailureNeverBreaksTheSend(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('down'));
        $client = $this->createMock(ContactSearchClient::class);
        $client->method('isPublished')->willReturn(true);
        (new DialogHsmMessageSubscriber($client, $bus, new NullLogger()))->onDirectSend($this->event(['contact_id' => 1, 'wamid' => 'w', 'template' => 't']));
        $this->addToAssertionCount(1);
    }

    private function log(string $wamid): object
    {
        return new class($wamid) {
            public function __construct(private string $w)
            {
            }

            public function getStatus(): string
            {
                return 'sent';
            }

            public function getWamid(): string
            {
                return $this->w;
            }

            public function getDateSent(): \DateTimeInterface
            {
                return new \DateTimeImmutable('2026-12-11T14:03:22.123Z');
            }
        };
    }

    /** @param array<string, mixed> $by */
    private function handler(?object $logByWamid, ?object $logByLead, bool $expectSend, ?callable $render = null): MirrorHsmMessageHandler
    {
        $repo = $this->createMock(ObjectRepository::class);
        $repo->method('find')->willReturn(null);
        $repo->method('findOneBy')->willReturnCallback(fn (array $c) => isset($c['wamid']) ? $logByWamid : $logByLead);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $sender = $this->createMock(MirrorEventSender::class);
        $sender->expects($expectSend ? $this->once() : $this->never())->method('send')
            ->with(367, 'wamid.D', 'txt', MirrorEventSender::CHANNEL_DIALOGHSM);
        $renderer = $this->createMock(HsmMessageRenderer::class);
        $renderer->method('render')->willReturn('txt');

        return new MirrorHsmMessageHandler($em, $sender, $renderer);
    }

    public function testDirectMessageIsFoundByWamid(): void
    {
        $h = $this->handler($this->log('wamid.D'), null, true);
        $h(new MirrorHsmMessage(367, null, 'tpl', '', '', [], 'wamid.D', null));
    }

    public function testUnknownWamidNeverFallsBackToNewestLogOfTheLead(): void
    {
        $h = $this->handler(null, $this->log('wamid.OTHER'), false);
        $h(new MirrorHsmMessage(367, null, 'tpl', '', '', [], 'wamid.D', null));
    }

    public function testWorkerMessageWithoutWamidStillFallsBackToLeadAndTemplate(): void
    {
        $h = $this->handler(null, $this->log('wamid.D'), true);
        $h(new MirrorHsmMessage(367, null, 'tpl', 'k', 'u', []));
    }
}
