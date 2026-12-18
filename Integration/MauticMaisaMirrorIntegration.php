<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Integration;

use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Integration\AbstractIntegration;
use MauticPlugin\MauticMaisaMirrorBundle\Form\Type\VisiblePasswordType;
use MauticPlugin\MauticMaisaMirrorBundle\Service\Changelog;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;

/**
 * Gives the plugin its tile on Settings > Plugins. The plugin has no keys and no features yet, so a new integration is born on, and
 * its tile is colored. Its settings modal exists to show the "Sobre" tab and the change log (CHANGELOG.md). The tile's icon is Assets/img/mauticmaisamirror.png (core looks for <integration name in lower case>.png, not for
 * icon.png; icon.png is the same file, for the plugin's own page).
 */
/**
 * Core names an integration after its file (<Name>Integration.php), and finds it by that name: file, NAME and service id must agree.
 */
class MauticMaisaMirrorIntegration extends AbstractIntegration
{
    public const NAME = 'MauticMaisaMirror';

    public const DOCS_URL = 'https://wellingtonfonseca.github.io/mautic-maisa-mirror-bundle-5/';

    public const ICON = 'plugins/MauticMaisaMirrorBundle/Assets/img/mauticmaisamirror.png';

    /** Settings field => ajax action of its "Testar" button (Resources/js/contact-search-test.js). */
    private const TEST_ACTIONS = ['contact_search_url' => 'testContactSearch', 'contact_send_event_url' => 'testContactSendEvent', 'contact_send_subevent_url' => 'testContactSendSubevent', 'contact_id_field_alias' => 'checkContactIdField', 'company_field_alias' => 'checkCompanyField'];

    public function getName(): string
    {
        return self::NAME;
    }

    public function getDisplayName(): string
    {
        return '+A Mirror';
    }

    /**
     * Core builds the row of a new integration (no id yet) and hands it here before saving it, unpublished. It is published here.
     */
    public function setIntegrationSettings(Integration $settings): void
    {
        if (null === $settings->getId()) {
            $settings->setIsPublished(true);
        }

        parent::setIntegrationSettings($settings);
    }

    public function getAuthenticationType(): string
    {
        return 'none';
    }

    /**
     * The fields of the Enabled/Auth tab: the header that carries the auth, its value and the three contact endpoints (full URLs).
     *
     * @return array<string, string>
     */
    public function getRequiredKeyFields(): array
    {
        return [
            'header_name'            => 'mautic.maisamirror.settings.header_name',
            'header_auth'            => 'mautic.maisamirror.settings.header_auth',
            'contact_search_url'     => 'mautic.maisamirror.settings.contact_search_url',
            'contact_send_event_url' => 'mautic.maisamirror.settings.contact_send_event_url',
            'contact_send_subevent_url' => 'mautic.maisamirror.settings.contact_send_subevent_url',
            'source_channel_prefix'  => 'mautic.maisamirror.settings.source_channel_prefix',
            'company_field_alias'    => 'mautic.maisamirror.settings.company_field_alias',
            'contact_id_field_alias' => 'mautic.maisamirror.settings.contact_id_field_alias',
        ];
    }

