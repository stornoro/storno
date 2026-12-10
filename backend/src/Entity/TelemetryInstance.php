<?php

namespace App\Entity;

use App\Doctrine\Type\UuidType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * One self-hosted install that reports to this server. Written by the collector with an
 * upsert on instance_id; it holds no host name, address or personal data.
 */
#[ORM\Entity]
#[ORM\Table(name: 'telemetry_instance')]
#[ORM\UniqueConstraint(name: 'uniq_telemetry_instance_id', columns: ['instance_id'])]
#[ORM\Index(name: 'idx_telemetry_instance_last_seen', columns: ['last_seen_at'])]
#[ORM\Index(name: 'idx_telemetry_instance_first_seen', columns: ['first_seen_at'])]
class TelemetryInstance
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 36)]
    private string $instanceId;

    #[ORM\Column]
    private \DateTimeImmutable $firstSeenAt;

    #[ORM\Column]
    private \DateTimeImmutable $lastSeenAt;

    #[ORM\Column(length: 20)]
    private string $version;

    #[ORM\Column(length: 20)]
    private string $edition;

    #[ORM\Column(length: 20)]
    private string $phpVersion;

    /** @var array<string, int> */
    #[ORM\Column(type: Types::JSON)]
    private array $counts = [];

    /** SHA-256 of the token handed to the instance on its first report; the token itself is never kept. */
    #[ORM\Column(length: 64, options: ['fixed' => true])]
    private string $tokenHash;

    #[ORM\Column]
    private bool $verified = false;

    public function __construct(string $instanceId, string $version, string $edition, string $phpVersion, string $tokenHash)
    {
        $this->id = Uuid::v7();
        $this->instanceId = $instanceId;
        $this->version = $version;
        $this->edition = $edition;
        $this->phpVersion = $phpVersion;
        $this->tokenHash = $tokenHash;
        $this->firstSeenAt = $this->lastSeenAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getInstanceId(): string
    {
        return $this->instanceId;
    }

    public function getFirstSeenAt(): \DateTimeImmutable
    {
        return $this->firstSeenAt;
    }

    public function getLastSeenAt(): \DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getEdition(): string
    {
        return $this->edition;
    }

    public function getPhpVersion(): string
    {
        return $this->phpVersion;
    }

    public function isVerified(): bool
    {
        return $this->verified;
    }

    /** @return array<string, int> */
    public function getCounts(): array
    {
        return $this->counts;
    }
}
