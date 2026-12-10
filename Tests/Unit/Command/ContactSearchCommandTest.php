<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Command;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MauticMaisaMirrorBundle\Command\ContactSearchCommand;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class ContactSearchCommandTest extends TestCase
{
    private function tester(?Lead $lead, array|\Throwable $answer): CommandTester
    {
        $model = $this->createMock(LeadModel::class);
        $model->method('getEntity')->willReturn($lead);
        $client = $this->createMock(ContactSearchClient::class);
        if ($answer instanceof \Throwable) {
            $client->method('search')->willThrowException($answer);
        } else {
            $client->method('search')->willReturn($answer);
        }

        return new CommandTester(new ContactSearchCommand($model, $client));
    }

    public function testSuccessPrintsStatusAndBody(): void
    {
        $t = $this->tester(new Lead(), ['status' => 200, 'body' => '{"ok":1}']);

        $this->assertSame(0, $t->execute(['contact-id' => '1']));
        $this->assertStringContainsString('HTTP 200', $t->getDisplay());
        $this->assertStringContainsString('{"ok":1}', $t->getDisplay());
    }

    public function testNon2xxFails(): void
    {
        $this->assertSame(1, $this->tester(new Lead(), ['status' => 500, 'body' => 'x'])->execute(['contact-id' => '1']));
    }

    public function testUnknownContactFailsWithoutCallingEndpoint(): void
    {
        $t = $this->tester(null, ['status' => 200, 'body' => '']);

        $this->assertSame(1, $t->execute(['contact-id' => '99']));
        $this->assertStringContainsString('Contact not found', $t->getDisplay());
    }

    public function testClientExceptionFails(): void
    {
        $t = $this->tester(new Lead(), new \RuntimeException('URL is not set'));

        $this->assertSame(1, $t->execute(['contact-id' => '1']));
        $this->assertStringContainsString('URL is not set', $t->getDisplay());
    }
}
