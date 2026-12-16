<?php

namespace App\Tests\Api;

use App\Entity\Company;
use App\Entity\TaxDeclaration;
use App\Enum\DeclarationStatus;
use App\Enum\DeclarationType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * GET /api/v1/declarations/overview: the calendar obligations matched with the declarations in
 * Storno, the rejected filings still open, the chip counts and the list paged by reporting period.
 * Everything happens in 2031 so the declarations other tests leave behind do not interfere.
 */
class DeclarationOverviewTest extends ApiTestCase
{
    private const YEAR = 2031;

    public function testOverviewReconcilesTheCalendarWithTheDeclarations(): void
    {
        $this->login();
        $companyId = $this->getFirstCompanyId();
        $h = ['X-Company' => $companyId];

        // A monthly VAT payer with employees and a quarterly income tax
        $this->apiPatch('/api/v1/companies/' . $companyId, ['vatPayer' => true, 'vatPeriod' => 'monthly', 'incomeTaxPeriod' => 'quarterly', 'hasEmployees' => true], $h);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $em = $this->em();
        $company = $em->getRepository(Company::class)->find($companyId);
        self::assertInstanceOf(Company::class, $company);
        $spvBefore = $company->getSpvDocumentsSyncedAt();
        $em->getConnection()->executeStatement('DELETE FROM tax_declaration WHERE company_id = ? AND year = ?', [$companyId, self::YEAR]);

        $ids = [];
        // October 2031, reported in November
        $ids['d300Oct'] = $this->declaration($company, DeclarationType::D300, 10, 'monthly', DeclarationStatus::DRAFT, '2031-11-02');
        $ids['d112Oct'] = $this->declaration($company, DeclarationType::D112, 10, 'monthly', DeclarationStatus::PROCESSING, '2031-11-03');
        // A quarterly SAF-T for Q4 must not count as the monthly SAF-T for October
        $ids['d406Q4'] = $this->declaration($company, DeclarationType::D406, 10, 'quarterly', DeclarationStatus::ACCEPTED, '2031-11-04');
        // September and Q3, reported in October
        $ids['d300Sep'] = $this->declaration($company, DeclarationType::D300, 9, 'monthly', DeclarationStatus::ACCEPTED, '2031-10-10');
        $ids['d112Sep'] = $this->declaration($company, DeclarationType::D112, 9, 'monthly', DeclarationStatus::PROCESSING, '2031-10-10');
        $ids['d394SepRejected'] = $this->declaration($company, DeclarationType::D394, 9, 'monthly', DeclarationStatus::REJECTED, '2031-10-20');
        $ids['d394SepAccepted'] = $this->declaration($company, DeclarationType::D394, 9, 'monthly', DeclarationStatus::ACCEPTED, '2031-10-25');
        $ids['d100Q3Rejected'] = $this->declaration($company, DeclarationType::D100, 9, 'quarterly', DeclarationStatus::REJECTED, '2031-10-21');
        $ids['d100Q3Correction'] = $this->declaration($company, DeclarationType::D100, 9, 'quarterly', DeclarationStatus::DRAFT, '2031-10-28');
        $company->setSpvDocumentsSyncedAt(new \DateTimeImmutable('2031-11-19 08:14:00'));
        $em->flush();

        try {
            $res = $this->apiGet('/api/v1/declarations/overview?from=2031-11-20&days=14&year=2031&limit=2', $h);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), json_encode($res));
            foreach (['dueNext', 'rejected', 'spv', 'counts', 'groups', 'page', 'limit', 'totalPeriods'] as $key) {
                self::assertArrayHasKey($key, $res);
            }
            self::assertSame(['from' => '2031-11-20', 'days' => 14], array_intersect_key($res['dueNext'], ['from' => 1, 'days' => 1]));
            self::assertStringStartsWith('2031-11-19T08:14:00', $res['spv']['lastCheckedAt']);

