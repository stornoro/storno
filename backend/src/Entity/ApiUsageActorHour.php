<?php

namespace App\Entity;

use App\Doctrine\Type\UuidType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Requests one caller made in one UTC hour. The caller is an API key, an OAuth client, a
 * signed-in user, or the IP address when nobody is authenticated. No route here: one row per
 * caller, channel and hour. Rows are written by ApiUsageRecorder with an upsert.
 */
#[ORM\Entity]
#[ORM\Table(name: 'api_usage_actor_hour')]
#[ORM\UniqueConstraint(name: 'uniq_api_usage_actor_hour', columns: ['bucket', 'actor_type', 'actor_id', 'channel'])]
#[ORM\Index(name: 'idx_api_usage_actor', columns: ['actor_type', 'actor_id', 'bucket'])]
class ApiUsageActorHour
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $bucket;

    #[ORM\Column(length: 12)]
    private string $actorType;

    #[ORM\Column(length: 45)]
    private string $actorId;

    #[ORM\Column(length: 12)]
    private string $channel;

    #[ORM\Column(options: ['default' => 0])]
    private int $hits = 0;

    /** Every 4xx answer, the denied and throttled ones included. */
    #[ORM\Column(options: ['default' => 0])]
    private int $clientErrors = 0;

    /** 401 and 403. */
    #[ORM\Column(options: ['default' => 0])]
    private int $denied = 0;

    /** 429. */
    #[ORM\Column(options: ['default' => 0])]
    private int $throttled = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $serverErrors = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private string $totalMs = '0';

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $lastIp = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $lastSeenAt;

    public function __construct(\DateTimeImmutable $bucket, string $actorType, string $actorId, string $channel)
    {
        $this->id = Uuid::v7();
        $this->bucket = $bucket;
        $this->actorType = $actorType;
        $this->actorId = $actorId;
        $this->channel = $channel;
        $this->lastSeenAt = $bucket;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }
}
