<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectRepository;
use MauticPlugin\MauticMaisaMirrorBundle\Message\MirrorHsmMessage;
use MauticPlugin\MauticMaisaMirrorBundle\MessageHandler\MirrorHsmMessageHandler;
use MauticPlugin\MauticMaisaMirrorBundle\Service\HsmMessageRenderer;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class MirrorHsmMessageHandlerTest extends TestCase
{
    private function handle(?object $log, int|string|null $queueLogId, bool $expectSend, ?string $expectFind = null): void
    {
        $repo = $this->createMock(ObjectRepository::class);
        $repo->method('find')->willReturn($log);
        $repo->method('findOneBy')->willReturn($log);
        if ('find' === $expectFind) {
            $repo->expects($this->once())->method('find');
        }
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        $sender = $this->createMock(MirrorEventSender::class);
        $sender->expects($expectSend ? $this->once() : $this->never())->method('send')
            ->with(367, 'wamid.1', 'rendered text', MirrorEventSender::CHANNEL_DIALOGHSM, null, $this->callback(fn ($d) => $d instanceof \DateTimeInterface && '2026-12-11T14:03:22.123Z' === MirrorEventSender::isoUtc($d)));
        $renderer = $this->createMock(HsmMessageRenderer::class);
        $renderer->method('render')->willReturn('rendered text');

        (new MirrorHsmMessageHandler($em, $sender, $renderer))(new MirrorHsmMessage(367, $queueLogId, 'tpl', 'k', 'u', []));
    }

    private function log(string $status, string $wamid = 'wamid.1'): object
    {
        return new class($status, $wamid) {
            public function __construct(private string $s, private string $w)
            {
            }

            public function getStatus(): string
            {
                return $this->s;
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

    #[DataProvider('sentStatuses')]
    public function testAcceptedStatusesAreMirroredWithRenderedText(string $status): void
    {
        $this->handle($this->log($status), 5, true, 'find');
    }

    public static function sentStatuses(): array
    {
        return [['sent'], ['delivered'], ['read']];
    }

    #[DataProvider('skippedStatuses')]
    public function testNotSentStatusesOrMissingWamidAreSkipped(string $status, string $wamid): void
    {
        $this->handle($this->log($status, $wamid), 5, false);
    }

    public static function skippedStatuses(): array
    {
        return [['failed', 'wamid.1'], ['dlq', 'wamid.1'], ['invalid', 'wamid.1'], ['queued', 'wamid.1'], ['sent', '']];
    }

    public function testMissingLogRowDoesNothing(): void
    {
        $this->handle(null, 5, false);
    }

    public function testUuidQueueLogIdFallsBackToLookupByLeadAndTemplate(): void
    {
        $this->handle($this->log('sent'), '3f2b8a1e-0000-4000-8000-000000000001', true);
    }
}
