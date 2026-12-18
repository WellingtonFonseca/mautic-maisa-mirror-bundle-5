<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\EventLogEntry;
use MauticPlugin\MauticMaisaMirrorBundle\Entity\MirrorEvent;
use MauticPlugin\MauticMaisaMirrorBundle\Service\Log\EventLog;
use Psr\Log\LoggerInterface;

/**
 * Sends one message of a listened plugin to the Mirror CRM: contact search, then send event, and stores the outcome
 * (maisa_mirror_event). Never throws: a failure becomes a row with status failed.
 */
class MirrorEventSender
{
    public const CHANNEL_DIALOGHSM = 'dialoghsm';
    public const CHANNEL_EMAIL     = 'email';
    public const CHANNEL_SMS       = 'sms';

    public function __construct(
        private EntityManagerInterface $em,
        private LeadModel $leadModel,
        private ContactSearchClient $client,
        private LoggerInterface $logger,
        private ?EventLog $log = null,
    ) {
    }

    /**
     * @param array<string, mixed>|null $email  the "email" block of the body (channel email); null = a WhatsApp message
     * @param \DateTimeInterface|null   $sentAt the real send time (HSM: date_sent of the log; email: date_sent of the stat; SMS: when Infobip answered); null = the Mirror uses "now"
     * @param array<string, mixed>|null $sms    the "sms" block of the body (channel sms: phone, message, lastStatus, metadata); the contact's email is added here
     */
    public function send(int $leadId, string $wamid, string $message, string $channel = self::CHANNEL_DIALOGHSM, ?array $email = null, ?\DateTimeInterface $sentAt = null, ?array $sms = null, ?int $smsSendId = null): void
    {
        if (!$this->client->isPublished() || '' === $wamid) {
            return;
        }

        // Claim the wamid first: the UNIQUE index lets only one worker through, so the CRM is called once per message
        $event = (new MirrorEvent())->setWamid($wamid)->setLeadId($leadId)->setMessage($message)->setChannel($channel)->setStatus(MirrorEvent::STATUS_PENDING);
        $event->setEventDatetime(self::isoUtc($sentAt));
        if (null !== $email) {
            $event->setEmail(isset($email['email']) ? (string) $email['email'] : null);
            $event->setEmailType(isset($email['emailType']) ? (string) $email['emailType'] : null);
        }
        $event->setSmsSendId($smsSendId);
        $this->note('start', $leadId, $wamid, 'channel '.$channel);
        $event->setSourceChannel($this->sourceChannel($channel)); // known from the start: every step and every failed row shows it, even when nothing reaches the CRM
        if (!$this->claim($event)) {
            return;
        }

        try {
            $this->fill($event, $leadId, $channel, $email, $sms);
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: event failed', ['wamid' => $wamid, 'error' => $e->getMessage()]);
            $event->setStatus(MirrorEvent::STATUS_FAILED, mb_substr($e->getMessage(), 0, 255));
            $this->note('exception', $leadId, $wamid, $e->getMessage(), true);
        }

        $this->update($event);
        $this->note('result', $leadId, $wamid, MirrorEvent::STATUS_SENT === $event->getStatus()
            ? 'sent, eventId '.$event->getEventId().', sortKey '.$event->getSortKey()
            : 'failed: '.$event->getReason(), MirrorEvent::STATUS_SENT !== $event->getStatus());
    }

    /** One line of the "Log" tab; nothing happens when the sender was built without a log. */
    private function note(string $step, ?int $leadId, string $wamid, ?string $message = null, bool $error = false, ?string $response = null): void
    {
        EventLog::note($this->log, EventLogEntry::SOURCE_EVENT, $step, $leadId, $wamid, $message, $error, $response);
    }

    private function sourceChannel(string $channel): string
    {
        try {
            $prefix = trim((string) ($this->client->keys()['source_channel_prefix'] ?? ''));
        } catch (\Throwable) {
            $prefix = '';
        }

        return trim($prefix.' '.$channel);
    }

