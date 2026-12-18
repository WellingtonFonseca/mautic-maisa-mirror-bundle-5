<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Service\Log;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticMaisaMirrorBundle\Controller\EventLogController;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntry;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntryRepository;
use MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[Group('area:plugin-settings')]
#[Group('risk:DADOS')]
#[Group('risk:FLUXO')]
class EventLogTest extends TestCase
{
    private function logWith(EventLogEntryRepository $repo, ?LoggerInterface $logger = null): EventLog
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        return new EventLog($em, $logger ?? $this->createMock(LoggerInterface::class));
    }

    public function testMirrorAnswerIsStoredWholeButWithPersonalDataAndSecretsMasked(): void
    {
        // Arrange
        $answer = '{"id":"abc-123","status":"error","email":"ana@example.com","phone":"5511987654321","name":"Ana Souza","access_token":"s3cr3t","callback":"https://mirror.example.com/x?k=1"}';
        $saved  = null;
        $repo   = $this->createMock(EventLogEntryRepository::class);
        $repo->method('record')->willReturnCallback(function ($now, $src, $step, $level, $c, $m, $msg, $response) use (&$saved): void {
            $saved = $response;
        });

        // Act
        $this->logWith($repo)->error('mirror', 'sent', 1, 'm1', 'failed', $answer);

        // Assert
        $this->assertStringContainsString('abc-123', $saved);
        $this->assertStringContainsString('"status":"error"', $saved);
        foreach (['ana@example.com', '5511987654321', 'Ana Souza', 's3cr3t', 'mirror.example.com'] as $leak) {
            $this->assertStringNotContainsString($leak, $saved);
        }
    }

    public function testMessageHasUrlEmailPhoneAndBearerMasked(): void
    {
        // Arrange
        $text = 'POST https://x.io/a?b=1 for bob@mail.com tel +55 11 98765-4321 Authorization: Bearer abc.def-123';

        // Act
        $masked = EventLog::mask($text);

        // Assert
        $this->assertSame('POST [url] for [email] tel [phone] Authorization: Bearer [token]', $masked);
    }

    public function testFailureToWriteTheLogIsSwallowedAndLoggedSoTheSendGoesOn(): void
    {
        // Arrange
        $repo = $this->createMock(EventLogEntryRepository::class);
        $repo->method('record')->willThrowException(new \RuntimeException('db gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('db gone'));

        // Act
        $this->logWith($repo, $logger)->info('mirror', 'step');

        // Assert
        $this->addToAssertionCount(1);
    }

    public function testNoteWithoutALogDoesNothingAndWithALogUsesTheRightLevel(): void
    {
        // Arrange
        $levels = [];
        $repo   = $this->createMock(EventLogEntryRepository::class);
        $repo->method('record')->willReturnCallback(function ($now, $src, $step, $level) use (&$levels): void {
            $levels[] = $level;
        });
        $log = $this->logWith($repo);

        // Act
        EventLog::note(null, 'a', 'b');
        EventLog::note($log, 'a', 'b');
        EventLog::note($log, 'a', 'b', null, null, null, true);

        // Assert
        $this->assertSame([EventLogEntry::LEVEL_INFO, EventLogEntry::LEVEL_ERROR], $levels);
    }

    public function testExportCellStartingWithFormulaCharIsNeutralised(): void
    {
        // Arrange / Act
        $cells = array_map([EventLogController::class, 'safeCell'], ['=1+1', '+cmd', '-2', '@SUM(A1)', 'ok', null]);

        // Assert
        $this->assertSame(["'=1+1", "'+cmd", "'-2", "'@SUM(A1)", 'ok', ''], $cells);
    }
}
