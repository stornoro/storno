<?php

namespace App\Service\Declaration;

use App\Entity\Company;
use App\Entity\TaxDeclaration;
use App\Enum\DeclarationStatus;
use App\Enum\DeclarationType;
use App\Repository\TaxDeclarationRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Turns the RECIPISA messages of an SPV listing into filed declarations, so the fiscal calendar
 * and the deadline reminders know about a declaration filed outside Storno. Runs on every SPV
 * sync: the one a person starts and the one the agent monitor runs on its own.
 */
class RecipisaDeclarationReconciler
{
    /** A row in one of these statuses already says the period is filed or on its way. */
    private const FILED = [DeclarationStatus::SUBMITTED, DeclarationStatus::PROCESSING, DeclarationStatus::ACCEPTED];
    /** Next to a row that was never sent, a recipisa means the period was filed elsewhere. */
    private const NOT_SENT = [DeclarationStatus::DRAFT, DeclarationStatus::VALIDATED];

    public function __construct(
        private readonly TaxDeclarationRepository $declarationRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    /**
     * @param list<mixed> $messages raw `mesaje[]` entries from ANAF listaMesaje
     * @param int|null $year keep only the recipise of this reporting year; null keeps them all
     * @return array{created: int, updated: int, recipisas: list<array{declarationId: string, downloadId: string}>}
     *         recipisas: the declarations that still miss their recipisa PDF and the ANAF id to download it with
     */
    public function reconcile(Company $company, array $messages, ?int $year = null): array
    {
        $cif = (string) $company->getCif();
        $created = 0;
        $updated = 0;
        $recipisas = [];
        /** @var array<string, ?string> $seen period key to declaration id, for the periods already handled in this listing */
        $seen = [];

        foreach ($messages as $msg) {
            if (!is_array($msg) || stripos((string) ($msg['tip'] ?? ''), 'recipisa') === false) {
                continue;
            }
            // The certificate may cover several CIFs; keep only this company's messages
            $msgCif = (string) ($msg['cif'] ?? '');
            if ($msgCif !== '' && $msgCif !== $cif) {
                continue;
            }
            $details = self::parseDetails((string) ($msg['detalii'] ?? ''));
            if ($details === null || ($year !== null && $details['year'] !== $year)) {
                continue;
            }
            $type = DeclarationType::tryFrom(strtolower($details['type']));
            if ($type === null) {
                continue;
            }

            $downloadId = $msg['id_descarcare'] ?? $msg['id'] ?? null;
            $key = sprintf('%s_%d_%d', $type->value, $details['year'], $details['month']);
            if (array_key_exists($key, $seen)) {
                if ($downloadId && $seen[$key] !== null) {
                    $recipisas[] = ['declarationId' => $seen[$key], 'downloadId' => (string) $downloadId];
                }
                continue;
            }

            $anaf = [
                'anafMessageId' => $msg['id'] ?? null,
                'registrationNumber' => $details['registrationNumber'] ?? null,
                'anafCreatedAt' => $msg['data_creare'] ?? null,
                'anafIdSolicitare' => $msg['id_solicitare'] ?? null,
            ];
            $existing = $this->declarationRepository->findByPeriod($company, $type, $details['year'], $details['month']);
            $target = null;

            foreach ($existing as $declaration) {
                if (in_array($declaration->getStatus(), self::FILED, true)) {
                    $target = $declaration;
                    break;
                }
            }

            if ($target !== null) {
                if ($target->getStatus() !== DeclarationStatus::ACCEPTED) {
                    $target->setStatus(DeclarationStatus::ACCEPTED);
                    $target->setMetadata(array_merge($target->getMetadata() ?? [], ['syncedFromAnaf' => true], $anaf));
                    $updated++;
                }
            } elseif ($this->onlyNotSent($existing)) {
                $target = new TaxDeclaration();
                $target->setCompany($company);
                $target->setType($type);
                $target->setYear($details['year']);
                $target->setMonth($details['month']);
                $target->setPeriodType($type->periodType());
                $target->setStatus(DeclarationStatus::ACCEPTED);
                $target->setMetadata(['source' => 'anaf_sync'] + $anaf);
                $this->entityManager->persist($target);
                $this->entityManager->flush();
                $created++;
            }

            $seen[$key] = $target !== null ? (string) $target->getId() : null;
            if ($target !== null && $downloadId && $target->getRecipisaPath() === null) {
                $recipisas[] = ['declarationId' => (string) $target->getId(), 'downloadId' => (string) $downloadId];
            }
        }

        $this->entityManager->flush();

        return ['created' => $created, 'updated' => $updated, 'recipisas' => $recipisas];
    }

    /**
     * "recipisa pentru CIF 12345678, tip D300, numar_inregistrare INTERNT-1-2026/26-01-2026, perioada raportare 12.2025"
     *
     * @return array{type: string, year: int, month: int, registrationNumber?: string}|null
     */
    public static function parseDetails(string $details): ?array
    {
        if (!preg_match('/tip\s+([DS]\d+)/i', $details, $m)) {
            return null;
        }
        $result = ['type' => strtoupper($m[1])];

        if (preg_match('/perioada\s+raportare\s+(\d{1,2})\.(\d{4})/i', $details, $m)) {
            $result['month'] = (int) $m[1];
            $result['year'] = (int) $m[2];
        } elseif (preg_match('/perioada\s+raportare\s+(\d{4})/i', $details, $m)) {
            $result['year'] = (int) $m[1];
            $result['month'] = 1;
        } else {
            return null;
        }

        if (preg_match('/numar_inregistrare\s+([^,]+)/i', $details, $m)) {
            $result['registrationNumber'] = trim($m[1]);
        }

        return $result;
    }

    /**
     * True when no row exists for the period, or only drafts: a rejected, failed or queued row is
     * left alone, because the recipisa in the listing may be the one of that very filing.
     *
     * @param TaxDeclaration[] $existing
     */
    private function onlyNotSent(array $existing): bool
    {
        foreach ($existing as $declaration) {
            if (!in_array($declaration->getStatus(), self::NOT_SENT, true)) {
                return false;
            }
        }

        return true;
    }
}
