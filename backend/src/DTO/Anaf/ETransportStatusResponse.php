<?php

namespace App\DTO\Anaf;

final readonly class ETransportStatusResponse
{
    public function __construct(
        public string $status,
        public ?string $uit = null,
        public ?string $errorMessage = null,
    ) {
    }

    public static function fromResponse(array $data): self
    {
        return new self(
            status: (string) ($data['stare'] ?? 'unknown'),
            uit: $data['UIT'] ?? $data['uit'] ?? null,
            errorMessage: $data['eroare'] ?? $data['error'] ?? null,
        );
    }

    public function isPending(): bool
    {
        return $this->status === 'in prelucrare';
    }

    /**
     * The status call answers `stare: ok` and nothing else: the UIT was given at upload.
     */
    public function isOk(): bool
    {
        return strtolower($this->status) === 'ok';
    }

    public function isError(): bool
    {
        return strtolower($this->status) === 'nok' || ($this->errorMessage !== null && !$this->isPending());
    }
}
