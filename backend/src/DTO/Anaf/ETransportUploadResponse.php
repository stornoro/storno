<?php

namespace App\DTO\Anaf;

final readonly class ETransportUploadResponse
{
    public function __construct(
        public string $uploadId,
        public bool $success,
        public ?string $errorMessage = null,
        /** ANAF hands the UIT out with the upload; it becomes valid once the status call says ok. */
        public ?string $uit = null,
    ) {
    }

    public static function fromResponse(array $data): self
    {
        $success = isset($data['index_incarcare']) && !empty($data['index_incarcare']);

        return new self(
            uploadId: (string) ($data['index_incarcare'] ?? ''),
            success: $success,
            errorMessage: $success ? null : self::errorText($data),
            uit: $success && !empty($data['UIT'] ?? $data['uit'] ?? null) ? (string) ($data['UIT'] ?? $data['uit']) : null,
        );
    }

    /**
     * ANAF reports a refused upload in more than one shape: a flat `eroare` / `error` / `message`,
     * or `Errors: [{errorMessage}]` next to `ExecutionStatus: 1`. An answer that carries no text at
     * all still has to tell the user something.
     */
    private static function errorText(array $data): string
    {
        $parts = [];

        foreach (['eroare', 'error', 'mesaj', 'message'] as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '') {
                $parts[] = trim($data[$key]);
                break;
            }
        }

        foreach (['Errors', 'errors'] as $key) {
            if (!isset($data[$key]) || !is_array($data[$key])) {
                continue;
            }
            foreach ($data[$key] as $item) {
                $text = is_array($item)
                    ? ($item['errorMessage'] ?? $item['message'] ?? $item['mesaj'] ?? null)
                    : $item;
                if (is_string($text) && trim($text) !== '') {
                    $parts[] = trim($text);
                }
            }
        }

        $parts = array_values(array_unique($parts));
        if ($parts !== []) {
            return implode("\n", $parts);
        }

        return 'ANAF a refuzat notificarea fara sa indice motivul. Verificati ca tokenul ANAF al firmei '
            . 'are drept de acces la e-Transport si incercati din nou.';
    }
}
