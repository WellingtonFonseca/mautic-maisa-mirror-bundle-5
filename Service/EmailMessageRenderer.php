<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Entity\Stat;

/**
 * Builds the "email" block of the Mirror event from a Stat: the subject and HTML the student got (the stored copy with the stat's tokens replaced,
 * as core's web view does in EmailBundle PublicController), the sender and the origin (Mautic email, campaign or segment).
 */
class EmailMessageRenderer
{
    /** The Mirror truncates the body at 5000 characters; cut here so the stored request stays small. */
    public const BODY_MAX = 5000;

    /** emailType of the webhook: segment emails (one-off sends: email_type list, or a stat with a list) = campaign; everything else (incl. a template sent by a campaign action, direct, API) = transactional. */
    public const TYPE_CAMPAIGN      = 'campaign';
    public const TYPE_TRANSACTIONAL = 'transactional';

    public function __construct(private EntityManagerInterface $em, private CoreParametersHelper $params)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function render(Stat $stat): array
    {
        $email   = $stat->getEmail();
        $subject = '';
        $body    = '';
        if ($copy = $stat->getStoredCopy()) {
            $subject = (string) $copy->getSubject();
            $body    = (string) $copy->getBody();
        } elseif (null !== $email) {
            $subject = (string) $email->getSubject();
            $body    = (string) ($email->getCustomHtml() ?? '');
        }
        $tokens = $stat->getTokens();
        if (is_array($tokens) && [] !== $tokens) {
            $tokens['{tracking_pixel}'] = '';
            $body    = str_ireplace(array_keys($tokens), array_values($tokens), $body);
            $subject = str_ireplace(array_keys($tokens), array_values($tokens), $subject);
        }

        $from     = $email?->getFromAddress();
        $fromName = $email?->getFromName();
        $metadata = [];
        if (null !== $email) {
            $metadata['emailId']   = $email->getId();
            $metadata['emailName'] = $email->getName();
        }
        $campaignType = 'list' === $email?->getEmailType() || null !== $stat->getList();
        if (null !== $stat->getList()) {
            $metadata['segment'] = $stat->getList()->getName();
        }
        if (null !== ($campaign = $this->campaignName($stat))) {
            $metadata['campaign'] = $campaign;
        }

        return [
            'email'         => (string) $stat->getEmailAddress(),
            'subject'       => $subject,
            'body'          => mb_substr($body, 0, self::BODY_MAX),
            'emailFrom'     => $from ?: (string) $this->params->get('mailer_from_email'),
            'nameEmailFrom' => $fromName ?: (string) $this->params->get('mailer_from_name'),
            'lastStatus'    => 'SENT',
            'emailType'     => $campaignType ? self::TYPE_CAMPAIGN : self::TYPE_TRANSACTIONAL,
            'metadata'      => $metadata,
        ];
    }

    /**
     * Stats of a campaign send carry source "campaign.event" and the campaign event id.
     */
    private function campaignName(Stat $stat): ?string
    {
        if ('campaign.event' !== $stat->getSource() || !$stat->getSourceId()) {
            return null;
        }
        try {
            $prefix = defined('MAUTIC_TABLE_PREFIX') ? MAUTIC_TABLE_PREFIX : '';
            $name   = $this->em->getConnection()->fetchOne(
                'SELECT c.name FROM '.$prefix.'campaign_events e JOIN '.$prefix.'campaigns c ON c.id = e.campaign_id WHERE e.id = ?',
                [(int) $stat->getSourceId()]
            );

            return false === $name ? null : (string) $name;
        } catch (\Throwable) {
            return null;
        }
    }
}
