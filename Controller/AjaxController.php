<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Controller;

use Doctrine\DBAL\Connection;
use Mautic\CoreBundle\Controller\AjaxController as CommonAjaxController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Backs the "Testar" button of the Contact Search row in the plugin's settings modal (Resources/js/contact-search-test.js), through core's
 * generic ajax route: Mautic.ajaxActionRequest('plugin:MauticMaisaMirror:testContactSearch').
 */
class AjaxController extends CommonAjaxController
{
    /**
     * Calls the Contact Search URL of the form (saved or not) with a sample contact; ok when the answer is 2xx.
     */
    public function testContactSearchAction(Request $request, CorePermissions $security, ContactSearchClient $client, Connection $connection): JsonResponse
    {
        if (!$security->isGranted('plugin:plugins:manage')) {
            return new JsonResponse(['success' => 0], Response::HTTP_FORBIDDEN);
        }

        $contact = $client->sampleContact($connection);

        if (null === $contact) {
            return new JsonResponse(['success' => 1, 'ok' => false, 'message' => 'No contact with email and inst_id_company to test with.']);
        }

        try {
            $result = $client->post(
                trim((string) $request->request->get('url', '')),
                trim((string) $request->request->get('header_name', '')),
                (string) $request->request->get('header_auth', ''),
                $contact
            );
        } catch (\Throwable $e) {
            return new JsonResponse(['success' => 1, 'ok' => false, 'message' => $e->getMessage()]);
        }

        return new JsonResponse(['success' => 1, 'ok' => $result['status'] >= 200 && $result['status'] < 300, 'status' => $result['status']]);
    }
}
