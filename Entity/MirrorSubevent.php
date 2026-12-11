<?php

declare(strict_types=1);

namespace MauticPlugin\MauticMaisaMirrorBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\ClassMetadata;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

/**
 * One status change of a message sent to the Mirror CRM as a subevent (table maisa_mirror_subevent). It points to its event by wamid.
 */
class MirrorSubevent
{
    public const STATUS_SENT   = 'sent';
    public const STATUS_FAILED = 'failed';

    private ?int $id = null;
    private string $wamid = '';
    private string $messageStatus = '';
    private string $status = self::STATUS_SENT;
    private ?string $reason = null;
    private ?string $requestBody = null;
    private ?string $response = null;
    private ?string $eventDatetime = null;
    private \DateTimeInterface $dateAdded;

    public function __construct()
    {
        $this->dateAdded = new \DateTime();
    }

    public static function loadMetadata(ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);
        $builder->setTable('maisa_mirror_subevent')
            ->setCustomRepositoryClass(MirrorSubeventRepository::class)
            ->addIndex(['wamid'], 'maisa_mirror_subevent_wamid_idx');
        $builder->addId();
        $builder->createField('wamid', Types::STRING)->columnName('wamid')->length(255)->build();
        $builder->createField('messageStatus', Types::STRING)->columnName('message_status')->length(16)->build();
        $builder->createField('status', Types::STRING)->columnName('status')->length(16)->build();
        $builder->createField('reason', Types::STRING)->columnName('reason')->length(255)->nullable()->build();
        $builder->createField('requestBody', Types::TEXT)->columnName('request_body')->nullable()->build();
        $builder->createField('response', Types::TEXT)->columnName('response')->nullable()->build();
        $builder->createField('eventDatetime', Types::STRING)->columnName('event_datetime')->length(32)->nullable()->build();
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

    public function getMessageStatus(): string
    {
        return $this->messageStatus;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getRequestBody(): ?string
    {
        return $this->requestBody;
    }

    public function getResponse(): ?string
    {
        return $this->response;
    }

    /** The "datetime" sent to the Mirror (UTC ISO 8601, ms): the real time of this status. */
    public function getEventDatetime(): ?string
    {
        return $this->eventDatetime;
    }

    public function getDateAdded(): \DateTimeInterface
    {
        return $this->dateAdded;
    }
}
