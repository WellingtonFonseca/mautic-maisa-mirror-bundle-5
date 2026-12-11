<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use MauticPlugin\MauticMaisaMirrorBundle\Controller\MirrorEventController;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEvent;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEventRepository;
use MauticPlugin\MauticMaisaMirrorBundle\Service\EmailMessageRenderer;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class MirrorEventControllerTest extends TestCase
{
    private function mail(string $channel, ?string $request, ?string $message = null): ?array
    {
        $event = (new MirrorEvent())->setChannel($channel)->setRequestBody($request)->setMessage($message);
        $m     = new \ReflectionMethod(MirrorEventController::class, 'emailSent');

        return $m->invoke(null, $event);
    }

    public function testWhatsappEventHasNoEmailPreview(): void
    {
        $this->assertNull($this->mail(MirrorEventSender::CHANNEL_DIALOGHSM, '{"email":{"subject":"S","body":"B"}}'));
    }

    public function testEmailEventShowsSubjectAndBodyFromStoredRequest(): void
    {
        $r = $this->mail(MirrorEventSender::CHANNEL_EMAIL, '{"email":{"subject":"Hello","body":"<p>Hi</p>"}}', 'msg');
        $this->assertSame(['subject' => 'Hello', 'body' => '<p>Hi</p>', 'truncated' => false], $r);
    }

    public function testEmailEventWithoutSubjectFallsBackToMessage(): void
    {
        $r = $this->mail(MirrorEventSender::CHANNEL_EMAIL, '{"email":{"body":"x"}}', 'Fallback subject');
        $this->assertSame('Fallback subject', $r['subject']);
    }

    public function testEmailEventWithBrokenRequestDoesNotCrash(): void
    {
        foreach ([null, 'not json', '[]', '{"email":"str"}'] as $req) {
            $r = $this->mail(MirrorEventSender::CHANNEL_EMAIL, $req, 'M');
            $this->assertSame(['subject' => 'M', 'body' => '', 'truncated' => false], $r);
        }
    }

    public function testBodyAtRendererLimitIsFlaggedTruncated(): void
    {
        $body = str_repeat('a', EmailMessageRenderer::BODY_MAX);
        $r    = $this->mail(MirrorEventSender::CHANNEL_EMAIL, json_encode(['email' => ['subject' => 'S', 'body' => $body]]));
        $this->assertTrue($r['truncated']);
    }

    public function testRepositoryChannelFilterAddsChannelCondition(): void
    {
        $em   = $this->createMock(EntityManagerInterface::class);
        $repo = new MirrorEventRepository($em, new ClassMetadata(MirrorEvent::class));
        $em->method('createQueryBuilder')->willReturnCallback(fn () => new QueryBuilder($em));
        $f = new \ReflectionMethod($repo, 'filtered');

        $with = $f->invoke($repo, ['channel' => MirrorEventSender::CHANNEL_EMAIL]);
        $this->assertStringContainsString('e.channel = :channel', (string) $with->getDQLPart('where'));
        $this->assertSame(MirrorEventSender::CHANNEL_EMAIL, $with->getParameter('channel')->getValue());

        $without = $f->invoke($repo, []);
        $this->assertNull($without->getDQLPart('where'));
    }
}