            $due = [];
            foreach ($res['dueNext']['items'] as $item) {
                foreach (['code', 'label', 'dueDate', 'daysLeft', 'period', 'appliesBecause', 'declarationType', 'status', 'state', 'declarationId', 'declarationStatus'] as $field) {
                    self::assertArrayHasKey($field, $item);
                }
                $due[$item['code'] . ' ' . ($item['period']['month'] ?? 'Q' . ($item['period']['quarter'] ?? '-'))] = $item;
            }

            self::assertSame('draft', $due['D300 10']['state'] ?? null, json_encode(array_keys($due)));
            self::assertSame($ids['d300Oct'], $due['D300 10']['declarationId']);
            // The calendar calls a declaration still processing "filed"; the reconciliation does not
            self::assertSame('processing', $due['D112 10']['state']);
            self::assertSame('filed', $due['D112 10']['status']);
            self::assertSame('missing', $due['D394 10']['state']);
            self::assertNull($due['D394 10']['declarationId']);
            self::assertSame('missing', $due['D406 10']['state'], 'a quarterly SAF-T is not the monthly one');
            // Past due but a correction is in progress: still listed, as a draft
            self::assertSame('draft', $due['D100 Q3']['state'] ?? null);
            self::assertSame($ids['d100Q3Correction'], $due['D100 Q3']['declarationId']);
            self::assertLessThan(0, $due['D100 Q3']['daysLeft']);
            // Past due and accepted or at ANAF: gone
            self::assertArrayNotHasKey('D300 9', $due);
            self::assertArrayNotHasKey('D394 9', $due);
            self::assertArrayNotHasKey('D112 9', $due);

            // Rejected: the D100 is open (only a draft followed it), the D394 was accepted later
            $rejected = array_column($res['rejected'], null, 'id');
            self::assertArrayHasKey($ids['d100Q3Rejected'], $rejected);
            self::assertArrayNotHasKey($ids['d394SepRejected'], $rejected);
            $d100 = $rejected[$ids['d100Q3Rejected']];
            self::assertSame('d100', $d100['type']);
            self::assertSame(['kind' => 'quarterly', 'year' => 2031, 'quarter' => 3, 'endMonth' => 9], $d100['period']);
            self::assertSame(['id' => $ids['d100Q3Correction'], 'status' => 'draft'], $d100['followUp']);
            self::assertNotNull($d100['rejectedAt']);
            self::assertSame('2031-10-27', $d100['dueDate'], '25 Oct 2031 is a Saturday');

            self::assertSame(['all' => 9, 'draft' => 2, 'processing' => 2, 'rejected' => 2, 'accepted' => 3], $res['counts']);

            // Grouped by the month the period ends, newest first, two periods per page
            self::assertSame(3, $res['totalPeriods']);
            self::assertSame([[2031, 12], [2031, 10]], array_map(static fn (array $g) => [$g['year'], $g['month']], $res['groups']));
            [$dec, $oct] = $res['groups'];
            self::assertSame([$ids['d406Q4']], array_column($dec['items'], 'id'));
            self::assertSame('quarterly', $dec['items'][0]['period']['kind']);
            self::assertSame(4, $dec['items'][0]['period']['quarter']);
            self::assertContains('D406', $dec['expected']['missing']);
            self::assertSame(0, $dec['expected']['found']);

            self::assertEqualsCanonicalizing([$ids['d300Oct'], $ids['d112Oct']], array_column($oct['items'], 'id'));
            self::assertSame(['total' => 4, 'found' => 2, 'rejected' => 0], array_intersect_key($oct['expected'], ['total' => 1, 'found' => 1, 'rejected' => 1]));
            self::assertEqualsCanonicalizing(['D394', 'D406'], $oct['expected']['missing']);
            $row = $oct['items'][0];
            foreach (['id', 'type', 'status', 'year', 'month', 'periodType', 'submittedAt', 'period', 'dueDate', 'filedAt', 'registrationNumber', 'uploadIndex', 'hasRecipisa', 'rejectedAt'] as $field) {
                self::assertArrayHasKey($field, $row);
            }

