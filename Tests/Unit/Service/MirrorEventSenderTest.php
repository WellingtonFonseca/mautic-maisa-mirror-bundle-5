<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class MirrorEventSenderTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $inserts = [];
    /** @var array<int, array<string, mixed>> */
    private array $updates = [];
    /** @var array<int, array{0: string, 1: array<mixed>}> */
    private array $posts = [];

    private string $companyAlias = 'inst_id_company';

    private ?string $companyError = null;

    /**
     * @param array<string, array{status: int, body: string}> $responses by setting key
     */
    private function sender(array $responses, bool $published = true, bool $duplicate = false, ?Lead $lead = null, string $prefix = 'mautic'): MirrorEventSender
    {
        $conn = $this->createMock(Connection::class);
        $conn->method('insert')->willReturnCallback(function (string $t, array $row) use ($duplicate): int {
            if ($duplicate) {
                throw $this->createMock(UniqueConstraintViolationException::class);
            }
            $this->inserts[] = $row;

            return 1;
        });
        $conn->method('update')->willReturnCallback(function (string $t, array $row) {
            $this->updates[] = $row;

            return 1;
        });
        $meta     = $this->createMock(ClassMetadata::class);
        $meta->method('getTableName')->willReturn('maisa_mirror_event');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($conn);
        $em->method('getClassMetadata')->willReturn($meta);

        $leadModel = $this->createMock(LeadModel::class);
        $leadModel->method('getEntity')->willReturn($lead);

        $client = $this->createMock(ContactSearchClient::class);
        $client->method('isPublished')->willReturn($published);
        $client->method('keys')->willReturn(['source_channel_prefix' => $prefix]);
        $client->method('companyId')->willReturnCallback(function (Lead $l) {
            if (null !== $this->companyError) {
                throw new \RuntimeException($this->companyError);
            }

            return (int) ($l->getUpdatedFields()[$this->companyAlias] ?? 0) ?: null;
        });
        $client->method('postToSetting')->willReturnCallback(function (string $key, array $body) use ($responses): array {
            $this->posts[] = [$key, $body];

            return $responses[$key] ?? ['status' => 500, 'body' => ''];
        });

        return new MirrorEventSender($em, $leadModel, $client, new NullLogger());
    }

    private function lead(): Lead
    {
        $lead = new Lead();
        $lead->setEmail('wfonseca@maisaedu.com.br');
        $lead->addUpdatedField('inst_id_company', '49');
        $lead->addUpdatedField('phone', '5519999444111');

        return $lead;
    }

    public function testHappyPathSearchesThenSendsEventAndStoresSortKey(): void
    {
        $s = $this->sender([
            'contact_search_url'     => ['status' => 200, 'body' => '{"contacts":[{"id":4793816}],"total":1}'],
            'contact_send_event_url' => ['status' => 200, 'body' => '{"eventId":"E1","sortKey":"SK-9"}'],
        ], lead: $this->lead());

        $s->send(367, 'wamid.ABC', 'Olá aluno');

        $this->assertSame('contact_search_url', $this->posts[0][0]);
        $this->assertSame('wfonseca@maisaedu.com.br', $this->posts[0][1]['email']);
        $this->assertSame(49, $this->posts[0][1]['company-id']);
        $this->assertSame('contact_send_event_url', $this->posts[1][0]);
        $this->assertSame(4793816, $this->posts[1][1]['contact-id']);
        $this->assertSame('mautic dialoghsm', $this->posts[1][1]['source-channel']);
        $this->assertSame('wamid.ABC', $this->posts[1][1]['message-id']);
        $this->assertSame(['phone' => '5519999444111', 'message' => 'Olá aluno'], $this->posts[1][1]['whatsapp']);
        $this->assertSame('pending', $this->inserts[0]['status']);
        $this->assertSame('sent', $this->updates[0]['status']);
        $this->assertSame('SK-9', $this->updates[0]['sort_key']);
        $this->assertSame('E1', $this->updates[0]['event_id']);
        $this->assertSame(4793816, $this->updates[0]['mirror_contact_id']);
        $this->assertStringContainsString('"contact-id":4793816', (string) $this->updates[0]['request_body']);
    }

    public function testCompanyIdComesFromTheClientConfiguredField(): void
    {
        $this->companyAlias = 'id_company';
        $lead               = $this->lead();
        $lead->addUpdatedField('id_company', '77');
        $s = $this->sender([
            'contact_search_url'     => ['status' => 200, 'body' => '{"contacts":[{"id":1}]}'],
            'contact_send_event_url' => ['status' => 200, 'body' => '{"eventId":"E1","sortKey":"SK"}'],
        ], lead: $lead);

        $s->send(367, 'wamid.CFG', 'Oi');

        $this->assertSame(77, $this->posts[0][1]['company-id']);
    }

    public function testMisconfiguredCompanyFieldFailsTheEventWithoutCallingMirror(): void
    {
        $this->companyError = 'Company id field "nope" does not exist in the contact fields.';
        $s                  = $this->sender([], lead: $this->lead());

        $s->send(367, 'wamid.BAD', 'Oi');

        $this->assertSame([], $this->posts);
        $this->assertSame('failed', $this->updates[0]['status'] ?? $this->inserts[0]['status']);
    }

    public function testSendsRealSendTimeInUtcAndStoresIt(): void
    {
        $s = $this->sender([
            'contact_search_url'     => ['status' => 200, 'body' => '{"contacts":[{"id":1}]}'],
            'contact_send_event_url' => ['status' => 200, 'body' => '{"eventId":"E1","sortKey":"SK"}'],
        ], lead: $this->lead());

        $s->send(367, 'wamid.DT', 'm', MirrorEventSender::CHANNEL_DIALOGHSM, null, new \DateTimeImmutable('2026-12-11 11:03:22.123', new \DateTimeZone('America/Sao_Paulo')));

        $this->assertSame('2026-12-11T14:03:22.123Z', $this->posts[1][1]['datetime']);
        $this->assertSame('2026-12-11T14:03:22.123Z', $this->inserts[0]['event_datetime']);
        $this->assertStringContainsString('"datetime":"2026-12-11T14:03:22.123Z"', (string) $this->updates[0]['request_body']);
    }

    public function testOmitsDatetimeWhenSendTimeUnknown(): void
    {
        $s = $this->sender([
            'contact_search_url'     => ['status' => 200, 'body' => '{"contacts":[{"id":1}]}'],
            'contact_send_event_url' => ['status' => 200, 'body' => '{"eventId":"E1","sortKey":"SK"}'],
        ], lead: $this->lead());

        $s->send(367, 'wamid.NODT', 'm');

        $this->assertArrayNotHasKey('datetime', $this->posts[1][1]);
        $this->assertNull($this->inserts[0]['event_datetime']);
    }

    public function testContactNotFoundStoresFailedRowAndNeverSendsEvent(): void
    {
        $s = $this->sender(['contact_search_url' => ['status' => 200, 'body' => '{"contacts":[],"total":0}']], lead: $this->lead());

        $s->send(367, 'wamid.X', 'm');

        $this->assertCount(1, $this->posts);
        $this->assertSame('failed', $this->updates[0]['status']);
        $this->assertSame('contato não encontrado', $this->updates[0]['reason']);
    }

    public function testSearchHttpErrorIsFailedWithStatusReason(): void
    {
        $s = $this->sender(['contact_search_url' => ['status' => 502, 'body' => 'bad']], lead: $this->lead());

        $s->send(367, 'wamid.X', 'm');

        $this->assertSame('failed', $this->updates[0]['status']);
        $this->assertSame('busca de contato: HTTP 502', $this->updates[0]['reason']);
    }

    public function testSendEventWithoutSortKeyIsFailed(): void
    {
        $s = $this->sender([
            'contact_search_url'     => ['status' => 200, 'body' => '{"contacts":[{"id":1}]}'],
            'contact_send_event_url' => ['status' => 200, 'body' => '{"eventId":"E"}'],
        ], lead: $this->lead());

        $s->send(367, 'wamid.X', 'm');

        $this->assertSame('failed', $this->updates[0]['status']);
        $this->assertNull($this->updates[0]['sort_key']);
    }

    public function testDuplicateWamidIsClaimedOnceAndCrmIsNotCalled(): void
    {
        $s = $this->sender([], duplicate: true, lead: $this->lead());

        $s->send(367, 'wamid.DUP', 'm');

        $this->assertSame([], $this->posts);
        $this->assertSame([], $this->updates);
    }

    public function testUnpublishedIntegrationOrEmptyWamidDoesNothing(): void
    {
        $this->sender([], published: false, lead: $this->lead())->send(367, 'wamid.X', 'm');
        $this->sender([], lead: $this->lead())->send(367, '', 'm');

        $this->assertSame([], $this->inserts);
        $this->assertSame([], $this->posts);
    }

    public function testMissingMauticLeadIsFailedRow(): void
    {
        $this->sender([], lead: null)->send(999, 'wamid.X', 'm');

        $this->assertSame('failed', $this->updates[0]['status']);
        $this->assertSame([], $this->posts);
    }

    public function testEmailEventSendsEmailBlockWithEmailSourceChannelAndNoWhatsapp(): void
    {
        $block = ['email' => 'a@b.com', 'subject' => 'Hi', 'body' => '<p>x</p>', 'lastStatus' => 'SENT'];
        $s = $this->sender([
            'contact_search_url'     => ['status' => 200, 'body' => '{"contacts":[{"id":77}]}'],
            'contact_send_event_url' => ['status' => 200, 'body' => '{"eventId":"E","sortKey":"S"}'],
        ], lead: $this->lead());

        $s->send(367, 'email:HASH1', 'Hi', MirrorEventSender::CHANNEL_EMAIL, $block);

        $this->assertSame('mautic email', $this->posts[1][1]['source-channel']);
        $this->assertSame('email:HASH1', $this->posts[1][1]['message-id']);
        $this->assertSame($block, $this->posts[1][1]['email']);
        $this->assertNull($this->posts[1][1]['whatsapp']);
        $this->assertSame('email', $this->inserts[0]['channel']);
        $this->assertSame('a@b.com', $this->inserts[0]['email']);
        $this->assertSame('sent', $this->updates[0]['status']);
    }

    public function testEmailTypeIsStoredInTheRowAndSentInTheWebhookBlock(): void
    {
        $block = ['email' => 'a@b.com', 'subject' => 'Hi', 'body' => 'x', 'lastStatus' => 'SENT', 'emailType' => 'campaign'];
        $s = $this->sender([
            'contact_search_url'     => ['status' => 200, 'body' => '{"contacts":[{"id":77}]}'],
            'contact_send_event_url' => ['status' => 200, 'body' => '{"eventId":"E","sortKey":"S"}'],
        ], lead: $this->lead());

        $s->send(367, 'email:HASHT', 'Hi', MirrorEventSender::CHANNEL_EMAIL, $block);

        $this->assertSame('campaign', $this->posts[1][1]['email']['emailType']);
        $this->assertSame('campaign', $this->inserts[0]['email_type']);
    }

    public function testNonEmailEventStoresNullEmailType(): void
    {
        $s = $this->sender([
            'contact_search_url'     => ['status' => 200, 'body' => '{"contacts":[{"id":77}]}'],
            'contact_send_event_url' => ['status' => 200, 'body' => '{"eventId":"E","sortKey":"S"}'],
        ], lead: $this->lead());

        $s->send(367, 'sms:1', 'Hi', MirrorEventSender::CHANNEL_SMS, null, null, ['email' => 'a@b.com'], 5);

        $this->assertNull($this->inserts[0]['email_type']);
    }

    public function testEmailEventContactNotFoundIsStoredAsFailedProof(): void
    {
        $s = $this->sender(['contact_search_url' => ['status' => 200, 'body' => '{"contacts":[]}']], lead: $this->lead());

        $s->send(367, 'email:H2', 'Hi', MirrorEventSender::CHANNEL_EMAIL, ['email' => 'a@b.com']);

        $this->assertSame('failed', $this->updates[0]['status']);
        $this->assertSame('a@b.com', $this->inserts[0]['email']);
        $this->assertCount(1, $this->posts);
    }

    public function testEmptyPrefixLeavesOnlyPluginNameAsSourceChannel(): void
    {
        $s = $this->sender([
            'contact_search_url'     => ['status' => 200, 'body' => '{"contacts":[{"id":1}]}'],
            'contact_send_event_url' => ['status' => 200, 'body' => '{"sortKey":"S"}'],
        ], lead: $this->lead(), prefix: '');

        $s->send(367, 'wamid.X', 'm');

        $this->assertSame('dialoghsm', $this->posts[1][1]['source-channel']);
    }

    public function testSmsEventSendsSmsBlockWithContactEmailSourceChannelAndNoWhatsapp(): void
    {
        $s = $this->sender([
            'contact_search_url'     => ['status' => 200, 'body' => '{"contacts":[{"id":9}]}'],
            'contact_send_event_url' => ['status' => 200, 'body' => '{"eventId":"E","sortKey":"SK"}'],
        ], lead: $this->lead());

        $s->send(367, 'sms:77', 'Oi', MirrorEventSender::CHANNEL_SMS, null, null, ['phone' => '5511988887777', 'body' => 'Oi', 'lastStatus' => 'SENT', 'metadata' => new \stdClass()], 77);

        $body = $this->posts[1][1];
        $this->assertSame('mautic sms', $body['source-channel']);
        $this->assertNull($body['whatsapp']);
        $this->assertNull($body['email']);
        $this->assertSame('5511988887777', $body['sms']['phone']);
        $this->assertSame('SENT', $body['sms']['lastStatus']);
        $this->assertSame('wfonseca@maisaedu.com.br', $body['sms']['email']);
        $this->assertSame('sms', $this->inserts[0]['channel']);
        $this->assertSame(77, $this->inserts[0]['sms_send_id']);
        $this->assertSame('mautic sms', $this->inserts[0]['source_channel']);
        $this->assertSame('sent', $this->updates[0]['status']);
    }

    public function testSmsContactNotFoundIsFailedRowKeepingSourceChannelAndSendId(): void
    {
        $s = $this->sender(['contact_search_url' => ['status' => 200, 'body' => '{"contacts":[]}']], lead: $this->lead());

        $s->send(367, 'sms:78', 'Oi', MirrorEventSender::CHANNEL_SMS, null, null, ['phone' => '5511', 'body' => 'Oi', 'lastStatus' => 'SENT'], 78);

        $this->assertSame('failed', $this->updates[0]['status']);
        $this->assertSame(78, $this->inserts[0]['sms_send_id']);
        $this->assertSame('mautic sms', $this->inserts[0]['source_channel']);
        $this->assertCount(1, $this->posts);
    }
}
