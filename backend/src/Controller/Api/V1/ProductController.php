<?php

namespace App\Controller\Api\V1;

use App\Http\SafeError;
use App\Entity\Product;
use App\Manager\ProductManager;
use App\Repository\CompanyRepository;
use App\Repository\ProductAliasRepository;
use App\Repository\ProductCategoryRepository;
use App\Repository\ProductRepository;
use App\Service\Export\SagaXmlExportService;
use App\Service\Insights\ProductInsightsService;
use App\Service\Product\ProductAliasService;
use App\Constants\Pagination;
use App\Security\OrganizationContext;
use App\Security\Permission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

#[Route('/api/v1/products')]
class ProductController extends AbstractController
{
    public function __construct(
        private readonly ProductManager $productManager,
        private readonly OrganizationContext $organizationContext,
        private readonly CompanyRepository $companyRepository,
        private readonly ProductRepository $productRepository,
        private readonly ProductCategoryRepository $productCategoryRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly SagaXmlExportService $sagaXmlExportService,
        private readonly ProductInsightsService $productInsights,
        private readonly ProductAliasRepository $productAliasRepository,
        private readonly ProductAliasService $productAliasService,
    ) {}

    #[Route('', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::PRODUCT_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $page = $request->query->getInt('page', 1);
        $limit = Pagination::clamp($request->query->getInt('limit', Pagination::DEFAULT_LIMIT));
        $search = $request->query->get('search');
        $filters = [
            'sort'       => $request->query->get('sort'),
            'type'       => $request->query->get('type'),
            'status'     => $request->query->get('status'),
            'usage'      => $request->query->get('usage'),
            'categoryId' => $request->query->get('categoryId'),
            'source'     => $request->query->get('source'),
            'unused'     => $request->query->getBoolean('unused'),
        ];

        $paginator = $this->productManager->list($company, $page, $limit, $search, $filters);
        $products = array_values(iterator_to_array($paginator));

        $payload = [
            'data' => $products,
            'total' => count($paginator),
            'page' => $page,
            'limit' => $limit,
        ];
        // Asked for by the list page only, so other clients do not pay for the extra queries.
        if ($request->query->getBoolean('withSummary')) {
            $payload['counts'] = $this->productInsights->catalogCounts($company);
            $payload['lastInvoiced'] = $this->organizationContext->hasPermission(Permission::INVOICE_VIEW)
                ? $this->productInsights->lastInvoiced($company, array_map(static fn (Product $p): string => $p->getId()->toRfc4122(), $products))
                : new \stdClass();
            // How many invoice line texts each product of the page carries, for those with more than one.
            $payload['nameVariants'] = $this->productAliasRepository->countsFor(array_map(static fn (Product $p): string => $p->getId()->toRfc4122(), $products)) ?: new \stdClass();
        }

        $response = $this->json($payload, context: ['groups' => ['product:list']]);
        $response->setMaxAge(30);
        $response->setPrivate();
        $response->setVary(['X-Company', 'Authorization']);

