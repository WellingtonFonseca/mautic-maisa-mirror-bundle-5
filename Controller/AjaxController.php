<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Controller;

use Mautic\CoreBundle\Controller\AjaxController as CommonAjaxController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticMaisaMirrorBundle\Service\ContactSearchClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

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
        return $this->testUrl($request, $security, $client, 'Contact Search', 'ContactSearch');
    }

    /**
     * Same test for the Contact Send Event URL of the form.
     */
    public function testContactSendEventAction(Request $request, CorePermissions $security, ContactSearchClient $client): JsonResponse
    {
        return $this->testUrl($request, $security, $client, 'Contact Send Event', 'ContactEvent');
    }

    /**
     * Same test for the Contact Send Subevent URL of the form.
     */
    public function testContactSendSubeventAction(Request $request, CorePermissions $security, ContactSearchClient $client): JsonResponse
    {
        return $this->testUrl($request, $security, $client, 'Contact Send Subevent', 'ContactSubEvent');
    }

    /**
     * "Checar" of the Mirror contact id field: ok when the alias of the form (saved or not) is a contact field, or empty (feature off). No HTTP to the Mirror.
     */
    public function checkContactIdFieldAction(Request $request, CorePermissions $security, ContactSearchClient $client, TranslatorInterface $translator): JsonResponse
    {
        if (!$security->isGranted('plugin:plugins:manage')) {
            return new JsonResponse(['success' => 0], Response::HTTP_FORBIDDEN);
        }

        $alias = trim((string) $request->request->get('alias', ''));
        if ('' === $alias) {
            return new JsonResponse(['success' => 1, 'ok' => false, 'neutral' => true, 'message' => $translator->trans('mautic.maisamirror.settings.check.empty')]);
        }

        $problem = $client->contactIdFieldProblem($alias, ['company_field_alias' => (string) $request->request->get('company_alias', '')]);
        if (null !== $problem) {
            return new JsonResponse(['success' => 1, 'ok' => false, 'message' => $translator->trans('mautic.maisamirror.settings.check.contactid.'.$problem, ['%alias%' => $alias])]);
        }

        return new JsonResponse(['success' => 1, 'ok' => true, 'message' => '']);
    }

    /**
     * "Checar" of the Mirror id_company field: ok when the alias of the form (the default field when empty) is a contact field. No HTTP to the Mirror.
     */
    public function checkCompanyFieldAction(Request $request, CorePermissions $security, ContactSearchClient $client, TranslatorInterface $translator): JsonResponse
    {
        if (!$security->isGranted('plugin:plugins:manage')) {
            return new JsonResponse(['success' => 0], Response::HTTP_FORBIDDEN);
        }

        $alias = $client->companyField(['company_field_alias' => (string) $request->request->get('alias', '')]);
        if (!$client->contactFieldExists($alias)) {
            return new JsonResponse(['success' => 1, 'ok' => false, 'message' => $translator->trans('mautic.maisamirror.settings.check.missing', ['%alias%' => $alias])]);
        }

        return new JsonResponse(['success' => 1, 'ok' => true, 'message' => '']);
    }

    private function testUrl(Request $request, CorePermissions $security, ContactSearchClient $client, string $label, string $expectedType): JsonResponse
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

        $ok      = $result['status'] >= 200 && $result['status'] < 300;
        $message = $ok ? '' : self::errorMessage($result);

        if ($ok) {
            // the test answer carries the "type" of the endpoint: it proves the URL was pasted in the right input
            $json = json_decode($result['body'], true);
            $type = is_array($json) && is_string($json['type'] ?? null) ? $json['type'] : null;
            if ($type !== $expectedType) {
                $ok      = false;
                $message = sprintf('Wrong endpoint: this input expects type "%s", the answer has %s.', $expectedType, null === $type ? 'no type' : 'type "'.$type.'"');
            }
        }

        return new JsonResponse(['success' => 1, 'ok' => $ok, 'status' => $result['status'], 'message' => $message]);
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
