<?php

declare(strict_types=1);

namespace App\Service\Product;

use App\Entity\Company;
use App\Entity\Product;

/**
 * Finds the product for an invoice line that the caller could not place by product id or by
 * code, and creates one when none fits. Used by every path that turns lines into products
 * (invoice create and update, the e-Factura sync). It never changes or clears a code a product
 * has; a product without one may get an automatic code (ProductAutoCoder).
 *
 * One implementation (GroupingProductMatcher); the interface lets unit tests replace it.
 *
 * Implementations never flush: the caller persists the invoice and flushes when it is ready.
 * Two lines with the same text and unit resolved in one unit of work get the same product.
 */
interface ProductMatcherInterface
{
    /**
     * @param callable(Product): void $prepare fills price, VAT and source of a product this call creates
     */
    public function resolve(Company $company, ProductLine $line, callable $prepare): ProductMatch;
}
