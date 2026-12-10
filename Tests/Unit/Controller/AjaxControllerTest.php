<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Tests\Unit\Controller;

use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticMaisaMirrorBundle\Controller\AjaxController;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class AjaxControllerTest extends TestCase
{
    private function call(bool $granted, ?array $result, ?\Throwable $throw = null, array $post = ['url' => 'https://x.test', 'header_name' => ' H ', 'header_auth' => 'pw'], string $action = 'testContactSearchAction', string $label = 'Contact Search'): array
    {
        $security = $this->createMock(CorePermissions::class);
        $security->method('isGranted')->with('plugin:plugins:manage')->willReturn($granted);
        $client = $this->createMock(ContactSearchClient::class);
        if ($throw) {
            $client->method('test')->willThrowException($throw);
        } elseif ($result) {
            $client->expects($this->once())->method('test')->with('https://x.test', 'H', 'pw', $label)->willReturn($result);
        } else {
            $client->expects($this->never())->method('test');
        }

        $controller = (new \ReflectionClass(AjaxController::class))->newInstanceWithoutConstructor();
        $response   = $controller->$action(new Request([], $post), $security, $client);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    public function testContactSendEventTestsItsOwnUrlWithItsOwnLabel(): void
    {
        [, $json] = $this->call(true, ['status' => 200, 'body' => ''], null, ['url' => 'https://x.test', 'header_name' => ' H ', 'header_auth' => 'pw'], 'testContactSendEventAction', 'Contact Send Event');

        $this->assertTrue($json['ok']);
    }

    public function testContactSendEventWithoutPermissionIsBlocked(): void
    {
        [$code] = $this->call(false, null, null, ['url' => 'https://x.test'], 'testContactSendEventAction', 'Contact Send Event');

        $this->assertSame(403, $code);
    }

    public function testUserWithoutPluginPermissionIsBlockedAndEndpointNotCalled(): void
    {
        [$code, $json] = $this->call(false, null);

        $this->assertSame(403, $code);
        $this->assertSame(0, $json['success']);
    }

    public function test2xxIsOk(): void
    {
        [, $json] = $this->call(true, ['status' => 204, 'body' => '']);

        $this->assertTrue($json['ok']);
    }

    public function testErrorShowsEndpointMessage(): void
    {
        [, $json] = $this->call(true, ['status' => 401, 'body' => '{"error":"bad token"}']);

        $this->assertFalse($json['ok']);
        $this->assertSame('bad token', $json['message']);
    }

    public function testErrorWithEmptyBodyShowsStatus(): void
    {
        [, $json] = $this->call(true, ['status' => 502, 'body' => '']);

        $this->assertSame('HTTP 502', $json['message']);
    }

    public function testConnectionFailureIsReportedNotThrown(): void
    {
        [, $json] = $this->call(true, null, new \RuntimeException('Contact Search URL is not set'));

        $this->assertFalse($json['ok']);
        $this->assertStringContainsString('not set', $json['message']);
    }
}
