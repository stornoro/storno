<?php

namespace App\Enum;

enum EmailStatus: string
{
    case QUEUED = 'queued';
    case SENT = 'sent';
    case DELIVERED = 'delivered';
    case BOUNCED = 'bounced';
    case FAILED = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::QUEUED => 'In asteptare',
            self::SENT => 'Trimis',
            self::DELIVERED => 'Livrat',
            self::BOUNCED => 'Respins',
            self::FAILED => 'Esuat',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::QUEUED => 'gray',
            self::SENT => 'blue',
            self::DELIVERED => 'green',
            self::BOUNCED => 'orange',
            self::FAILED => 'red',
        };
    }
}