    /**
     * Header Auth is drawn as a password input with an eye that keeps its value (same as the n8n-dispatch webhook token). All five
     * fields are optional; they replace the plain text fields core adds for the keys.
     *
     * @param \Symfony\Component\Form\FormBuilderInterface $builder
     * @param array<string, mixed>|null                     $data    the saved keys, decrypted
     */
    public function appendToForm(&$builder, $data, $formArea): void
    {
        if ('keys' !== $formArea) {
            return;
        }

        $saved = is_array($data) ? $data : [];
        $text  = static fn (string $key): array => [
            'label'      => $key,
            'label_attr' => ['class' => 'control-label'],
            'required'   => false,
            'attr'       => ['class' => 'form-control', 'autocomplete' => 'off'],
        ];

        foreach (['header_name', 'contact_search_url', 'contact_send_event_url', 'contact_send_subevent_url', 'source_channel_prefix', 'company_field_alias', 'contact_id_field_alias'] as $field) {
            $options = ['data' => is_string($saved[$field] ?? null) ? $saved[$field] : null] + $text('mautic.maisamirror.settings.'.$field);

            $check = in_array($field, ['contact_id_field_alias', 'company_field_alias'], true); // "Checar" button: same row as "Testar", own texts
            if (isset(self::TEST_ACTIONS[$field])) {
                // Resources/js/contact-search-test.js turns the input into the row: input, "Testar" button, status badge
                $options['attr'] += [
                    'data-onload-callback' => 'maisaMirrorContactSearchTest',
                    'data-test-action'     => self::TEST_ACTIONS[$field],
                    'data-text-button'     => $this->translator->trans($check ? 'mautic.maisamirror.settings.check.button' : 'mautic.maisamirror.settings.test.button'),
                    'data-text-testing'    => $this->translator->trans($check ? 'mautic.maisamirror.settings.check.checking' : 'mautic.maisamirror.settings.test.testing'),
                    'data-text-error'      => $this->translator->trans('mautic.maisamirror.settings.test.error'),
                    'data-text-empty'      => $this->translator->trans('mautic.maisamirror.settings.check.empty'),
                    'data-text-failed'     => $this->translator->trans('mautic.maisamirror.settings.test.failed'),
                    'data-text-success'    => $this->translator->trans($check ? 'mautic.maisamirror.settings.check.exists' : 'mautic.maisamirror.settings.test.success'),
                ];
            }

            if ('contact_id_field_alias' === $field) {
                $options['attr']['title'] = $this->translator->trans('mautic.maisamirror.settings.contact_id_field_alias.tooltip');
            }

            if ('company_field_alias' === $field) {
                $options['attr']['placeholder'] = 'inst_id_company'; // the default used when empty
            }

            $builder->add($field, TextType::class, $options);
        }

        // Parent types of email that get subevents (sent, delivered, opened, clicked, bounced). Not saved yet: both.
        $types = is_array($saved['email_subevent_types'] ?? null) ? array_map('strval', $saved['email_subevent_types']) : ['campaign', 'contact'];
        $builder->add('email_subevent_types', ChoiceType::class, [
            'label'      => 'mautic.maisamirror.settings.email_subevent_types',
            'label_attr' => ['class' => 'control-label'],
            'required'   => false,
            'expanded'   => true,
            'multiple'   => true,
            'choices'    => [
                'mautic.maisamirror.settings.email_subevent_types.campaign' => 'campaign',
                'mautic.maisamirror.settings.email_subevent_types.contact'  => 'contact',
            ],
            'data'       => $types,
        ]);

        $builder->add('header_auth', VisiblePasswordType::class, [
            'data' => is_string($saved['header_auth'] ?? null) ? $saved['header_auth'] : null,
            'attr' => [
                'class'          => 'form-control',
                'autocomplete'   => 'off',
                'postaddon'      => 'ri-eye-line',
                'postaddon_attr' => [
                    'style'   => 'cursor:pointer',
                    'title'   => $this->translator->trans('mautic.maisamirror.settings.header_auth.toggle'),
                    'onclick' => "var i=this.parentNode.querySelector('input');var s='password'===i.type;i.type=s?'text':'password';this.firstElementChild.className=s?'ri-eye-off-line':'ri-eye-line';",
                ],
            ],
        ] + $text('mautic.maisamirror.settings.header_auth'));
    }

    /**
     * The About block and the change log under the fields of the first tab (core draws the 'custom' note there); the scripts of
     * EventListener/PluginSettingsTabsSubscriber.php move them into tabs of their own. Core asks for the other sections too, and wants
     * its own [text, type] pair for them.
     *
     * @return array<int|string, mixed>
     */
    public function getFormNotes($section)
    {
        if ('custom' !== $section) {
            return parent::getFormNotes($section);
        }

        return [
            'custom'     => true,
            'template'   => '@MauticMaisaMirror/Integration/_settings_tabs.html.twig',
            'parameters' => ['days' => Changelog::days(), 'icon' => self::ICON, 'version' => self::version(), 'docsUrl' => self::DOCS_URL],
        ];
    }

    /**
     * The installed version, read from Config/config.php so it is never repeated here.
     */
    private static function version(): string
    {
        $config = require __DIR__.'/../Config/config.php';

        return (string) ($config['version'] ?? '');
    }
}
