<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\ClassMetadata;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

/**
 * One message the plugin sent to the Mirror CRM as an event (table maisa_mirror_event). Later subevents (delivered, read...) reuse
 * sort_key (the Mirror id of the event record) and the request data kept here.
 */
class MirrorEvent
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT   = 'sent';
    public const STATUS_FAILED = 'failed';

    private ?int $id = null;
    private string $wamid = '';
    private ?int $leadId = null;
    private ?string $companyId = null;
    private ?int $mirrorContactId = null;
    private ?string $sourceChannel = null;
    private ?string $phone = null;
    private ?string $message = null;
    private string $channel = 'dialoghsm';
    private ?string $email = null;
    private ?string $emailType = null;
    private ?int $smsSendId = null;
    private string $status = self::STATUS_SENT;
    private ?string $reason = null;
    private ?string $eventId = null;
    private ?string $sortKey = null;
    private ?string $eventDatetime = null;
    private ?string $requestBody = null;
    private ?string $response = null;
    private ?string $searchRequest = null;
    private ?string $searchResponse = null;
    private \DateTimeInterface $dateAdded;

    public function __construct()
    {
        $this->dateAdded = new \DateTime();
    }

    public static function loadMetadata(ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);
        $builder->setTable('maisa_mirror_event')
            ->setCustomRepositoryClass(MirrorEventRepository::class)
            ->addUniqueConstraint(['wamid'], 'maisa_mirror_event_wamid_idx')
            ->addIndex(['lead_id'], 'maisa_mirror_event_lead_idx')
            ->addIndex(['status'], 'maisa_mirror_event_status_idx')
            ->addIndex(['channel'], 'maisa_mirror_event_channel_idx')
            ->addIndex(['sms_send_id'], 'maisa_mirror_event_sms_send_idx');
        $builder->addId();

        foreach ([
            ['wamid', Types::STRING, 'wamid', 255, false],
            ['companyId', Types::STRING, 'company_id', 64, true],
            ['sourceChannel', Types::STRING, 'source_channel', 255, true],
            ['phone', Types::STRING, 'phone', 64, true],
            ['status', Types::STRING, 'status', 16, false],
            ['reason', Types::STRING, 'reason', 255, true],
            ['eventId', Types::STRING, 'event_id', 64, true],
            ['sortKey', Types::STRING, 'sort_key', 64, true],
            ['eventDatetime', Types::STRING, 'event_datetime', 32, true],
            ['channel', Types::STRING, 'channel', 32, false],
            ['email', Types::STRING, 'email', 255, true],
            ['emailType', Types::STRING, 'email_type', 16, true],
        ] as [$field, $type, $column, $length, $nullable]) {
            $b = $builder->createField($field, $type)->columnName($column)->length($length);
            $nullable ? $b->nullable()->build() : $b->build();
        }

        $builder->createField('leadId', Types::INTEGER)->columnName('lead_id')->nullable()->build();
        $builder->createField('smsSendId', Types::INTEGER)->columnName('sms_send_id')->nullable()->build();
        $builder->createField('mirrorContactId', Types::BIGINT)->columnName('mirror_contact_id')->nullable()->build();
        foreach (['message' => 'message', 'requestBody' => 'request_body', 'response' => 'response', 'searchRequest' => 'search_request', 'searchResponse' => 'search_response'] as $field => $column) {
            $builder->createField($field, Types::TEXT)->columnName($column)->nullable()->build();
        }
        $builder->addDateAdded();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getWamid(): string
    {
        return $this->wamid;
    }

    public function getLeadId(): ?int
    {
        return $this->leadId;
    }

    public function getCompanyId(): ?string
    {
        return $this->companyId;
    }

    public function getMirrorContactId(): ?int
    {
        return null === $this->mirrorContactId ? null : (int) $this->mirrorContactId;
    }

    public function getSourceChannel(): ?string
    {
        return $this->sourceChannel;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    /** Listened source: 'dialoghsm' (WhatsApp) or 'email'. */
    public function getChannel(): string
    {
        return $this->channel;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getEventId(): ?string
    {
        return $this->eventId;
    }

    public function getSortKey(): ?string
    {
        return $this->sortKey;
    }

    public function getRequestBody(): ?string
    {
        return $this->requestBody;
    }

    public function getResponse(): ?string
    {
        return $this->response;
    }

    public function getDateAdded(): \DateTimeInterface
    {
        return $this->dateAdded;
    }

    public function setWamid(string $wamid): self
    {
        $this->wamid = $wamid;

        return $this;
    }

    public function setLeadId(?int $leadId): self
    {
        $this->leadId = $leadId;

        return $this;
    }

    public function setCompanyId(?string $companyId): self
    {
        $this->companyId = $companyId;

        return $this;
    }

    public function setMirrorContactId(?int $id): self
    {
        $this->mirrorContactId = $id;

        return $this;
    }

    public function setSourceChannel(?string $sourceChannel): self
    {
        $this->sourceChannel = $sourceChannel;

        return $this;
    }

    public function setPhone(?string $phone): self
    {
        $this->phone = $phone;

        return $this;
    }

    public function setMessage(?string $message): self
    {
        $this->message = $message;

        return $this;
    }

    public function setChannel(string $channel): self
    {
        $this->channel = $channel;

        return $this;
    }

    /** The infobip_sms_sends id of an SMS event (channel sms); null for other channels. A plain number: the Infobip plugin stays optional. */
    public function getSmsSendId(): ?int
    {
        return $this->smsSendId;
    }

    public function setSmsSendId(?int $smsSendId): self
    {
        $this->smsSendId = $smsSendId;

        return $this;
    }

    /** transactional|campaign for channel email (the emailType sent in the webhook); null for other channels and for rows before 0.15.0. */
    public function getEmailType(): ?string
    {
        return $this->emailType;
    }

    public function setEmailType(?string $emailType): self
    {
        $this->emailType = $emailType;

        return $this;
    }

    public function setEmail(?string $email): self
    {
        $this->email = $email;

        return $this;
    }

    public function setStatus(string $status, ?string $reason = null): self
    {
        $this->status = $status;
        $this->reason = $reason;

        return $this;
    }

    public function setEventId(?string $eventId): self
    {
        $this->eventId = $eventId;

        return $this;
    }

    /** The "datetime" sent to the Mirror (UTC ISO 8601, ms): the real send time, which becomes the event sortKey there. */
    public function getEventDatetime(): ?string
    {
        return $this->eventDatetime;
    }

    public function setEventDatetime(?string $eventDatetime): self
    {
        $this->eventDatetime = $eventDatetime;

        return $this;
    }

    public function setSortKey(?string $sortKey): self
    {
        $this->sortKey = $sortKey;

        return $this;
    }

    /** The body sent to the Mirror's Contact Search, and what it answered: the first step of the Disparo. */
    public function getSearchRequest(): ?string
    {
        return $this->searchRequest;
    }

    public function getSearchResponse(): ?string
    {
        return $this->searchResponse;
    }

    public function setSearch(?string $request, ?string $response): self
    {
        $this->searchRequest  = $request;
        $this->searchResponse = $response;

        return $this;
    }

    public function setRequestBody(?string $requestBody): self
    {
        $this->requestBody = $requestBody;

        return $this;
    }

    public function setResponse(?string $response): self
    {
        $this->response = $response;

        return $this;
    }
}