        return $response;
    }

    #[Route('/export/csv', methods: ['GET'])]
    public function exportCsv(Request $request, \App\Repository\Export\PartyExportQueries $exportQueries, \App\Service\Export\StreamedExportFactory $streamedExport, \App\Service\Export\ExportPlanGate $exportPlanGate): Response
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::PRODUCT_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        if ($planRefusal = $exportPlanGate->refusal($company)) {
            return $planRefusal;
        }

        // Read in batches and streamed, so the number of products does not bound the export.
        $products = \App\Service\Export\StreamedExportFactory::prime($exportQueries->iterateProducts($company));
        $rows = (static function () use ($products): \Generator {
            foreach ($products as $product) {
                yield [
                    $product->getName(),
                    $product->getCode(),
                    $product->getDescription(),
                    $product->getUnitOfMeasure(),
                    $product->getDefaultPrice(),
                    $product->getCurrency(),
                    $product->getVatRate(),
                    $product->getVatCategoryCode(),
                    $product->isService() ? 'Da' : 'Nu',
                    $product->isActive() ? 'Da' : 'Nu',
                    $product->getUsage(),
                    $product->getNcCode(),
                    $product->getCpvCode(),
                ];
            }
        })();

        return $streamedExport->csv(
            sprintf('produse-%s.csv', date('Y-m-d')),
            ['Denumire', 'Cod', 'Descriere', 'UM', 'Pret', 'Moneda', 'Cota TVA', 'Categorie TVA', 'Serviciu', 'Activ', 'Utilizare', 'Cod NC', 'Cod CPV'],
            $rows,
        );
    }

    #[Route('/export/saga-xml', methods: ['GET'])]
    public function exportSagaXml(Request $request, \App\Repository\Export\PartyExportQueries $exportQueries, \App\Service\Export\StreamedExportFactory $streamedExport, \App\Service\Export\ExportPlanGate $exportPlanGate): Response
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::PRODUCT_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        if ($planRefusal = $exportPlanGate->refusal($company)) {
            return $planRefusal;
        }

        $products = \App\Service\Export\StreamedExportFactory::prime($exportQueries->iterateProducts($company));

        return $streamedExport->xml(
            sprintf('ART_%s.xml', date('Y-m-d')),
            fn () => $this->sagaXmlExportService->streamProductsXml($products),
        );
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->organizationContext->hasPermission(Permission::PRODUCT_CREATE)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);

        $errors = [];
        $name = trim($data['name'] ?? '');
        if (!$name) {
            $errors[] = ['key' => 'name', 'message' => 'Denumirea articolului trebuie completata.'];
        }
        if (empty($data['unitOfMeasure'])) {
            $errors[] = ['key' => 'unitOfMeasure', 'message' => 'Alege o unitate de masura valida.'];
        }
        if (!isset($data['vatRate']) || $data['vatRate'] === '') {
            $errors[] = ['key' => 'vatRate', 'message' => 'Cota TVA trebuie selectata.'];
        }
        if (!isset($data['defaultPrice']) || $data['defaultPrice'] === '') {
            $errors[] = ['key' => 'defaultPrice', 'message' => 'Completeaza pretul.'];
        }
        if ($errors) {
            return $this->json(['errors' => $errors], Response::HTTP_BAD_REQUEST);
        }

        $product = new Product();
        $product->setCompany($company);
        $product->setName($name);
        $product->setSource('manual');

        if (isset($data['code'])) {
            $product->setCode($data['code']);
        }
        if (isset($data['description'])) {
            $product->setDescription($data['description']);
        }
        if (isset($data['unitOfMeasure'])) {
            $product->setUnitOfMeasure($data['unitOfMeasure']);
        }
        if (isset($data['defaultPrice'])) {
            $product->setDefaultPrice((string) $data['defaultPrice']);
        }
        if (isset($data['currency'])) {
            $product->setCurrency($data['currency']);
        }
        if (isset($data['vatRate'])) {
            $product->setVatRate((string) $data['vatRate']);
        }
        if (isset($data['vatCategoryCode'])) {
            $product->setVatCategoryCode($data['vatCategoryCode']);
        }
        if (isset($data['isService'])) {
            $product->setIsService((bool) $data['isService']);
        }
        if (isset($data['usage'])) {
            $product->setUsage($data['usage']);
        }
        if (array_key_exists('ncCode', $data)) {
            $product->setNcCode($data['ncCode'] ?: null);
        }
        if (array_key_exists('cpvCode', $data)) {
            $product->setCpvCode($data['cpvCode'] ?: null);
        }
        if (array_key_exists('color', $data)) {
            $product->setColor($this->normalizeColor($data['color']));
        }
        if (array_key_exists('categoryId', $data)) {
            $product->setCategory($this->resolveCategory($data['categoryId'], $company));
        }
        if (array_key_exists('sgrAmount', $data)) {
            $product->setSgrAmount($this->normalizeSgrAmount($data['sgrAmount']));
        }

        $this->entityManager->persist($product);
        $this->entityManager->flush();

        return $this->json($product, Response::HTTP_CREATED, context: ['groups' => ['product:detail']]);
    }

    #[Route('/bulk-delete', methods: ['POST'])]
    public function bulkDelete(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $ids = $data['ids'] ?? [];

        if (!is_array($ids) || count($ids) === 0 || count($ids) > 100) {
            return $this->json(['error' => 'Provide between 1 and 100 IDs.'], Response::HTTP_BAD_REQUEST);
        }

        $deleted = 0;
        $errors = [];

        foreach ($ids as $id) {
            try {
                $product = $this->productRepository->find(Uuid::fromString($id));
                if (!$product) {
                    $errors[] = ['id' => $id, 'error' => 'Product not found.'];
                    continue;
                }
                $this->denyAccessUnlessGranted('PRODUCT_DELETE', $product);
                $product->softDelete();
                $deleted++;
            } catch (\Throwable $e) {
                $errors[] = ['id' => $id, 'error' => SafeError::message($e)];
            }
        }

        $this->entityManager->flush();

        return $this->json(['deleted' => $deleted, 'errors' => $errors]);
    }

    #[Route('/{uuid}', methods: ['GET'])]
    public function show(string $uuid): JsonResponse
    {
        $product = $this->productRepository->find(Uuid::fromString($uuid));
        if (!$product) {
            return $this->json(['error' => 'Product not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('PRODUCT_VIEW', $product);

        return $this->json($product, context: ['groups' => ['product:detail']]);
    }

    #[Route('/{uuid}', methods: ['PATCH'])]
    public function update(string $uuid, Request $request): JsonResponse
    {
        $product = $this->productRepository->find(Uuid::fromString($uuid));
        if (!$product) {
            return $this->json(['error' => 'Product not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('PRODUCT_EDIT', $product);

        $data = json_decode($request->getContent(), true);

        if (isset($data['name'])) {
            if ($data['name'] !== $product->getName()) {
                // A name the user chose is never replaced by a matcher.
                $product->setAutoNamed(false);
            }
            $product->setName($data['name']);
        }
        if (array_key_exists('code', $data)) {
            $product->setCode($data['code']);
        }
        if (array_key_exists('description', $data)) {
            $product->setDescription($data['description']);
        }
        if (isset($data['unitOfMeasure'])) {
            $product->setUnitOfMeasure($data['unitOfMeasure']);
        }
        if (isset($data['defaultPrice'])) {
            $product->setDefaultPrice((string) $data['defaultPrice']);
        }
        if (isset($data['currency'])) {
            $product->setCurrency($data['currency']);
        }
        if (isset($data['vatRate'])) {
            $product->setVatRate((string) $data['vatRate']);
        }
        if (isset($data['vatCategoryCode'])) {
            $product->setVatCategoryCode($data['vatCategoryCode']);
        }
        if (isset($data['isService'])) {
            $product->setIsService((bool) $data['isService']);
        }
        if (isset($data['isActive'])) {
            $product->setIsActive((bool) $data['isActive']);
        }
        if (isset($data['usage'])) {
            $product->setUsage($data['usage']);
        }
        if (array_key_exists('ncCode', $data)) {
            $product->setNcCode($data['ncCode'] ?: null);
        }
        if (array_key_exists('cpvCode', $data)) {
            $product->setCpvCode($data['cpvCode'] ?: null);
        }
        if (array_key_exists('color', $data)) {
            $product->setColor($this->normalizeColor($data['color']));
        }
        if (array_key_exists('categoryId', $data)) {
            $product->setCategory($this->resolveCategory($data['categoryId'], $product->getCompany()));
        }
        if (array_key_exists('sgrAmount', $data)) {
            $product->setSgrAmount($this->normalizeSgrAmount($data['sgrAmount']));
        }

        $this->entityManager->flush();

        return $this->json($product, context: ['groups' => ['product:detail']]);
    }

    private function normalizeColor(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        // Accept "#RRGGBB" or "RRGGBB"; normalize to lowercase #RRGGBB.
        if (preg_match('/^#?([0-9a-fA-F]{6})$/', $trimmed, $m) === 1) {
            return '#' . strtolower($m[1]);
        }
        return null;
    }

    private function resolveCategory(mixed $value, ?\App\Entity\Company $company): ?\App\Entity\ProductCategory
    {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || !$company) return null;
        try {
            $category = $this->productCategoryRepository->find(Uuid::fromString($value));
        } catch (\Throwable) {
            return null;
        }
        if (!$category) return null;
        if ($category->getCompany()?->getId()->toRfc4122() !== $company->getId()->toRfc4122()) {
            return null;
        }
        return $category;
    }

    private function normalizeSgrAmount(mixed $value): ?string
    {
        if ($value === null || $value === '') return null;
        if (!is_numeric($value)) return null;
        $f = (float) $value;
        if ($f < 0 || $f > 999.99) return null;
        return number_format($f, 2, '.', '');
    }

    /** What the company sold and bought under this product in the last 12 months. */
    #[Route('/{uuid}/insights', methods: ['GET'])]
    public function insights(string $uuid): JsonResponse
    {
        $product = $this->findForInsights($uuid);
        if ($product instanceof JsonResponse) {
            return $product;
        }

        return $this->json($this->productInsights->forProduct($product->getCompany(), $product));
    }

    /** The invoice lines linked to this product, newest first. */
    #[Route('/{uuid}/lines', methods: ['GET'])]
    public function lines(string $uuid, Request $request): JsonResponse
    {
        $product = $this->findForInsights($uuid);
        if ($product instanceof JsonResponse) {
            return $product;
        }

        $direction = $request->query->get('direction');

        return $this->json($this->productInsights->lines(
            $product->getCompany(),
            $product,
            max(1, $request->query->getInt('page', 1)),
            Pagination::clamp($request->query->getInt('limit', Pagination::DEFAULT_LIMIT)),
            in_array($direction, ['outgoing', 'incoming'], true) ? $direction : null,
            trim((string) $request->query->get('search', '')) ?: null,
        ));
    }

    /** Figures taken from invoices need the right to see invoices, on top of the product. */
    private function findForInsights(string $uuid): Product|JsonResponse
    {
        $product = Uuid::isValid($uuid) ? $this->productRepository->find(Uuid::fromString($uuid)) : null;
        if (!$product || $product->getCompany() === null) {
            return $this->json(['error' => 'Product not found.'], Response::HTTP_NOT_FOUND);
        }
        $this->denyAccessUnlessGranted('PRODUCT_VIEW', $product);
        if (!$this->organizationContext->hasPermission(Permission::INVOICE_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        return $product;
    }

    /** The invoice line texts grouped under this product, with their line counts. */
    #[Route('/{uuid}/aliases', methods: ['GET'])]
    public function aliases(string $uuid): JsonResponse
    {
        $product = Uuid::isValid($uuid) ? $this->productRepository->find(Uuid::fromString($uuid)) : null;
        if (!$product) {
            return $this->json(['error' => 'Product not found.'], Response::HTTP_NOT_FOUND);
        }
        $this->denyAccessUnlessGranted('PRODUCT_VIEW', $product);

        return $this->json(['data' => $this->productAliasRepository->variantsOf($product)]);
    }

    /** Moves the lines with one text of this product to a new product that keeps that text. */
    #[Route('/{uuid}/aliases/{aliasId}/split', methods: ['POST'])]
    public function splitAlias(string $uuid, string $aliasId): JsonResponse
    {
        $product = Uuid::isValid($uuid) ? $this->productRepository->find(Uuid::fromString($uuid)) : null;
        if (!$product) {
            return $this->json(['error' => 'Product not found.'], Response::HTTP_NOT_FOUND);
        }
        $this->denyAccessUnlessGranted('PRODUCT_EDIT', $product);

        $alias = Uuid::isValid($aliasId) ? $this->productAliasRepository->find(Uuid::fromString($aliasId)) : null;
        if (!$alias || !$alias->getProduct()->getId()->equals($product->getId())) {
            return $this->json(['error' => 'Alias not found.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $result = $this->productAliasService->split($product, $alias);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json([
            'product' => $result['product'],
            'movedLines' => $result['movedLines'],
        ], Response::HTTP_CREATED, context: ['groups' => ['product:detail']]);
    }

    #[Route('/{uuid}/usage', methods: ['GET'])]
    public function usage(string $uuid): JsonResponse
    {
        $product = $this->productRepository->find(Uuid::fromString($uuid));
        if (!$product) {
            return $this->json(['error' => 'Product not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('PRODUCT_VIEW', $product);

        return $this->json($this->getProductUsage($product));
    }

    #[Route('/{uuid}', methods: ['DELETE'])]
    public function delete(string $uuid): JsonResponse
    {
        $product = $this->productRepository->find(Uuid::fromString($uuid));
        if (!$product) {
            return $this->json(['error' => 'Product not found.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted('PRODUCT_DELETE', $product);

        $product->softDelete();
        $this->entityManager->flush();

        return $this->json(null, Response::HTTP_NO_CONTENT);
    }

    private function getProductUsage(Product $product): array
    {
        $conn = $this->entityManager->getConnection();
        // The id columns are char(36), so the binary form never matched a row.
        $productId = $product->getId()->toRfc4122();

        $invoiceCount = (int) $conn->fetchOne(
            'SELECT COUNT(DISTINCT il.invoice_id) FROM invoice_line il WHERE il.product_id = ?',
            [$productId]
        );
        $proformaCount = (int) $conn->fetchOne(
            'SELECT COUNT(DISTINCT pl.proforma_invoice_id) FROM proforma_invoice_line pl WHERE pl.product_id = ?',
            [$productId]
        );
        $recurringCount = (int) $conn->fetchOne(
            'SELECT COUNT(DISTINCT rl.recurring_invoice_id) FROM recurring_invoice_line rl WHERE rl.product_id = ?',
            [$productId]
        );

        return [
            'invoices' => $invoiceCount,
            'proformaInvoices' => $proformaCount,
            'recurringInvoices' => $recurringCount,
            'total' => $invoiceCount + $proformaCount + $recurringCount,
        ];
    }

    private function resolveCompany(Request $request): ?\App\Entity\Company
    {
        return $this->organizationContext->resolveCompany($request);
    }
}