    /**
     * Plain DBAL insert of the pending row: a DB error must never close the entity manager shared with the worker.
     *
     * @return bool false when the wamid is already claimed (or the insert failed): stop
     */
    private function claim(MirrorEvent $event): bool
    {
        try {
            $this->em->getConnection()->insert($this->table(), [
                'wamid'      => mb_substr($event->getWamid(), 0, 255),
                'lead_id'    => $event->getLeadId(),
                'message'    => $event->getMessage(),
                'channel'    => mb_substr($event->getChannel(), 0, 32),
                'source_channel' => null === $event->getSourceChannel() ? null : mb_substr($event->getSourceChannel(), 0, 255),
                'sms_send_id' => $event->getSmsSendId(),
                'email'      => null === $event->getEmail() ? null : mb_substr($event->getEmail(), 0, 255),
                'email_type' => null === $event->getEmailType() ? null : mb_substr($event->getEmailType(), 0, 16),
                'event_datetime' => $event->getEventDatetime(),
                'status'     => MirrorEvent::STATUS_PENDING,
                'date_added' => $event->getDateAdded()->format('Y-m-d H:i:s'),
            ]);

            return true;
        } catch (UniqueConstraintViolationException) {
            $this->note('duplicate', $event->getLeadId(), $event->getWamid(), 'skipped: this message is already claimed by another worker');

            return false; // already claimed by another worker
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: could not claim the event', ['wamid' => $event->getWamid(), 'error' => $e->getMessage()]);
            $this->note('claim_failed', $event->getLeadId(), $event->getWamid(), $e->getMessage(), true);

            return false;
        }
    }

    /**
     * Truncated to the column sizes.
     */
    private function update(MirrorEvent $event): void
    {
        $cut = static fn (?string $v, int $n): ?string => null === $v ? null : mb_substr($v, 0, $n);

        try {
            $this->em->getConnection()->update($this->table(), [
                'company_id'        => $cut($event->getCompanyId(), 64),
                'mirror_contact_id' => $event->getMirrorContactId(),
                'source_channel'    => $cut($event->getSourceChannel(), 255),
                'phone'             => $cut($event->getPhone(), 64),
                'status'            => $event->getStatus(),
                'reason'            => $cut($event->getReason(), 255),
                'event_id'          => $cut($event->getEventId(), 64),
                'sort_key'          => $cut($event->getSortKey(), 64),
                'request_body'      => $event->getRequestBody(),
                'response'          => $event->getResponse(),
                'search_request'    => $event->getSearchRequest(),
                'search_response'   => $event->getSearchResponse(),
            ], ['wamid' => mb_substr($event->getWamid(), 0, 255)]);
        } catch (\Throwable $e) {
            $this->logger->error('MauticMaisaMirror: could not store the event', ['wamid' => $event->getWamid(), 'error' => $e->getMessage()]);
        }
    }

