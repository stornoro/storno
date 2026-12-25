<?php

namespace App\Entity;

use App\Doctrine\Type\UuidType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Requests one route received in one UTC hour, split by method, channel and response status.
 * `credential` holds the caller: the API key or OAuth client id, the user id, or the IP address
 * of an unauthenticated request. Rows from before 2.7.99 have it empty for users and IPs. The
 * row count per hour follows the number of callers times the routes each one used.
 * Rows are written by ApiUsageRecorder with an upsert, not through the ORM.
 */
#[ORM\Entity]
#[ORM\Table(name: 'api_usage_route_hour')]
#[ORM\UniqueConstraint(name: 'uniq_api_usage_route_hour', columns: ['bucket', 'route', 'method', 'channel', 'credential', 'status'])]
#[ORM\Index(name: 'idx_api_usage_route_credential', columns: ['credential', 'bucket'])]
class ApiUsageRouteHour
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $bucket;

    #[ORM\Column(length: 120)]
    private string $route;

    #[ORM\Column(length: 8)]
    private string $method;

    #[ORM\Column(length: 12)]
    private string $channel;

    #[ORM\Column(length: 45, options: ['default' => ''])]
    private string $credential = '';

    #[ORM\Column(type: Types::SMALLINT)]
    private int $status;

    #[ORM\Column(options: ['default' => 0])]
    private int $hits = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private string $totalMs = '0';

    public function __construct(\DateTimeImmutable $bucket, string $route, string $method, string $channel, int $status)
    {
        $this->id = Uuid::v7();
        $this->bucket = $bucket;
        $this->route = $route;
        $this->method = $method;
        $this->channel = $channel;
        $this->status = $status;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }
}
