<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Entity\Copy;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use MauticPlugin\MauticMaisaMirrorBundle\Service\EmailMessageRenderer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class EmailMessageRendererTest extends TestCase
{
    private function renderer(): EmailMessageRenderer
    {
        $params = $this->createMock(CoreParametersHelper::class);
        $params->method('get')->willReturnCallback(fn (string $k) => ['mailer_from_email' => 'default@x.com', 'mailer_from_name' => 'Default'][$k] ?? null);

        return new EmailMessageRenderer($this->createMock(EntityManagerInterface::class), $params);
    }

    public function testTokensAreReplacedInSubjectAndBodyFromStoredCopy(): void
    {
        $copy = new Copy();
        $copy->setSubject('Oi {name}');
        $copy->setBody('<p>Olá {name}</p>{tracking_pixel}');
        $stat = new Stat();
        $stat->setStoredCopy($copy);
        $stat->setTokens(['{name}' => 'Ana']);
        $stat->setEmailAddress('ana@x.com');

        $block = $this->renderer()->render($stat);

        $this->assertSame('Oi Ana', $block['subject']);
        $this->assertSame('<p>Olá Ana</p>', $block['body']);
        $this->assertSame('ana@x.com', $block['email']);
        $this->assertSame('SENT', $block['lastStatus']);
    }

    public function testBodyIsTruncatedAtMirrorLimit(): void
    {
        $copy = new Copy();
        $copy->setSubject('s');
        $copy->setBody(str_repeat('é', 6000));
        $stat = new Stat();
        $stat->setStoredCopy($copy);

        $block = $this->renderer()->render($stat);

        $this->assertSame(EmailMessageRenderer::BODY_MAX, mb_strlen($block['body']));
    }

    public function testSenderFallsBackToMailerDefaultsAndUsesEmailWhenSet(): void
    {
        $stat = new Stat();
        $this->assertSame('default@x.com', $this->renderer()->render($stat)['emailFrom']);
        $this->assertSame('Default', $this->renderer()->render($stat)['nameEmailFrom']);

        $email = new Email();
        $email->setName('Welcome');
        $email->setFromAddress('me@x.com');
        $email->setFromName('Me');
        $email->setSubject('Fallback subj');
        $email->setCustomHtml('<b>html</b>');
        $stat2 = new Stat();
        $stat2->setEmail($email);

        $block = $this->renderer()->render($stat2);

        $this->assertSame('me@x.com', $block['emailFrom']);
        $this->assertSame('Me', $block['nameEmailFrom']);
        $this->assertSame('Fallback subj', $block['subject']);
        $this->assertSame('<b>html</b>', $block['body']);
        $this->assertSame('Welcome', $block['metadata']['emailName']);
    }

    public function testEmailTypeIsTransactionalByDefaultAndForTemplateEmails(): void
    {
        $this->assertSame('transactional', $this->renderer()->render(new Stat())['emailType']);

        $email = new Email();
        $email->setEmailType('template');
        $stat = new Stat();
        $stat->setEmail($email);
        $this->assertSame('transactional', $this->renderer()->render($stat)['emailType']);
    }

    public function testSegmentEmailIsCampaign(): void
    {
        $email = new Email();
        $email->setEmailType('list');
        $stat = new Stat();
        $stat->setEmail($email);
        $this->assertSame('campaign', $this->renderer()->render($stat)['emailType']);
    }

    public function testStatWithSegmentIsCampaignEvenIfEmailIsTemplate(): void
    {
        $email = new Email();
        $email->setEmailType('template');
        $list = new \Mautic\LeadBundle\Entity\LeadList();
        $list->setName('Seg');
        $stat = new Stat();
        $stat->setEmail($email);
        $stat->setList($list);
        $this->assertSame('campaign', $this->renderer()->render($stat)['emailType']);
    }
}
