<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadFieldRepository;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\MauticMaisaMirrorBundle\Controller\AjaxController;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use MauticPlugin\MauticMaisaMirrorBundle\Service\MirrorEventSender;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/** mirror-contact-id-field: a Mautic field holding the Mirror contact id skips Contact Search (MAU-605). */
#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class MirrorContactIdFieldTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('MAUTIC_TABLE_PREFIX')) {
            define('MAUTIC_TABLE_PREFIX', '');
        }
    }

    /** @var array<int, array<string, mixed>> */
    private array $updates = [];
    /** @var array<int, array{0: string, 1: array<mixed>}> */
    private array $posts = [];
    /** @var array<int, array{0: string, 1: array<mixed>, 2: array<mixed>}> */
    private array $leadUpdates = [];
    private bool $leadUpdateFails = false;

    /** @param array<string, array{0: string, 1: bool}> $fields alias => [type, fixed] */
    private function client(array $keys, array $fields): ContactSearchClient
    {
        $integration = new class($keys) {
            public function __construct(private array $keys)
            {
            }

            public function getKeys(): array
            {
                return $this->keys;
            }
        };
        $helper = $this->createMock(IntegrationHelper::class);
        $helper->method('getIntegrationObject')->willReturn($integration);

        $fieldModel = $this->createMock(FieldModel::class);
        $fieldModel->method('getFieldList')->willReturn(array_fill_keys(array_keys($fields), 'x'));
        $repo = $this->createMock(LeadFieldRepository::class);
        $repo->method('findOneBy')->willReturnCallback(function (array $c) use ($fields): ?LeadField {
            if (!isset($fields[$c['alias']])) {
                return null;
            }
            $f = new LeadField();
            $f->setAlias($c['alias']);
            $f->setType($fields[$c['alias']][0]);
            $f->setIsFixed($fields[$c['alias']][1]);

            return $f;
        });
        $fieldModel->method('getRepository')->willReturn($repo);

        return new ContactSearchClient($helper, new MockHttpClient(), $fieldModel);
    }

    private const FIELDS = ['inst_id_company' => ['number', false], 'mirror_id' => ['text', false], 'mirror_num' => ['number', false], 'email' => ['email', true], 'birth' => ['date', false]];

    private function leadWith(mixed $value): Lead
    {
        $lead = new Lead();
        $lead->addUpdatedField('mirror_id', $value);

        return $lead;
    }

    public function testFeatureOffWhenAliasEmpty(): void
    {
        $c = $this->client(['contact_id_field_alias' => '  '], self::FIELDS);

        $this->assertNull($c->contactIdField());
        $this->assertNull($c->mirrorContactId($this->leadWith('123')));
    }

    public function testNumericValueIsTheMirrorId(): void
    {
        $c = $this->client(['contact_id_field_alias' => ' mirror_id '], self::FIELDS);

        $this->assertSame(4793816, $c->mirrorContactId($this->leadWith(' 4793816 ')));
        $this->assertSame(55, $c->mirrorContactId($this->leadWith(55.0)));
    }

    /** @dataProvider invalidValues */
    public function testEmptyOrInvalidValueMeansSearchAsToday(mixed $value): void
    {
        $c = $this->client(['contact_id_field_alias' => 'mirror_id'], self::FIELDS);

        $this->assertNull($c->mirrorContactId($this->leadWith($value)));
    }

    public static function invalidValues(): array
    {
        return [[''], ['abc'], ['12abc'], ['-5'], ['0'], ['1.5'], [null]];
    }

    /** @dataProvider badAliases */
    public function testAliasThatCannotHoldTheIdIsRejected(string $alias, string $problem): void
    {
        $c = $this->client(['contact_id_field_alias' => $alias, 'company_field_alias' => 'mirror_num'], self::FIELDS);

        $this->assertSame($problem, $c->contactIdFieldProblem($alias, ['company_field_alias' => 'mirror_num']));
    }

    public static function badAliases(): array
    {
        return [['nope', 'missing'], ['email', 'fixed'], ['mirror_num', 'company'], ['birth', 'type']];
    }

    public function testValidAliasHasNoProblemAndBadAliasThrowsAtSendTime(): void
    {
        $c = $this->client(['contact_id_field_alias' => 'mirror_id'], self::FIELDS);
        $this->assertNull($c->contactIdFieldProblem('mirror_id'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"nope"');
        $this->client(['contact_id_field_alias' => 'nope'], self::FIELDS)->mirrorContactId($this->leadWith('1'));
    }

    // ---- sender ----

    private function sender(?string $alias, ?int $known, Lead $lead, ?\RuntimeException $misconfigured = null): MirrorEventSender
    {
        $conn = $this->createMock(Connection::class);
        $conn->method('insert')->willReturn(1);
        $conn->method('update')->willReturnCallback(function (string $t, array $row, array $where = []) {
            if (str_ends_with($t, 'leads')) {
                if ($this->leadUpdateFails) {
                    throw new \RuntimeException('db down');
                }
                $this->leadUpdates[] = [$t, $row, $where];

                return 1;
            }
            $this->updates[] = $row;

            return 1;
        });
        $meta = $this->createMock(ClassMetadata::class);
        $meta->method('getTableName')->willReturn('maisa_mirror_event');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($conn);
        $em->method('getClassMetadata')->willReturn($meta);
        $leadModel = $this->createMock(LeadModel::class);
        $leadModel->method('getEntity')->willReturn($lead);

        $client = $this->createMock(ContactSearchClient::class);
        $client->method('isPublished')->willReturn(true);
        $client->method('keys')->willReturn(['source_channel_prefix' => 'mautic']);
        $client->method('companyId')->willReturn(49);
        $client->method('contactIdField')->willReturn($alias);
        if ($misconfigured) {
            $client->method('mirrorContactId')->willThrowException($misconfigured);
        } else {
            $client->method('mirrorContactId')->willReturn($known);
        }
        $client->method('postToSetting')->willReturnCallback(function (string $key, array $body): array {
            $this->posts[] = [$key, $body];

            return 'contact_search_url' === $key
                ? ['status' => 200, 'body' => '{"contacts":[{"id":777}]}']
                : ['status' => 200, 'body' => '{"eventId":"E1","sortKey":"SK"}'];
        });

        return new MirrorEventSender($em, $leadModel, $client, new NullLogger());
    }

    private function newLead(): Lead
    {
        $lead = new Lead();
        $lead->setEmail('a@b.test');
        $lead->addUpdatedField('phone', '5519999444111');

        return $lead;
    }

    public function testKnownIdSkipsContactSearchAndSendsTheStoredId(): void
    {
        $this->sender('mirror_id', 4793816, $this->newLead())->send(367, 'wamid.SKIP', 'Oi');

        $keys = array_column($this->posts, 0);
        $this->assertNotContains('contact_search_url', $keys);
        $this->assertSame('contact_send_event_url', $keys[0]);
        $this->assertSame(4793816, $this->posts[0][1]['contact-id']);
        $this->assertSame('sent', $this->updates[0]['status']);
        $this->assertSame(4793816, $this->updates[0]['mirror_contact_id']);
        $this->assertSame([], $this->leadUpdates, 'nothing to write back when the id was already there');
        $this->assertStringContainsString('"skipped":true', (string) $this->updates[0]['search_request']);
    }

    public function testFoundIdIsWrittenBackToTheContactField(): void
    {
        $this->sender('mirror_id', null, $this->newLead())->send(367, 'wamid.WB', 'Oi');

        $this->assertSame('contact_search_url', $this->posts[0][0]);
        $this->assertSame(777, $this->posts[1][1]['contact-id']);
        $this->assertCount(1, $this->leadUpdates);
        $this->assertSame(['mirror_id' => '777'], $this->leadUpdates[0][1]);
        $this->assertSame('sent', $this->updates[0]['status']);
    }

    public function testWriteBackNeverOverwritesAValidStoredId(): void
    {
        $lead = $this->newLead();
        $lead->addUpdatedField('mirror_id', '999');
        // client says "not usable" (null) yet the field holds a valid id: still never overwritten
        $this->sender('mirror_id', null, $lead)->send(367, 'wamid.NOOW', 'Oi');

        $this->assertSame([], $this->leadUpdates);
        $this->assertSame('sent', $this->updates[0]['status']);
    }

    public function testNoWriteBackWhenFeatureOff(): void
    {
        $this->sender(null, null, $this->newLead())->send(367, 'wamid.OFF', 'Oi');

        $this->assertSame([], $this->leadUpdates);
        $this->assertSame('sent', $this->updates[0]['status']);
    }

    public function testWriteBackFailureNeverFailsTheEvent(): void
    {
        $this->leadUpdateFails = true;
        $this->sender('mirror_id', null, $this->newLead())->send(367, 'wamid.WBF', 'Oi');

        $this->assertSame('sent', $this->updates[0]['status']);
        $this->assertSame('contact_send_event_url', $this->posts[1][0]);
    }

    public function testMisconfiguredAliasFailsEventWithoutCallingMirror(): void
    {
        $this->sender('nope', null, $this->newLead(), new \RuntimeException('Mirror contact id field "nope" is not a contact field.'))->send(367, 'wamid.MIS', 'Oi');

        $this->assertSame([], $this->posts);
        $this->assertSame('failed', $this->updates[0]['status'] ?? null);
        $this->assertStringContainsString('"nope"', (string) $this->updates[0]['reason']);
    }

    // ---- ajax "Checar" ----

    private function check(bool $granted, string $alias, ?string $problem): array
    {
        $security = $this->createMock(CorePermissions::class);
        $security->method('isGranted')->willReturn($granted);
        $client = $this->createMock(ContactSearchClient::class);
        $client->method('contactIdFieldProblem')->willReturn($problem);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id) => $id);

        $controller = (new \ReflectionClass(AjaxController::class))->newInstanceWithoutConstructor();
        $r          = $controller->checkContactIdFieldAction(new Request([], ['alias' => $alias]), $security, $client, $translator);

        return [$r->getStatusCode(), json_decode((string) $r->getContent(), true)];
    }

    public function testCheckBlockedWithoutPermission(): void
    {
        [$code] = $this->check(false, 'mirror_id', null);
        $this->assertSame(403, $code);
    }

    public function testCheckReportsOkNeutralAndProblem(): void
    {
        [, $ok] = $this->check(true, 'mirror_id', null);
        $this->assertTrue($ok['ok']);

        [, $empty] = $this->check(true, '  ', null);
        $this->assertFalse($empty['ok']);
        $this->assertTrue($empty['neutral']);

        [, $bad] = $this->check(true, 'email', 'fixed');
        $this->assertFalse($bad['ok']);
        $this->assertSame('mautic.maisamirror.settings.check.contactid.fixed', $bad['message']);
    }
}
