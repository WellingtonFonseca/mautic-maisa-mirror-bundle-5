<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Service;

use Doctrine\DBAL\Connection;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\MauticMaisaMirrorBundle\Integration\MauticMaisaMirrorIntegration;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Calls the Contact Search endpoint of the settings modal: POST {"dev": false, "company-id": <contact field inst_id_company>,
 * "email": <contact email>}, with the Header Name / Header Auth pair as an extra header.
 */
class ContactSearchClient
{
    public function __construct(private IntegrationHelper $integrationHelper, private HttpClientInterface $httpClient, private LeadModel $leadModel)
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

        return $this->post(trim((string) ($keys['contact_search_url'] ?? '')), trim((string) ($keys['header_name'] ?? '')), (string) ($keys['header_auth'] ?? ''), $contact);
    }

    /**
     * Calls an endpoint with the values given (the settings form, saved or not).
     *
     * @return array{status: int, body: string}
     */
    public function post(string $url, string $headerName, string $headerAuth, Lead $contact): array
    {
        if ('' === $url) {
            throw new \RuntimeException('Contact Search URL is not set in the plugin settings.');
        }

        $headers = ['Content-Type' => 'application/json'];
        if ('' !== $headerName && '' !== $headerAuth) {
            $headers[$headerName] = $headerAuth;
        }

        $company  = $contact->getFieldValue('inst_id_company');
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

    /**
     * A contact to try the endpoint with: the first one that has an email and an inst_id_company.
     */
    public function sampleContact(Connection $connection): ?Lead
    {
        $id = $connection->fetchOne("SELECT id FROM leads WHERE email IS NOT NULL AND email <> '' AND inst_id_company IS NOT NULL ORDER BY id LIMIT 1");

        $contact = false !== $id ? $this->leadModel->getEntity((int) $id) : null;

        return $contact instanceof Lead ? $contact : null;
    }
}