            // The next page holds the whole September group
            $next = $this->apiGet('/api/v1/declarations/overview?from=2031-11-20&year=2031&limit=2&page=2', $h);
            self::assertCount(1, $next['groups']);
            self::assertSame(9, $next['groups'][0]['month']);
            self::assertCount(6, $next['groups'][0]['items']);
            self::assertSame(['total' => 5, 'found' => 4, 'rejected' => 0, 'missing' => ['D406']], $next['groups'][0]['expected']);

            // The state chip filters the list but not the counts
            $onlyRejected = $this->apiGet('/api/v1/declarations/overview?from=2031-11-20&year=2031&state=rejected', $h);
            self::assertSame(1, $onlyRejected['totalPeriods']);
            self::assertEqualsCanonicalizing([$ids['d394SepRejected'], $ids['d100Q3Rejected']], array_column($onlyRejected['groups'][0]['items'], 'id'));
            self::assertSame(9, $onlyRejected['counts']['all']);

            // The form filter narrows the list, the counts and the expected obligations
            $d300 = $this->apiGet('/api/v1/declarations/overview?from=2031-11-20&year=2031&type=d300', $h);
            self::assertSame(2, $d300['counts']['all']);
            self::assertSame(['total' => 1, 'found' => 1, 'rejected' => 0, 'missing' => []], $d300['groups'][0]['expected']);

            // The list endpoint keeps its shape
            $list = $this->apiGet('/api/v1/declarations?year=2031&limit=20', $h);
            self::assertSame(['items', 'total', 'page', 'limit'], array_keys($list));
            self::assertSame(9, $list['total']);
            self::assertArrayNotHasKey('period', $list['items'][0]);
        } finally {
            $em = $this->em();
            $em->getConnection()->executeStatement('DELETE FROM tax_declaration WHERE company_id = ? AND year = ?', [$companyId, self::YEAR]);
            $em->getConnection()->executeStatement('UPDATE company SET spv_documents_synced_at = ? WHERE id = ?', [$spvBefore?->format('Y-m-d H:i:s'), $companyId]);
        }
    }

    public function testSpvIsNullWhenNeverCheckedAndParametersAreValidated(): void
    {
        $this->login();
        $companyId = $this->getFirstCompanyId();
        $h = ['X-Company' => $companyId];
        $conn = $this->em()->getConnection();
        $before = $conn->fetchOne('SELECT spv_documents_synced_at FROM company WHERE id = ?', [$companyId]);
        $conn->executeStatement('UPDATE company SET spv_documents_synced_at = NULL WHERE id = ?', [$companyId]);
        try {
            $res = $this->apiGet('/api/v1/declarations/overview', $h);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), json_encode($res));
            self::assertNull($res['spv']);
            self::assertSame(14, $res['dueNext']['days']);
        } finally {
            $conn->executeStatement('UPDATE company SET spv_documents_synced_at = ? WHERE id = ?', [$before ?: null, $companyId]);
        }

        foreach (['state=sent', 'type=d999', 'days=0', 'from=2031-02-30', 'year=1999'] as $query) {
            $this->apiGet('/api/v1/declarations/overview?' . $query, $h);
            self::assertSame(400, $this->client->getResponse()->getStatusCode(), $query);
        }
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine.orm.entity_manager');
    }

    private function declaration(Company $company, DeclarationType $type, int $month, string $periodType, DeclarationStatus $status, string $createdAt): string
    {
        $declaration = new TaxDeclaration();
        $declaration->setCompany($company);
        $declaration->setType($type);
        $declaration->setYear(self::YEAR);
        $declaration->setMonth($month);
        $declaration->setPeriodType($periodType);
        $declaration->setStatus($status);
        $declaration->setCreatedAt(new \DateTimeImmutable($createdAt));
        $this->em()->persist($declaration);

        return $declaration->getId()->toRfc4122();
    }
}
