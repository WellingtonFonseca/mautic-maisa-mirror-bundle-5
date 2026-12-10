<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Command;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Tries the Contact Search endpoint with one contact and prints the answer.
 */
#[AsCommand(name: 'maisamirror:contact:search', description: 'Calls the Contact Search endpoint for a contact and prints the answer.')]
class ContactSearchCommand extends Command
{
    public function __construct(private LeadModel $leadModel, private ContactSearchClient $client)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('contact-id', InputArgument::REQUIRED, 'Mautic contact id.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $contact = $this->leadModel->getEntity((int) $input->getArgument('contact-id'));

        if (!$contact instanceof Lead) {
            $output->writeln('<error>Contact not found.</error>');

            return Command::FAILURE;
        }

        try {
            $result = $this->client->search($contact);
        } catch (\Throwable $e) {
            $output->writeln('<error>'.$e->getMessage().'</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf('HTTP %d', $result['status']));
        $output->writeln($result['body']);

        return $result['status'] >= 200 && $result['status'] < 300 ? Command::SUCCESS : Command::FAILURE;
    }
}
