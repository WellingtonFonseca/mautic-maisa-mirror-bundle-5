<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Controller;

use Mautic\CoreBundle\Controller\AjaxController as CommonAjaxController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Backs the "Testar" button of the Contact Search, Contact Send Event and Contact Send Subevent rows in the plugin's settings modal (Resources/js/contact-search-test.js), through core's
 * generic ajax route: Mautic.ajaxActionRequest('plugin:MauticMaisaMirror:testContactSearch').
 */
class AjaxController extends CommonAjaxController
{
    /**
     * Calls the Contact Search URL of the form (saved or not) with {"test": true}; ok when the answer is 2xx.
     */
    public function testContactSearchAction(Request $request, CorePermissions $security, ContactSearchClient $client): JsonResponse
    {
        return $this->testUrl($request, $security, $client, 'Contact Search');
    }

    /**
     * Same test for the Contact Send Event URL of the form.
     */
    public function testContactSendEventAction(Request $request, CorePermissions $security, ContactSearchClient $client): JsonResponse
    {
        return $this->testUrl($request, $security, $client, 'Contact Send Event');
    }

    /**
     * Same test for the Contact Send Subevent URL of the form.
     */
    public function testContactSendSubeventAction(Request $request, CorePermissions $security, ContactSearchClient $client): JsonResponse
    {
        return $this->testUrl($request, $security, $client, 'Contact Send Subevent');
    }

    private function testUrl(Request $request, CorePermissions $security, ContactSearchClient $client, string $label): JsonResponse
    {
        if (!$security->isGranted('plugin:plugins:manage')) {
            return new JsonResponse(['success' => 0], Response::HTTP_FORBIDDEN);
        }

        try {
            $result = $client->test(
                trim((string) $request->request->get('url', '')),
                trim((string) $request->request->get('header_name', '')),
                (string) $request->request->get('header_auth', ''),
                $label
            );
        } catch (\Throwable $e) {
            return new JsonResponse(['success' => 1, 'ok' => false, 'message' => $e->getMessage()]);
        }

        $ok = $result['status'] >= 200 && $result['status'] < 300;

        return new JsonResponse(['success' => 1, 'ok' => $ok, 'status' => $result['status'], 'message' => $ok ? '' : self::errorMessage($result)]);
    }

    /**
     * What the endpoint said was wrong: its "error" / "message" (JSON) or the start of the body, with the status when there is nothing else.
     *
     * @param array{status: int, body: string} $result
     */
    private static function errorMessage(array $result): string
    {
        $json = json_decode($result['body'], true);

        foreach (['error', 'message'] as $key) {
            if (is_array($json) && is_string($json[$key] ?? null) && '' !== trim($json[$key])) {
                return trim($json[$key]);
            }
        }

        $text = trim(strip_tags($result['body']));

        return '' !== $text ? mb_substr($text, 0, 300) : 'HTTP '.$result['status'];
    }
}
