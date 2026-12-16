<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\ProductGroupingSuggestion;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * GET /products/grouping-suggestions, and accept and dismiss on one suggestion.
 */
class ProductGroupingSuggestionTest extends ApiTestCase
{
    private string $companyId;
    private string $tag;
    /** @var list<string> */
    private array $products = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->login();
        $this->companyId = $this->getFirstCompanyId();
        $this->tag = 'sug' . random_int(100000000, 999999999);
    }

    protected function tearDown(): void
    {
        $conn = $this->conn();
        $conn->executeStatement('DELETE FROM product_grouping_suggestion WHERE company_id = ? AND proposed_name LIKE ?', [$this->companyId, '%' . $this->tag . '%']);
        foreach ($this->products as $id) {
            $conn->executeStatement('DELETE FROM product_alias WHERE product_id = ?', [$id]);
            $conn->executeStatement('DELETE FROM product WHERE id = ?', [$id]);
        }
        parent::tearDown();
    }

    private function conn(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function headers(): array
    {
        return ['X-Company' => $this->companyId];
    }

    private function product(string $name, ?string $code = null, bool $autoNamed = true): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->conn()->executeStatement(
            "INSERT INTO product (id, company_id, name, code, unit_of_measure, default_price, currency, vat_rate, vat_category_code, is_service, is_active, `usage`, source, auto_named, created_at)
             VALUES (?, ?, ?, ?, 'luna', '10.00', 'RON', '21.00', 'S', 1, 1, 'both', 'anaf_sync', ?, NOW())",
            [$id, $this->companyId, $name . ' ' . $this->tag, $code, $autoNamed ? 1 : 0],
        );
        $this->products[] = $id;

        return $id;
    }

    /** @param list<string> $ids */
    private function suggestion(array $ids, string $name, float $confidence = 0.85, string $checks = ''): string
    {
        $id = Uuid::v7()->toRfc4122();
        $sorted = ProductGroupingSuggestion::normalizeIds($ids);
        $this->conn()->executeStatement(
            "INSERT INTO product_grouping_suggestion (id, company_id, set_hash, product_ids, proposed_name, confidence, reason, not_applied_reason, origin, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 'Same subscription.', ?, 'ai', 'open', NOW())",
            [$id, $this->companyId, ProductGroupingSuggestion::hashOf($ids), json_encode($sorted), $name . ' ' . $this->tag, $confidence, $checks],
        );

        return $id;
    }

    private function suggestionStatus(string $id): string
    {
        return (string) $this->conn()->fetchOne('SELECT status FROM product_grouping_suggestion WHERE id = ?', [$id]);
    }

    public function testListAcceptDismiss(): void
    {
        $a = $this->product('Abonament TV vechi');
        $b = $this->product('Abonament TV nou');
        $merge = $this->suggestion([$a, $b], 'Abonament TV');
        $c = $this->product('Servicii IT');
        $d = $this->product('Servicii IT lunare');
        $differ = $this->suggestion([$c, $d], 'Servicii IT', 0.99, "units: buc, luna\nsplit: \"Servicii IT lunare\"");
        $e = $this->product('Toner', 'T-1');
        $f = $this->product('Toner XL', 'T-2');
        $coded = $this->suggestion([$e, $f], 'Toner');

        $list = $this->apiGet('/api/v1/products/grouping-suggestions', $this->headers());
        $this->assertResponseIsSuccessful();
        $mine = array_column(array_filter($list['data'], fn (array $s): bool => str_contains($s['proposedName'], $this->tag)), null, 'id');
        self::assertCount(3, $mine);
        self::assertSame(0.85, $mine[$merge]['confidence']);
        self::assertSame([], $mine[$merge]['checks']);
        self::assertSame([['code' => 'units', 'detail' => 'buc, luna'], ['code' => 'split', 'detail' => '"Servicii IT lunare"']], $mine[$differ]['checks']);
        // No failed check first, then by confidence: the 0.85 ones without checks come before the 0.99 one with checks.
        $order = array_keys($mine);
        self::assertSame($differ, end($order));
        self::assertEqualsCanonicalizing([$a, $b], array_column($mine[$merge]['products'], 'id'));
        self::assertSame(['id', 'name', 'code', 'unitOfMeasure'], array_keys($mine[$merge]['products'][0]));

        $accepted = $this->apiPost("/api/v1/products/grouping-suggestions/$merge/accept", [], $this->headers());
        $this->assertResponseIsSuccessful();
        self::assertContains($accepted['productId'], [$a, $b]);
        self::assertSame('Abonament TV ' . $this->tag, $accepted['name'], 'the survivor was named by the matcher, so it takes the proposed name');
        self::assertSame('accepted', $this->suggestionStatus($merge));
        $deleted = $this->conn()->fetchFirstColumn('SELECT id FROM product WHERE id IN (?, ?) AND deleted_at IS NOT NULL', [$a, $b]);
        self::assertCount(1, $deleted);

        $this->apiPost("/api/v1/products/grouping-suggestions/$differ/dismiss", [], $this->headers());
        $this->assertResponseIsSuccessful();
        self::assertSame('dismissed', $this->suggestionStatus($differ));
        $this->apiPost("/api/v1/products/grouping-suggestions/$differ/accept", [], $this->headers());
        $this->assertResponseStatusCodeSame(409);

        // Different codes can never be merged, even by the user.
        $error = $this->apiPost("/api/v1/products/grouping-suggestions/$coded/accept", [], $this->headers());
        $this->assertResponseStatusCodeSame(422);
        self::assertStringContainsString('different codes', $error['error']);
        self::assertSame('open', $this->suggestionStatus($coded));
        self::assertSame(0, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM product WHERE id IN (?, ?) AND deleted_at IS NOT NULL', [$e, $f]));

        $list = $this->apiGet('/api/v1/products/grouping-suggestions', $this->headers());
        $ids = array_column($list['data'], 'id');
        self::assertNotContains($merge, $ids);
        self::assertNotContains($differ, $ids);
        self::assertContains($coded, $ids);

        $this->apiPost('/api/v1/products/grouping-suggestions/' . Uuid::v7()->toRfc4122() . '/dismiss', [], $this->headers());
        $this->assertResponseStatusCodeSame(404);
    }

    public function testDismissedSetIsNotProposedAgain(): void
    {
        $a = $this->product('Chirie birou');
        $b = $this->product('Chirie depozit');
        $c = $this->product('Chirie spatiu');
        $id = $this->suggestion([$a, $b], 'Chirie');
        $this->apiPost("/api/v1/products/grouping-suggestions/$id/dismiss", [], $this->headers());
        $this->assertResponseIsSuccessful();

        $company = static::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->getRepository(\App\Entity\Company::class)->find(Uuid::fromString($this->companyId));
        $lines = [];
        $counts = static::getContainer()->get(\App\Service\Product\Ai\ProductAiApplier::class)->apply($company, [
            'groups' => [['productIds' => [$a, $b, $c], 'name' => 'Chirie ' . $this->tag, 'confidence' => 0.99, 'reason' => 'x']],
            'categories' => [],
        ], false, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        self::assertSame(1, $counts['rejected']);
        self::assertStringContainsString('the user said', implode("\n", $lines));
        self::assertSame(0, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM product WHERE id IN (?, ?, ?) AND deleted_at IS NOT NULL', [$a, $b, $c]));
    }

    public function testListNeedsACompany(): void
    {
        $this->apiGet('/api/v1/products/grouping-suggestions', ['X-Company' => Uuid::v7()->toRfc4122()]);
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
    }
}
