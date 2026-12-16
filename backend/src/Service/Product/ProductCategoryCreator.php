<?php

declare(strict_types=1);

namespace App\Service\Product;

use App\Entity\Company;
use App\Entity\ProductCategory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Creates a product category: POST /product-categories and the AI pass both go through here.
 */
class ProductCategoryCreator
{
    public const NAME_LENGTH = 100;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /** Persists and flushes a new category. The name is trimmed and cut to the column length. */
    public function create(Company $company, string $name, ?string $color = null, int $sortOrder = 0): ProductCategory
    {
        $category = new ProductCategory();
        $category->setCompany($company);
        $category->setName(mb_substr(trim($name), 0, self::NAME_LENGTH));
        $category->setColor($color);
        $category->setSortOrder($sortOrder);

        $this->entityManager->persist($category);
        $this->entityManager->flush();

        return $category;
    }

    /** Lower case, no diacritics, single spaces: two names with the same key are one category. */
    public static function matchKey(string $name): string
    {
        $name = mb_strtolower(trim($name));
        $name = strtr($name, ['ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't']);
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($name, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $name = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
            }
        }

        return (string) preg_replace('/\s+/u', ' ', $name);
    }
}
