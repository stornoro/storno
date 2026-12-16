<?php

declare(strict_types=1);

namespace App\Service\Product;

use App\Entity\Company;
use App\Entity\Product;
use App\Entity\ProductAlias;
use App\Repository\ProductAliasRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Puts a line on the product whose texts differ from it only by the billed period, so a monthly
 * subscription stays one product however its supplier dates the line.
 *
 * Order for a line the caller could not place by product id or by code:
 * 1. an alias with exactly this text and unit (this is what keeps a split in place);
 * 2. a product named exactly like the text (products that predate the aliases);
 * 3. a product whose texts under the same skeleton all compare as the same product
 *    (ProductNameNormalizer::compare), with at least one sure match;
 * 4. a new product named after the text.
 * Steps 2 to 4 record the text as an alias. A product a matcher named is renamed to the common
 * text when a second text joins it; a name the user set is kept. In step 3 a product whose code
 * differs from the line's code is never chosen. When an incoming line is the second text of a
 * product without a code that has never been on an outgoing document, ProductAutoCoder gives
 * it one; no other step touches a code.
 *
 * At most three queries per line: the exact alias, the candidate aliases and the candidate
 * products. Never flushes;
 * texts and products created earlier in the same unit of work are found through
 * ProductAliasService, so two lines of one invoice with the same text get one product.
 */
final class GroupingProductMatcher implements ProductMatcherInterface
{
    private const CANDIDATE_LIMIT = 300;
    private const PRODUCT_LIMIT = 50;

    /** @var array<int, true> products given to an outgoing line in this unit of work, by object id */
    private array $sold = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ProductAliasRepository $aliasRepository,
        private readonly ProductAliasService $aliases,
        private readonly ProductNameNormalizer $names,
        private readonly ProductAutoCoder $autoCoder,
    ) {
    }

    public function resolve(Company $company, ProductLine $line, callable $prepare): ProductMatch
    {
        $name = $line->name();
        $unit = $line->unitOfMeasure;
        $hints = LineHints::fromLine($line);

        $alias = $this->aliases->find($company, $name, $unit);
        if ($alias !== null) {
            $alias->touch();

            return $this->found($alias->getProduct(), $line, false);
        }

        $key = $this->names->matchKey($name);
        $keys = array_values(array_unique([$key, ...$this->names->prefixKeys($name)]));
        $prefix = $this->names->mayBeTruncated($name) ? $key : null;

        /** @var array<string, array{product: Product, names: array<string, true>}> $candidates */
        $candidates = [];
        $add = static function (Product $product, string $text) use (&$candidates): void {
            $id = $product->getId()->toRfc4122();
            $candidates[$id] ??= ['product' => $product, 'names' => []];
            $candidates[$id]['names'][$text] = true;
        };
        foreach ([...$this->aliasRepository->findByKeys($company, $unit, $keys, $prefix, self::CANDIDATE_LIMIT), ...$this->aliases->pending($company, $unit)] as $a) {
            if (!$a->isLocked() && !$a->getProduct()->isDeleted() && $this->comparable($a->getName(), $keys, $prefix)) {
                $add($a->getProduct(), $a->getName());
            }
        }

        $exact = null;
        foreach ($this->productCandidates($company, $unit, $name, $keys, $prefix) as $product) {
            if (mb_strtolower($product->getName()) === mb_strtolower($name)) {
                $exact ??= $product;
            }
            if ($this->comparable($product->getName(), $keys, $prefix)) {
                $add($product, $product->getName());
            }
        }
        if ($exact !== null) {
            $this->aliases->assign($company, $exact, $name, $unit, $key, ProductAlias::ORIGIN_RULE);

            return $this->found($exact, $line, false);
        }

        $best = null;
        $bestStrong = 0;
        foreach ($candidates as $candidate) {
            $code = $candidate['product']->getCode();
            if ($line->code !== null && $code !== null && $code !== '' && strcasecmp($code, $line->code) !== 0) {
                continue;
            }
            $strong = 0;
            foreach (array_keys($candidate['names']) as $other) {
                $verdict = $this->names->compare($name, (string) $other, $hints);
                if ($verdict === ProductNameNormalizer::APART) {
                    continue 2;
                }
                if ($verdict !== ProductNameNormalizer::WEAK) {
                    ++$strong;
                }
            }
            if ($strong > $bestStrong) {
                $best = $candidate;
                $bestStrong = $strong;
            }
        }

        if ($best !== null) {
            $product = $best['product'];
            $this->aliases->assign($company, $product, $name, $unit, $key, ProductAlias::ORIGIN_RULE);
            if ($product->isAutoNamed()) {
                // Cut from the texts the product already has, so their spelling and case stay;
                // the product's own name first when it is one of them.
                $known = array_map('strval', array_keys($best['names']));
                usort($known, static fn (string $a, string $b): int => ($b === $product->getName()) <=> ($a === $product->getName()));
                $display = $this->names->displayName([...$known, $name]);
                if ($display !== '' && !$this->names->sameText($display, (string) $product->getName())) {
                    $product->setName($display);
                }
            }
            // A second text joined: a product only ever bought gets a code of its own.
            if ($line->incoming && !isset($this->sold[spl_object_id($product)]) && $this->autoCoder->eligible($product)
                && !$this->autoCoder->hasOutgoingLines($product->getId()->toRfc4122())) {
                $this->autoCoder->assign($product);
            }

            return $this->found($product, $line, false);
        }

        $product = new Product();
        $product->setCompany($company);
        $product->setName($name);
        $product->setUnitOfMeasure($unit);
        $product->setMatchKey($key);
        $product->setAutoNamed(true);
        $prepare($product);
        $this->entityManager->persist($product);
        $this->aliases->assign($company, $product, $name, $unit, $key, ProductAlias::ORIGIN_RULE);

        return $this->found($product, $line, true);
    }

    /** Remembers products put on an outgoing line in this unit of work, which never get an automatic code. */
    private function found(Product $product, ProductLine $line, bool $created): ProductMatch
    {
        if (!$line->incoming) {
            if (count($this->sold) > 5000) {
                $this->sold = [];
            }
            $this->sold[spl_object_id($product)] = true;
        }

        return new ProductMatch($product, $created);
    }

    /** The text has one of the keys, or is a longer or shorter form of a text cut at its end. */
    private function comparable(string $text, array $keys, ?string $prefix): bool
    {
        $key = $this->names->matchKey($text);
        if (in_array($key, $keys, true) || ($prefix !== null && str_starts_with($key, $prefix))) {
            return true;
        }

        return array_intersect($this->names->prefixKeys($text), $keys) !== [];
    }

    /** @return list<Product> */
    private function productCandidates(Company $company, string $unit, string $name, array $keys, ?string $prefix): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(Product::class, 'p')
            ->where('p.company = :c AND p.unitOfMeasure = :u')
            ->setParameter('c', $company)
            ->setParameter('u', $unit)
            ->setParameter('name', $name)
            ->setParameter('keys', $keys)
            ->setMaxResults(self::PRODUCT_LIMIT);
        $or = 'p.name = :name OR p.matchKey IN (:keys)';
        if ($prefix !== null) {
            $or .= ' OR p.matchKey LIKE :prefix';
            $qb->setParameter('prefix', addcslashes($prefix, '%_\\') . '%');
        }

        return $qb->andWhere($or)->getQuery()->getResult();
    }
}
