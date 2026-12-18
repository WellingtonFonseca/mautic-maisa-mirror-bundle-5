<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Service;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\MauticMaisaMirrorBundle\Integration\MauticMaisaMirrorIntegration;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Calls the Contact Search endpoint of the settings modal: POST {"dev": false, "company-id": <contact field set in "Company id field">,
 * "email": <contact email>}, with the Header Name / Header Auth pair as an extra header.
 */
class ContactSearchClient
{
    public const DEFAULT_COMPANY_FIELD = 'inst_id_company';

    public function __construct(private IntegrationHelper $integrationHelper, private HttpClientInterface $httpClient, private FieldModel $fieldModel)
    {
    }

    /**
     * Calls the endpoint saved in the plugin settings.
     *
     * @return array{status: int, body: string}
     */
    public function search(Lead $contact): array
    {
        $integration = $this->integrationHelper->getIntegrationObject(MauticMaisaMirrorIntegration::NAME);
        $keys        = $integration ? $integration->getKeys() : [];
        $company     = $this->companyId($contact, $keys);

        return $this->post(trim((string) ($keys['contact_search_url'] ?? '')), trim((string) ($keys['header_name'] ?? '')), (string) ($keys['header_auth'] ?? ''), [
            'dev'        => false,
            'company-id' => is_numeric($company) ? (int) $company : $company,
            'email'      => $contact->getEmail(),
        ]);
    }

    /**
     * Posts a body to one of the endpoints saved in the plugin settings (key: contact_search_url, contact_send_event_url...).
     *
     * @param array<string, mixed> $body
     *
     * @return array{status: int, body: string}
     */
    public function postToSetting(string $urlKey, array $body, string $label): array
    {
        $keys = $this->keys();

        return $this->post(trim((string) ($keys[$urlKey] ?? '')), trim((string) ($keys['header_name'] ?? '')), (string) ($keys['header_auth'] ?? ''), $body, $label);
    }

    /** The +A Mirror integration is on (Settings > Plugins). */
    public function isPublished(): bool
    {
        $integration = $this->integrationHelper->getIntegrationObject(MauticMaisaMirrorIntegration::NAME);

        return $integration && $integration->getIntegrationSettings()->getIsPublished();
    }

    /**
     * The contact field (alias) that holds the Mirror company id: the "Company id field" setting, DEFAULT_COMPANY_FIELD when empty.
     *
     * @param array<string, mixed>|null $keys the saved keys (read from the integration when null)
     */
    public function companyField(?array $keys = null): string
    {
        $alias = trim((string) (($keys ?? $this->keys())['company_field_alias'] ?? ''));

        return '' === $alias ? self::DEFAULT_COMPANY_FIELD : $alias;
    }

    /** The contact field (alias) that holds the Mirror contact id: the "Mirror contact id field" setting; null when empty (feature off). */
    public function contactIdField(?array $keys = null): ?string
    {
        $alias = trim((string) (($keys ?? $this->keys())['contact_id_field_alias'] ?? ''));

        return '' === $alias ? null : $alias;
    }

    /** The alias is a contact field. Validated against the field list, not the entity (Lead::getField() is false when not hydrated). */
    public function contactFieldExists(string $alias): bool
    {
        return array_key_exists($alias, $this->fieldModel->getFieldList(false, false));
    }

    /**
     * Why the alias cannot hold the Mirror contact id: 'missing' (not a contact field), 'fixed' (core field: email, phone, firstname...) 'company' (same field as the company id) or 'type' (not a text or number field). Null = usable.
     *
     * @param array<string, mixed>|null $keys
     */
    public function contactIdFieldProblem(string $alias, ?array $keys = null): ?string
    {
        if (!$this->contactFieldExists($alias)) {
            return 'missing';
        }
        $field = $this->fieldModel->getRepository()->findOneBy(['alias' => $alias, 'object' => 'lead']);
        if (null === $field || $field->isFixed()) {
            return 'fixed';
        }
        if ($alias === $this->companyField($keys)) {
            return 'company';
        }
        if (!in_array($field->getType(), ['text', 'number'], true)) {
            return 'type'; // boolean/date/select... cannot hold a positive integer id
        }

        return null;
    }

