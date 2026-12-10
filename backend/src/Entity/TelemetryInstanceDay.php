<?php

namespace App\Entity;

use App\Doctrine\Type\UuidType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Usage totals one instance reported for one UTC day. A second report for the same day
 * replaces the row.
 */
#[ORM\Entity]
#[ORM\Table(name: 'telemetry_instance_day')]
#[ORM\UniqueConstraint(name: 'uniq_telemetry_instance_day', columns: ['instance_id', 'day'])]
#[ORM\Index(name: 'idx_telemetry_instance_day_day', columns: ['day'])]
class TelemetryInstanceDay
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 36)]
    private string $instanceId;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $day;

    /** @var array<string, int> */
    #[ORM\Column(type: Types::JSON)]
    private array $events = [];

    /** @var array<string, int> */
    #[ORM\Column(type: Types::JSON)]
    private array $platforms = [];

    public function __construct(string $instanceId, \DateTimeImmutable $day)
    {
        $this->id = Uuid::v7();
        $this->instanceId = $instanceId;
        $this->day = $day;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getInstanceId(): string
    {
        return $this->instanceId;
    }

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }

    /** @return array<string, int> */
    public function getEvents(): array
    {
        return $this->events;
    }

    /** @return array<string, int> */
    public function getPlatforms(): array
    {
        return $this->platforms;
    }
}
