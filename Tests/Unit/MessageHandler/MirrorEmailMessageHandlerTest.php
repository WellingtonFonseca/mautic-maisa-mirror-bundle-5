<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectRepository;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorEmailMessage;
use MauticPlugin\MauticMaisaMirrorBundle\MessageHandler\MirrorEmailMessageHandler;
use MauticPlugin\MauticMaisaMirrorBundle\Service\EmailMessageRenderer;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class MirrorEmailMessageHandlerTest extends TestCase
{
    private function handle(?Stat $stat, bool $expectSend): MirrorEmailMessageHandler
    {
        $repo = $this->createMock(ObjectRepository::class);
        $repo->method('find')->willReturn($stat);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        $sender = $this->createMock(MirrorEventSender::class);
        $renderer = $this->createMock(EmailMessageRenderer::class);
        if ($expectSend) {
            $renderer->method('render')->willReturn(['subject' => 'Subj', 'email' => 'a@b.com']);
            $sender->expects($this->once())->method('send')
                ->with(367, 'email:HASH', 'Subj', MirrorEventSender::CHANNEL_EMAIL, ['subject' => 'Subj', 'email' => 'a@b.com']);
        } else {
            $sender->expects($this->never())->method('send');
        }

        $h = new MirrorEmailMessageHandler($em, $sender, $renderer);
        $h(new MirrorEmailMessage(1));

        return $h;
    }

    private function stat(bool $failed = false, bool $lead = true, string $hash = 'HASH'): Stat
    {
        $stat = new Stat();
        if ($lead) {
            $l = new Lead();
            (new \ReflectionProperty(Lead::class, 'id'))->setValue($l, 367);
            $stat->setLead($l);
        }
        $stat->setTrackingHash($hash);
        $stat->setIsFailed($failed);

        return $stat;
    }

    public function testDeliveredStatIsSentAsEmailEventWithTrackingHashMessageId(): void
    {
        $this->handle($this->stat(), true);
    }

    public function testDeletedStatIsSkipped(): void
    {
        $this->handle(null, false);
    }

    public function testFailedStatIsSkipped(): void
    {
        $this->handle($this->stat(failed: true), false);
    }

    public function testStatWithoutLeadIsSkipped(): void
    {
        $this->handle($this->stat(lead: false), false);
    }

    public function testStatWithoutTrackingHashIsSkipped(): void
    {
        $this->handle($this->stat(hash: ''), false);
    }

    public function testN8nDispatchStatQueuedBeforeTheSkipIsDropped(): void
    {
        $stat = $this->stat();
        $stat->setSource('n8n-dispatch');
        $this->handle($stat, false);
    }
}