    /**
     * The Mirror contact id already stored in the contact, read from the configured field. Null = search the contact (feature off, empty or not a positive integer).
     *
     * @param array<string, mixed>|null $keys
     *
     * @throws \RuntimeException when the configured alias is not a contact field
     */
    public function mirrorContactId(Lead $contact, ?array $keys = null): ?int
    {
        $alias = $this->contactIdField($keys);
        if (null === $alias) {
            return null;
        }
        $problem = $this->contactIdFieldProblem($alias, $keys);
        if (null !== $problem) {
            throw new \RuntimeException(sprintf('Mirror contact id field "%s" is %s. Check "Mirror contact id field" in the +A Mirror settings.', $alias, [
                'missing' => 'not a contact field',
                'fixed'   => 'a core contact field (email, phone, name...) and cannot hold the Mirror id',
                'company' => 'the same field as "Company id field"',
                'type'    => 'not a text or number field and cannot hold the Mirror id',
            ][$problem]));
        }

        $value = $contact->getFieldValue($alias);
        if (null === $value || false === $value) {
            $value = $contact->getUpdatedFields()[$alias] ?? null;
        }

        if (is_float($value) && floor($value) === $value) {
            $value = (int) $value; // a Mautic "number" field loads as float (123.0)
        }
        $value = is_int($value) || is_string($value) ? trim((string) $value) : '';

        return 1 === preg_match('/^\d+$/', $value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * Company id of the contact, read from the configured field. Null when the contact has no value.
     *
     * @param array<string, mixed>|null $keys
     *
     * @throws \RuntimeException when the configured alias is not a contact field (never guess another id)
     */
    public function companyId(Lead $contact, ?array $keys = null): int|string|null
    {
        $alias = $this->companyField($keys);
        // Validate against the contact field list, not the entity: Lead::getField() is false when the fields are not hydrated.
        if (!$this->contactFieldExists($alias)) {
            throw new \RuntimeException(sprintf('Company id field "%s" does not exist in the contact fields. Check "Company id field" in the +A Mirror settings.', $alias));
        }

        $company = $contact->getFieldValue($alias);
        if (null === $company || false === $company) {
            $company = $contact->getUpdatedFields()[$alias] ?? null;
        }

        if (null === $company || '' === $company) {
            return null;
        }

        return is_numeric($company) ? (int) $company : (string) $company;
    }

    /**
     * Parent types of email that get subevents (setting email_subevent_types: "campaign", "contact"). Not saved yet: both (campaign and contact).
     *
     * @return list<string>
     */
    public function emailSubeventTypes(?array $keys = null): array
    {
        $keys ??= $this->keys();
        $saved = $keys['email_subevent_types'] ?? null;
        if (!is_array($saved)) {
            return ['campaign', 'contact'];
        }

        return array_values(array_intersect(['campaign', 'contact'], array_map('strval', $saved)));
    }

    /**
     * @return array<string, mixed>
     */
    public function keys(): array
    {
        $integration = $this->integrationHelper->getIntegrationObject(MauticMaisaMirrorIntegration::NAME);

        return $integration ? $integration->getKeys() : [];
    }

    /**
     * The "Testar" button of the settings modal: the URL and headers of the form (saved or not), the body is only {"test": true}.
     *
     * @return array{status: int, body: string}
     */
    public function test(string $url, string $headerName, string $headerAuth, string $label = 'Contact Search'): array
    {
        return $this->post($url, $headerName, $headerAuth, ['test' => true], $label);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{status: int, body: string}
     */
    private function post(string $url, string $headerName, string $headerAuth, array $body, string $label = 'Contact Search'): array
    {
        if ('' === $url) {
            throw new \RuntimeException($label.' URL is not set in the plugin settings.');
        }

        $headers = ['Content-Type' => 'application/json'];
        if ('' !== $headerName && '' !== $headerAuth) {
            $headers[$headerName] = $headerAuth;
        }

        $response = $this->httpClient->request('POST', $url, ['headers' => $headers, 'json' => $body, 'timeout' => 15, 'max_redirects' => 0]);

        return ['status' => $response->getStatusCode(false), 'body' => $response->getContent(false)];
    }
}