    /** UTC ISO 8601 with milliseconds, the format the Mirror takes ("2026-12-11T14:03:22.123Z"). */
    public static function isoUtc(?\DateTimeInterface $date): ?string
    {
        return null === $date ? null : \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Saves the id found by the search into the "Mirror contact id field" (when set). A failure never fails the event. */
    private function writeBack(Lead $lead, int $id, string $wamid): void
    {
        $alias = $this->client->contactIdField();
        if (null === $alias) {
            return;
        }

        try {
            // only when the field is empty or not a valid id: never overwrite real data
            $current = $lead->getFieldValue($alias);
            $current = is_float($current) && floor($current) === $current ? (int) $current : $current;
            if ((is_int($current) || is_string($current)) && 1 === preg_match('/^\d+$/', trim((string) $current)) && (int) $current > 0) {
                return;
            }
            // plain DBAL: a DB error must never close the entity manager shared with the worker
            $this->em->getConnection()->update(MAUTIC_TABLE_PREFIX.'leads', [$alias => (string) $id], ['id' => (int) $lead->getId()]);
        } catch (\Throwable $e) {
            $this->note('write_back_failed', (int) $lead->getId(), $wamid, 'field '.$alias.': '.$e->getMessage(), true);
            $this->logger->warning(sprintf('Mirror contact id write-back to "%s" failed for contact %d: %s', $alias, (int) $lead->getId(), $e->getMessage()));
        }
    }

    private function table(): string
    {
        return $this->em->getClassMetadata(MirrorEvent::class)->getTableName();
    }

    /**
     * @param array<string, mixed>|null $emailBlock
     * @param array<string, mixed>|null $smsBlock
     */
    private function fill(MirrorEvent $event, int $leadId, string $channel, ?array $emailBlock, ?array $smsBlock = null): void
    {
        $lead = $this->leadModel->getEntity($leadId); // getEntity loads the custom fields (company id field)
        if (!$lead instanceof Lead) {
            $event->setStatus(MirrorEvent::STATUS_FAILED, 'contato do Mautic não encontrado');
            $this->note('contact_missing', $leadId, $event->getWamid(), 'Mautic contact not found', true);

            return;
        }

        try {
            $company = $this->client->companyId($lead);
        } catch (\RuntimeException $e) {
            $event->setStatus(MirrorEvent::STATUS_FAILED, mb_substr($e->getMessage(), 0, 255));
            $this->note('company_id', $leadId, $event->getWamid(), $e->getMessage(), true);

            return;
        }

        $phone   = $lead->getFieldValue('phone');
        if (null !== $smsBlock) {
            $phone = $smsBlock['phone'] ?? $phone; // the number the SMS really went to
        }
        $event->setCompanyId(null === $company ? null : (string) $company)->setPhone(is_string($phone) && '' !== $phone ? $phone : null);

        try {
            $known = $this->client->mirrorContactId($lead); // the id already stored in the Mautic contact field (setting "Mirror contact id field")
        } catch (\RuntimeException $e) {
            $event->setStatus(MirrorEvent::STATUS_FAILED, mb_substr($e->getMessage(), 0, 255));
            $this->note('contact_id_field', $leadId, $event->getWamid(), $e->getMessage(), true);

            return;
        }

        $json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        if (null !== $known) {
            // Contact Search skipped: the step shows what Mautic holds
            $alias = (string) $this->client->contactIdField();
            $event->setSearch(
                json_encode(['skipped' => true, 'source' => 'mautic-contact-field', 'field' => $alias], $json),
                json_encode(['field' => $alias, 'value' => $lead->getFieldValue($alias), 'contact-id' => $known, 'mautic-contact-id' => $lead->getId()], $json)
            );
            $id = $known;
            $this->note('contact_search', $leadId, $event->getWamid(), 'skipped: Mirror contact id '.$known.' taken from the Mautic field '.$alias);
        } else {
            $searchBody = ['dev' => false, 'company-id' => $company, 'email' => $lead->getEmail()];
            $search     = $this->client->postToSetting('contact_search_url', $searchBody, 'Contact Search');
            $event->setSearch(json_encode($searchBody, $json), $search['body']);
            $data   = json_decode($search['body'], true);
            $id     = is_array($data) ? ($data['contacts'][0]['id'] ?? null) : null;
            $searchFailed = $search['status'] < 200 || $search['status'] >= 300 || !is_numeric($id);
            $this->note('contact_search', $leadId, $event->getWamid(), 'HTTP '.$search['status'].($searchFailed ? ', contact not found or search failed' : ', Mirror contact id '.(int) $id), $searchFailed, $search['body']);
            if ($searchFailed) {
                $event->setStatus(MirrorEvent::STATUS_FAILED, 200 <= $search['status'] && $search['status'] < 300 ? 'contato não encontrado' : 'busca de contato: HTTP '.$search['status']);

                return;
            }
            $this->writeBack($lead, (int) $id, $event->getWamid());
        }
        $event->setMirrorContactId((int) $id);

        $source = (string) $event->getSourceChannel();

        if (null !== $smsBlock) {
            $smsBlock['email'] = $lead->getEmail() ?: null;
        }
        $body = [
            'dev'            => false,
            'company-id'     => $company,
            'contact-id'     => (int) $id,
            'source-channel' => $source,
            'message-id'     => $event->getWamid(),
            'whatsapp'       => null === $emailBlock && null === $smsBlock ? ['phone' => $event->getPhone(), 'message' => $event->getMessage()] : null,
            'email'          => $emailBlock,
            'sms'            => $smsBlock,
        ];
        if (null !== $event->getEventDatetime()) {
            $body['datetime'] = $event->getEventDatetime(); // absent = the Mirror uses "now"
        }
        $event->setRequestBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $send = $this->client->postToSetting('contact_send_event_url', $body, 'Contact Send Event');
        $out  = json_decode($send['body'], true);
        $event->setResponse($send['body']);
        $sendFailed = $send['status'] < 200 || $send['status'] >= 300 || !is_array($out) || empty($out['sortKey']);
        $this->note('send_event', $leadId, $event->getWamid(), 'HTTP '.$send['status'], $sendFailed, $send['body']);
        if ($sendFailed) {
            $event->setStatus(MirrorEvent::STATUS_FAILED, 'envio do evento: HTTP '.$send['status']);

            return;
        }
        $event->setEventId(isset($out['eventId']) ? (string) $out['eventId'] : null)->setSortKey((string) $out['sortKey'])->setStatus(MirrorEvent::STATUS_SENT);
    }
}
