<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use MauticPlugin\MauticMaisaMirrorBundle\Controller\MirrorEventController;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEvent;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEventRepository;
use MauticPlugin\MauticMaisaMirrorBundle\MessageHandler\MirrorSmsMessageHandler;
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

    private function sms(string $channel, ?int $sendId, ?string $message, mixed $dbResult, bool $dbThrows = false): ?array
    {
        $conn = $this->createMock(Connection::class);
        if ($dbThrows) {
            $conn->method('fetchOne')->willThrowException(new \RuntimeException('no table'));
        } else {
            $conn->method('fetchOne')->willReturn($dbResult);
        }
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($conn);
        $event = (new MirrorEvent())->setChannel($channel)->setSmsSendId($sendId)->setMessage($message);
        $m     = new \ReflectionMethod(MirrorEventController::class, 'smsSent');

        return $m->invoke((new \ReflectionClass(MirrorEventController::class))->newInstanceWithoutConstructor(), $em, $event);
    }

    public function testNonSmsEventHasNoSmsDetails(): void
    {
        $this->assertNull($this->sms(MirrorEventSender::CHANNEL_EMAIL, 5, 'x', 'ID'));
        $this->assertNull($this->sms(MirrorEventSender::CHANNEL_DIALOGHSM, 5, 'x', 'ID'));
    }

    public function testSmsEventShowsInfobipMessageId(): void
    {
        $this->assertSame(['messageId' => 'MSG-1', 'test' => false], $this->sms(MirrorEventSender::CHANNEL_SMS, 5, 'hello', 'MSG-1'));
    }

    public function testSmsTestSendIsMarkedByPrefixOnly(): void
    {
        $this->assertTrue($this->sms(MirrorEventSender::CHANNEL_SMS, 5, MirrorSmsMessageHandler::TEST_PREFIX.'hello', 'M')['test']);
        $this->assertFalse($this->sms(MirrorEventSender::CHANNEL_SMS, 5, 'hello [TESTE] ', 'M')['test']);
    }

    public function testSmsWithoutSendRowOrInfobipPluginDoesNotCrash(): void
    {
        $this->assertSame(['messageId' => null, 'test' => false], $this->sms(MirrorEventSender::CHANNEL_SMS, null, 'x', 'IGNORED'));
        $this->assertSame(['messageId' => null, 'test' => false], $this->sms(MirrorEventSender::CHANNEL_SMS, 5, 'x', false));
        $this->assertSame(['messageId' => null, 'test' => false], $this->sms(MirrorEventSender::CHANNEL_SMS, 5, 'x', null, true));
    }
}
