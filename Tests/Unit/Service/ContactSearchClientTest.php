<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Service;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class ContactSearchClientTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $sent = [];

    private function client(int $status = 200, string $body = '{}', array $keys = [], array $fields = ['inst_id_company' => 'x', 'id_company' => 'y']): ContactSearchClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($status, $body): MockResponse {
            $this->sent = ['method' => $method, 'url' => $url, 'headers' => $options['headers'], 'body' => $options['body']];

            return new MockResponse($body, ['http_code' => $status]);
        });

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
        $fieldModel->method('getFieldList')->willReturn($fields);

        return new ContactSearchClient($helper, $http, $fieldModel);
    }

    public function testTestPostsOnlyTestFlagWithHeaderPairToFormUrl(): void
    {
        $r = $this->client(204, '')->test('https://x.test/search', 'X-Key', 'secret');

        $this->assertSame(204, $r['status']);
        $this->assertSame('POST', $this->sent['method']);
        $this->assertSame('https://x.test/search', $this->sent['url']);
        $this->assertSame('{"test":true}', $this->sent['body']);
        $this->assertContains('X-Key: secret', $this->sent['headers']);
    }

    public function testHeaderIsOmittedWhenNameOrValueIsMissing(): void
    {
        $this->client()->test('https://x.test/s', '', 'secret');
        $this->assertNotContains(': secret', array_map(static fn ($h) => substr($h, strpos($h, ':')), $this->sent['headers']));
        $this->assertCount(0, array_filter($this->sent['headers'], static fn ($h) => str_contains($h, 'secret')));

        $this->client()->test('https://x.test/s', 'X-Key', '');
        $this->assertCount(0, array_filter($this->sent['headers'], static fn ($h) => str_starts_with(strtolower($h), 'x-key')));
    }

    public function testEmptyUrlFailsWithoutCallingEndpoint(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->client()->test('', 'X', 'y');
    }

    public function testSearchUsesSavedKeysAndContactData(): void
    {
        $lead = $this->createMock(Lead::class);
        $lead->method('getEmail')->willReturn('a@b.test');
        $lead->method('getFieldValue')->with('inst_id_company')->willReturn('42');

        $keys = ['contact_search_url' => ' https://x.test/search ', 'header_name' => 'Authorization', 'header_auth' => 'tok'];
        $r    = $this->client(200, '[1]', $keys)->search($lead);

        $this->assertSame(200, $r['status']);
        $this->assertSame('https://x.test/search', $this->sent['url']);
        $this->assertContains('Authorization: tok', $this->sent['headers']);
        $body = json_decode($this->sent['body'], true);
        $this->assertSame(['dev' => false, 'company-id' => 42, 'email' => 'a@b.test'], $body);
    }

    public function testSearchReadsCompanyIdFromConfiguredField(): void
    {
        $lead = new Lead();
        $lead->setEmail('a@b.test');
        $lead->addUpdatedField('id_company', '7');
        $lead->addUpdatedField('inst_id_company', '999');

        $keys = ['contact_search_url' => 'https://x.test/s', 'company_field_alias' => ' id_company '];
        $this->client(200, '[]', $keys)->search($lead);

        $this->assertSame(7, json_decode($this->sent['body'], true)['company-id']);
    }

    public function testEmptyAliasFallsBackToInstIdCompany(): void
    {
        $lead = new Lead();
        $lead->addUpdatedField('inst_id_company', '49');
        $lead->addUpdatedField('id_company', '1');

        $c = $this->client(200, '[]', ['company_field_alias' => '  ']);
        $this->assertSame('inst_id_company', $c->companyField());
        $this->assertSame(49, $c->companyId($lead));
    }

    public function testUnknownAliasThrowsInsteadOfGuessing(): void
    {
        $lead = new Lead();
        $lead->addUpdatedField('inst_id_company', '49');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"nope"');
        $this->client(200, '[]', ['company_field_alias' => 'nope'])->companyId($lead);
    }

    public function testCompanyIdNullWhenContactHasNoValueAndKeepsStringIds(): void
    {
        $c = $this->client(200, '[]', ['company_field_alias' => 'id_company']);
        $this->assertNull($c->companyId(new Lead()));

        $lead = new Lead();
        $lead->addUpdatedField('id_company', 'ACME-1');
        $this->assertSame('ACME-1', $c->companyId($lead));
    }

    public function testSearchWithoutSavedUrlFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->client()->search(new Lead());
    }

    public function testErrorStatusIsReturnedNotThrown(): void
    {
        $r = $this->client(500, 'boom')->test('https://x.test/s', '', '');

        $this->assertSame(['status' => 500, 'body' => 'boom'], $r);
    }
}
