<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Command;

use MauticPlugin\MauticMaisaMirrorBundle\Service\QueueDrainLock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Drains the maisa_mirror queue for a bounded time (started in the background by QueueDrainSubscriber, no cron entry of its own).
 * Runs messenger:consume in a child process so the memory and time limits of the consumer apply; a DB lease keeps one drain at a time.
 */
#[AsCommand(name: 'maisamirror:queue:drain', description: 'Consumes the maisa_mirror queue for a bounded time (one drain at a time).')]
class QueueDrainCommand extends Command
{
    public const NAME          = 'maisamirror:queue:drain';
    public const TIME_LIMIT    = 240;
    public const MESSAGE_LIMIT = 500;
    public const MEMORY_LIMIT  = '256M';
    private const LEASE_SECONDS = self::TIME_LIMIT + 120;

    public function __construct(private QueueDrainLock $lock, private string $projectDir)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->lock->acquire(new \DateTimeImmutable(), self::LEASE_SECONDS)) {
            $output->writeln('Another drain is running.');

            return Command::SUCCESS;
        }

        try {
            $process = new Process([
                (new PhpExecutableFinder())->find() ?: 'php',
                $this->projectDir.'/bin/console',
                'messenger:consume',
                'maisa_mirror',
                '--time-limit='.self::TIME_LIMIT,
                '--stop-when-empty',
                '--limit='.self::MESSAGE_LIMIT,
                '--memory-limit='.self::MEMORY_LIMIT,
                '--no-interaction',
            ], $this->projectDir, null, null, self::LEASE_SECONDS);
            $process->run();
            $output->write($process->getOutput());

            return $process->isSuccessful() ? Command::SUCCESS : Command::FAILURE;
        } finally {
            $this->lock->release();
        }
    }
}
