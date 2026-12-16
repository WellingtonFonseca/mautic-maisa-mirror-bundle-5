<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Service;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The text of an HSM as the student got it: the template's header / body / footer (360dialog, through DialogHSM's cached template list)
 * with the {{n}} variables filled by the payload that was sent. DialogHSM is optional: its resolver is asked of the container, and
 * without it (or without the template) the template name is the message.
 */
class HsmMessageRenderer
{
    private const RESOLVER = 'MauticPlugin\\DialogHSMBundle\\Service\\TemplateCategoryResolver';
    private const INTEGRATION = 'MauticPlugin\\DialogHSMBundle\\Integration\\DialogHSMIntegration';
    private const DEFAULT_BASE_URL = 'https://waba-v2.360dialog.io/messages';

    public function __construct(#[Autowire(service: 'service_container')] private ContainerInterface $container)
    {
    }

    /**
     * @param array<mixed> $payloadData the payload the handler sent (flat: content, language, vars, {{n}}...; or {list: [{label, value}]})
     */
    public function render(string $apiKey, string $baseUrl, string $templateName, array $payloadData): string
    {
        try {
            $resolver = $this->container->has(self::RESOLVER) ? $this->container->get(self::RESOLVER) : null;
            $payload  = self::flat($payloadData);
            $language = '' !== (string) ($payload['language'] ?? '') ? (string) $payload['language'] : 'pt_BR';
            $lookup   = $resolver?->findTemplate($apiKey, $this->baseUrlOf($baseUrl), $templateName, $language);
            $template = $lookup?->definition;
            if (null === $template || null === $template->bodyText) {
                return $templateName;
            }

            $values = [];
            foreach (array_filter(array_map('trim', explode(',', (string) ($payload['vars'] ?? '')))) as $i => $label) {
                $values[$i + 1] = (string) ($payload[$label] ?? '');
            }
            $fill = static fn (string $text): string => (string) preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', static fn (array $m): string => $values[(int) $m[1]] ?? $m[0], $text);

            $parts = array_filter([
                'TEXT' === $template->headerFormat ? $template->headerText : null,
                $template->bodyText,
                $template->footerText,
            ], static fn (?string $p): bool => null !== $p && '' !== $p);

            return implode("\n\n", array_map($fill, $parts));
        } catch (\Throwable) {
            return $templateName;
        }
    }

    /**
     * Same fallback as n8n-dispatch DialogHsmGateway::baseUrlOf: the number's own, then the integration base_url, then the 360dialog default.
     */
    private function baseUrlOf(string $own): string
    {
        $own = rtrim($own, '/');
        if ('' !== $own) {
            return $own;
        }
        try {
            $keys = [];
            if (class_exists(self::INTEGRATION) && $this->container->has('mautic.helper.integration')) {
                $keys = $this->container->get('mautic.helper.integration')->getIntegrationObject(constant(self::INTEGRATION.'::NAME'))?->getIntegrationSettings()?->getApiKeys() ?? [];
            }
        } catch (\Throwable) {
            $keys = [];
        }

        return rtrim((string) ($keys['base_url'] ?? ''), '/') ?: self::DEFAULT_BASE_URL;
    }

    /**
     * @param array<mixed> $payloadData
     *
     * @return array<string, mixed>
     */
    private static function flat(array $payloadData): array
    {
        $list = $payloadData['list'] ?? null;
        if (!is_array($list)) {
            return $payloadData;
        }

        $flat = [];
        foreach ($list as $pair) {
            if (is_array($pair) && isset($pair['label'])) {
                $flat[(string) $pair['label']] = $pair['value'] ?? '';
            }
        }

        return $flat;
    }
}
