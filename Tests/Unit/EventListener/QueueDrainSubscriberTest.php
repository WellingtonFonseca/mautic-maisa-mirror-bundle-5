<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\EventListener;

use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\MauticMaisaMirrorBundle\EventListener\QueueDrainSubscriber;
use MauticPlugin\MauticMaisaMirrorBundle\Integration\MauticMaisaMirrorIntegration;
use MauticPlugin\MauticMaisaMirrorBundle\Service\QueueDrainLock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class QueueDrainSubscriberTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/queue-drain-subscriber-test';
        @mkdir($this->dir.'/bin', 0777, true);
        @unlink($this->dir.'/started');
        // Fake console: proves the drain command was started detached, with its name as argument.
        file_put_contents($this->dir.'/bin/console', '<?php file_put_contents(__DIR__."/../started", $argv[1]);');
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/started');
        @unlink($this->dir.'/bin/console');
    }

    private function subscriber(?bool $published, bool $held = false, ?LoggerInterface $logger = null, bool $throws = false): QueueDrainSubscriber
    {
        $lock = $this->createMock(QueueDrainLock::class);
        $lock->method('isHeld')->willReturn($held);
        $helper = $this->createMock(IntegrationHelper::class);
        if ($throws) {
            $helper->method('getIntegrationObject')->willThrowException(new \RuntimeException('db down'));
        } elseif (null === $published) {
            $helper->method('getIntegrationObject')->willReturn(false);
        } else {
            $settings = $this->createMock(Integration::class);
            $settings->method('getIsPublished')->willReturn($published);
            $integration = $this->createMock(MauticMaisaMirrorIntegration::class);
            $integration->method('getIntegrationSettings')->willReturn($settings);
            $helper->method('getIntegrationObject')->willReturn($integration);
        }

        return new QueueDrainSubscriber($lock, $helper, $logger ?? $this->createMock(LoggerInterface::class), $this->dir);
    }

    private function fire(QueueDrainSubscriber $s, string $name): void
    {
        $s->onCommand(new ConsoleCommandEvent(new Command($name), new ArrayInput([]), new NullOutput()));
    }

    private function waitStarted(): ?string
    {
        for ($i = 0; $i < 40; ++$i) {
            if (is_file($this->dir.'/started') && '' !== file_get_contents($this->dir.'/started')) {
                return file_get_contents($this->dir.'/started');
            }
            usleep(100000);
        }

        return null;
    }

    public function testSubscribesToConsoleCommand(): void
    {
        $this->assertArrayHasKey(ConsoleEvents::COMMAND, QueueDrainSubscriber::getSubscribedEvents());
    }

    public function testStandardCronCommandStartsDrainWhenPublished(): void
    {
        $this->fire($this->subscriber(true), 'mautic:segments:update');
        $this->assertSame('maisamirror:queue:drain', $this->waitStarted());
    }

    public function testOtherCommandDoesNotStartDrain(): void
    {
        $this->fire($this->subscriber(true), 'mautic:emails:send');
        $this->assertNull($this->waitStarted());
    }

    public function testUnpublishedPluginDoesNotStartDrain(): void
    {
        $this->fire($this->subscriber(false), 'mautic:campaigns:trigger');
        $this->assertNull($this->waitStarted());
    }

    public function testNotInstalledPluginDoesNotStartDrain(): void
    {
        $this->fire($this->subscriber(null), 'mautic:campaigns:update');
        $this->assertNull($this->waitStarted());
    }

    public function testHeldLeaseDoesNotStartSecondDrain(): void
    {
        $this->fire($this->subscriber(true, true), 'mautic:segments:update');
        $this->assertNull($this->waitStarted());
    }

    public function testFailureIsLoggedAndNeverReachesTheCronCommand(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $this->fire($this->subscriber(true, false, $logger, true), 'mautic:segments:update');
        $this->assertNull($this->waitStarted());
    }
}
