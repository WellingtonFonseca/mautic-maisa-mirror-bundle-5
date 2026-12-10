<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Service;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\MauticMaisaMirrorBundle\Integration\MauticMaisaMirrorIntegration;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Calls the Contact Search endpoint of the settings modal: POST {"dev": false, "company-id": <contact field inst_id_company>,
 * "email": <contact email>}, with the Header Name / Header Auth pair as an extra header.
 */
class ContactSearchClient
{
    public function __construct(private IntegrationHelper $integrationHelper, private HttpClientInterface $httpClient)
    {
    }

    /**
     * @return array{status: int, body: string}
     */
    public function search(Lead $contact): array
    {
        $integration = $this->integrationHelper->getIntegrationObject(MauticMaisaMirrorIntegration::NAME);
        $keys        = $integration ? $integration->getKeys() : [];
        $url         = trim((string) ($keys['contact_search_url'] ?? ''));

        if ('' === $url) {
            throw new \RuntimeException('Contact Search URL is not set in the plugin settings.');
        }

        $headers = ['Content-Type' => 'application/json'];
        $name    = trim((string) ($keys['header_name'] ?? ''));
        $auth    = (string) ($keys['header_auth'] ?? '');
        if ('' !== $name && '' !== $auth) {
            $headers[$name] = $auth;
        }

        $company = $contact->getFieldValue('inst_id_company');
        $response = $this->httpClient->request('POST', $url, [
            'headers' => $headers,
            'json'    => [
                'dev'        => false,
                'company-id' => is_numeric($company) ? (int) $company : $company,
                'email'      => $contact->getEmail(),
            ],
            'timeout' => 15,
        ]);

        return ['status' => $response->getStatusCode(false), 'body' => $response->getContent(false)];
    }
}
