<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntry;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEvent;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorSubevent;
use MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog;
use Psr\Log\LoggerInterface;

/**
 * Sends one status change of a message that already has its Mirror event (Contact Send Subevent) and stores the outcome (maisa_mirror_subevent).
 * Uses the data stored with the event: the contact is not searched again. A failed event: nothing is sent and a failed row is stored.
 */
class MirrorSubeventSender
{
    /** DialogHSM status => Mirror WhatsAppMessageStatusEnum. Replies and button clicks are not sent. */
    // The Mirror takes the DialogHSM names in lower case: "SENT" / "OPENED" / "opened" answer HTTP 400 '"message-status" = ... não mapeado'; "read" is accepted
    // (tried against the real CRM on 2026-12-10). failed is not tried yet: no failed message was available.
    public const STATUS_MAP = ['sent' => 'sent', 'delivered' => 'delivered', 'read' => 'read', 'failed' => 'failed'];

    /** Order of the stages: a status is not sent after a later one of the same message (webhooks can arrive out of order). */
    public const STATUS_RANK = ['sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4];

    /**
     * Subevents of an email (message-id "email:<tracking hash>"), on since v0.23.0. Producers: MirrorEmailMessageHandler (sent + delivered, after the parent event),
     * EmailEngagementSubscriber (opened, clicked) and EmailStatSubscriber (bounced). Stats with source 'n8n-dispatch' are skipped by every producer: n8n registers those itself.
     * Mautic has no delivery signal: "delivered" is sent together with "sent" (decision 2026-12-18). The n8n route reads "email:" in the message-id as channel email.
     * Every email parent type (campaign and contact) gets them; there is no setting to turn one off (decision 2026-12-18).
     */
    public const EMAIL_STATUS_MAP = ['sent' => 'sent', 'delivered' => 'delivered', 'opened' => 'opened', 'clicked' => 'clicked', 'bounced' => 'bounced', 'unsubscribed' => 'unsubscribed'];

    /** Order of the email stages (a repeated open or click ranks at or below the one sent: only the first is sent); bounced and unsubscribed are terminal. */
    public const EMAIL_STATUS_RANK = ['sent' => 1, 'delivered' => 2, 'opened' => 3, 'clicked' => 4, 'bounced' => 5, 'unsubscribed' => 5];

    /** Terminal email statuses: nothing else is sent after one of them was sent. */
    public const EMAIL_TERMINAL = ['bounced', 'unsubscribed'];

    /** SMS (Infobip) status => Mirror lastStatus, upper case (the sms event type). Subevents of a message-id "sms:<send id>". */
    public const SMS_STATUS_MAP = ['DELIVERED' => 'DELIVERED', 'UNDELIVERED' => 'UNDELIVERED', 'FAILED' => 'FAILED'];

    /** Order of the SMS stages: UNDELIVERED and FAILED are terminal. */
    public const SMS_STATUS_RANK = ['DELIVERED' => 1, 'UNDELIVERED' => 2, 'FAILED' => 2];

    public function __construct(
        private EntityManagerInterface $em,
        private ContactSearchClient $client,
        private LoggerInterface $logger,
        private ?EventLog $log = null,
    ) {
    }

    /** One line of the "Log" tab; nothing happens when the sender was built without a log. */
    private function note(string $step, string $wamid, string $status, ?int $leadId, ?string $message = null, bool $error = false, ?string $response = null): void
    {
        EventLog::note($this->log, EventLogEntry::SOURCE_SUBEVENT, $status.': '.$step, $leadId, $wamid, $message, $error, $response);
    }

    /**
     * @throws \RuntimeException while the event of the message is missing or pending: the messenger retries the message
     */
    public function send(string $wamid, string $dialogStatus, ?string $datetime = null): void
    {
        $isSms        = str_starts_with($wamid, 'sms:');
        $isEmail      = str_starts_with($wamid, 'email:');
        [$map, $rankMap] = self::stages($wamid);
        $mirrorStatus = $map[$dialogStatus] ?? null;
        if (null === $mirrorStatus || '' === $wamid || !$this->client->isPublished()) {
            return;
        }

        /** @var MirrorEvent|null $event */
        $event = $this->em->getRepository(MirrorEvent::class)->findOneBy(['wamid' => $wamid]);
        if (null !== $event) {
            $this->em->refresh($event);
        }
        // The event is made asynchronously (MirrorHsmMessage): it can be missing or pending when the first status arrives, so wait for it (retries)
        if (null === $event || MirrorEvent::STATUS_PENDING === $event->getStatus()) {
            $this->note('not_ready', $wamid, $dialogStatus, $event?->getLeadId(), null === $event ? 'the Mirror event of this message does not exist yet: will retry' : 'the Mirror event of this message is still pending: will retry');

            throw new \RuntimeException('Mirror event of '.$wamid.' is not ready');
        }

        $done = $this->em->getRepository(MirrorSubevent::class)->findBy(['wamid' => mb_substr($wamid, 0, 255), 'status' => MirrorSubevent::STATUS_SENT]);
        if ($isEmail) {
            // Email: the stages come from async messages in any order (opened can precede sent/delivered; click-first fires the open after the click), so each status is
            // sent once; only a terminal bounced/unsubscribed already sent blocks the rest.
            foreach ($done as $row) {
                if ($row->getMessageStatus() === $mirrorStatus || in_array($row->getMessageStatus(), self::EMAIL_TERMINAL, true)) {
                    $this->note('skipped', $wamid, $dialogStatus, $event->getLeadId(), $row->getMessageStatus() === $mirrorStatus ? 'already sent for this message' : 'a terminal status ('.$row->getMessageStatus().') was already sent');

                    return;
                }
            }
        } else {
            // Out of order: a status ranked at or below one already sent for this message is not sent
            $maxSent = 0;
            foreach ($done as $row) {
                $maxSent = max($maxSent, $rankMap[$row->getMessageStatus()] ?? 0);
            }
            if ($rankMap[$mirrorStatus] <= $maxSent) {
                $this->note('skipped', $wamid, $dialogStatus, $event->getLeadId(), 'out of order: a later or equal status was already sent');

                return;
            }
        }

        $row = ['wamid' => mb_substr($wamid, 0, 255), 'message_status' => $mirrorStatus, 'status' => MirrorSubevent::STATUS_FAILED, 'reason' => null, 'request_body' => null, 'response' => null, 'event_datetime' => $datetime];
        if (MirrorEvent::STATUS_SENT !== $event->getStatus() || null === $event->getSortKey() || null === $event->getMirrorContactId()) {
            $row['reason'] = 'o evento falhou ou está incompleto';
            $this->note('parent_failed', $wamid, $dialogStatus, $event->getLeadId(), 'the parent event failed or is incomplete: nothing sent', true);
        } else {
            $company = $event->getCompanyId();
            $body    = [
                'dev'              => false,
                'company-id'       => is_numeric($company) ? (int) $company : $company,
                'contact-id'       => $event->getMirrorContactId(),
                'event-sort-key'   => $event->getSortKey(),
                'source-channel'   => $event->getSourceChannel(),
                'message-id'       => $wamid,
                'message-status'   => $mirrorStatus,
                // Parent event type: without it the Mirror answers "Parent event not found"
                'event'            => $isSms ? 'sms' : (MirrorEventSender::CHANNEL_EMAIL === $event->getChannel() ? (EmailMessageRenderer::TYPE_CAMPAIGN === $event->getEmailType() ? 'campaign-email' : 'contact-email') : 'whatsapp'),
            ];
            // The Mirror now requires the parent event id and a timestamp (status datetime; now when unknown)
            $timestamp = $datetime ?? (new \DateTime('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
            if (null !== $event->getEventId()) {
                $body['event-id'] = $event->getEventId();
            }
            $body['timestamp'] = $timestamp;
            if ($isSms) {
                $sentAt                      = $event->getEventDatetime() ?? MirrorEventSender::isoUtc($event->getDateAdded()); // parent send time, not the status time
                $body['createdAt']           = $sentAt;
                $body['sendAt']              = $sentAt;
                $body['id']                  = $wamid;
                $body['integrationResponse'] = '{}'; // JSON string: an object is a 422
                $body['uniqueArgs']          = '{}';
            }
            if (null !== $datetime) {
                $body['datetime'] = $datetime; // absent = the Mirror uses "now": a late retry could overwrite a newer lastStatus
            }
            $row['request_body'] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            try {
                $send            = $this->client->postToSetting('contact_send_subevent_url', $body, 'Contact Send Subevent');
                $row['response'] = $send['body'];
                if ($send['status'] >= 200 && $send['status'] < 300) {
                    $row['status'] = MirrorSubevent::STATUS_SENT;
                    $this->note('sent', $wamid, $dialogStatus, $event->getLeadId(), 'HTTP '.$send['status'], false, $send['body']);
                } else {
                    $row['reason'] = 'envio do subevento: HTTP '.$send['status'];
                    $this->note('failed', $wamid, $dialogStatus, $event->getLeadId(), 'HTTP '.$send['status'], true, $send['body']);
                }
            } catch (\Throwable $e) {
                $row['reason'] = mb_substr($e->getMessage(), 0, 255);
                $this->note('exception', $wamid, $dialogStatus, $event->getLeadId(), $e->getMessage(), true);
            }
        }

        $this->store($row);
    }

    /**
     * The retries ran out (no event was ever stored for the message, or the Mirror event stayed pending): the failure is recorded, nothing was sent.
     */
    public function recordFailure(string $wamid, string $dialogStatus, string $reason, ?string $datetime = null): void
    {
        $mirrorStatus = self::stages($wamid)[0][$dialogStatus] ?? null;
        if (null !== $mirrorStatus && '' !== $wamid) {
            $this->note('retries_exhausted', $wamid, $dialogStatus, null, $reason, true);
            $this->store(['wamid' => mb_substr($wamid, 0, 255), 'message_status' => $mirrorStatus, 'status' => MirrorSubevent::STATUS_FAILED, 'reason' => mb_substr($reason, 0, 255), 'request_body' => null, 'response' => null, 'event_datetime' => $datetime]);
        }
    }

    /**
     * Status map and rank map of the channel of a message-id prefix.
     *
     * @return array{0: array<string, string>, 1: array<string, int>}
     */
    private static function stages(string $wamid): array
    {
        if (str_starts_with($wamid, 'sms:')) {
            return [self::SMS_STATUS_MAP, self::SMS_STATUS_RANK];
        }
        if (str_starts_with($wamid, 'email:')) {
            return [self::EMAIL_STATUS_MAP, self::EMAIL_STATUS_RANK];
        }

        return [self::STATUS_MAP, self::STATUS_RANK];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function store(array $row): void
    {
        $row['date_added'] = (new \DateTime('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        try {
            $this->em->getConnection()->insert($this->em->getClassMetadata(MirrorSubevent::class)->getTableName(), $row);
        } catch (\Throwable $e) {
            // Not rethrown: the messenger would retry and send the subevent again
            $this->logger->error('MauticMaisaMirror: could not store the subevent', ['wamid' => $row['wamid'], 'error' => $e->getMessage()]);
        }
    }
}
