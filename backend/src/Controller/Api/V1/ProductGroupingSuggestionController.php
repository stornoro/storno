<?php

declare(strict_types=1);

namespace App\Controller\Api\V1;

use App\Entity\ProductAlias;
use App\Entity\ProductGroupingSuggestion;
use App\Repository\ProductGroupingSuggestionRepository;
use App\Security\OrganizationContext;
use App\Security\Permission;
use App\Service\Product\Ai\ProductAiApplier;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Product sets the AI pass proposed as one product and did not merge on its own. The user merges
 * them (accept) or says they differ (dismiss, remembered so the set is not proposed again).
 */
#[Route('/api/v1/products/grouping-suggestions')]
class ProductGroupingSuggestionController extends AbstractController
{
    public function __construct(
        private readonly OrganizationContext $organizationContext,
        private readonly ProductGroupingSuggestionRepository $repository,
        private readonly ProductAiApplier $applier,
        private readonly EntityManagerInterface $entityManager,
        private readonly Connection $conn,
    ) {
    }

    /** Open suggestions whose products are still at least two active products. */
    #[Route('', methods: ['GET'], priority: 10)]
    public function index(Request $request): JsonResponse
    {
        $company = $this->organizationContext->resolveCompany($request);
        if (!$company) {
            return $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->organizationContext->hasPermission(Permission::PRODUCT_VIEW)) {
            return $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN);
        }

        $suggestions = $this->repository->findOpen($company);
        $ids = array_values(array_unique(array_merge([], ...array_map(static fn (ProductGroupingSuggestion $s): array => $s->getProductIds(), $suggestions))));
        $products = $ids === [] ? [] : $this->conn->fetchAllAssociativeIndexed(
            'SELECT id, name, code, unit_of_measure FROM product WHERE company_id = :c AND deleted_at IS NULL AND id IN (:ids)',
            ['c' => $company->getId()->toRfc4122(), 'ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );

        $data = [];
        foreach ($suggestions as $s) {
            $items = [];
            foreach ($s->getProductIds() as $id) {
                if (isset($products[$id])) {
                    $p = $products[$id];
                    $items[] = ['id' => $id, 'name' => $p['name'], 'code' => $p['code'] !== '' ? $p['code'] : null, 'unitOfMeasure' => $p['unit_of_measure']];
                }
            }
            if (count($items) < 2) {
                continue;
            }
            $data[] = $this->shape($s) + ['products' => $items];
        }

        return $this->json(['data' => $data]);
    }

    /** Merges the products of the suggestion, after checking again what can never be merged. */
    #[Route('/{id}/accept', methods: ['POST'], priority: 10)]
    public function accept(string $id, Request $request): JsonResponse
    {
        [$suggestion, $error] = $this->load($id, $request);
        if ($error) {
            return $error;
        }
        $companyId = $suggestion->getCompany()->getId()->toRfc4122();
        $active = array_map('strval', $this->conn->fetchFirstColumn(
            'SELECT id FROM product WHERE company_id = :c AND deleted_at IS NULL AND id IN (:ids)',
            ['c' => $companyId, 'ids' => $suggestion->getProductIds()],
            ['ids' => ArrayParameterType::STRING],
        ));
        if (count($active) < 2) {
            return $this->json(['error' => 'Fewer than two of these products still exist.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        // A product deleted since the suggestion was made is left out; the rest are checked again.
        if (($why = $this->applier->hardCheck($companyId, $active)) !== null) {
            return $this->json(['error' => 'These products cannot be merged: ' . $why . '.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $result = $this->conn->transactional(function () use ($companyId, $active, $suggestion): array {
                $result = $this->applier->mergeGroup($companyId, $active, $suggestion->getProposedName(), ProductAlias::ORIGIN_MANUAL, true);
                $this->conn->executeStatement(
                    'UPDATE product_grouping_suggestion SET status = :s, decided_at = NOW() WHERE id = :id',
                    ['s' => ProductGroupingSuggestion::STATUS_ACCEPTED, 'id' => $suggestion->getId()->toRfc4122()],
                );

                return $result;
            });
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json([
            'productId' => $result['survivor'],
            'mergedProductIds' => $result['merged'],
            'name' => $result['name'],
            'code' => $result['code'],
        ]);
    }

    /** Records that the products differ. No later run proposes this set, or a set holding it, again. */
    #[Route('/{id}/dismiss', methods: ['POST'], priority: 10)]
    public function dismiss(string $id, Request $request): JsonResponse
    {
        [$suggestion, $error] = $this->load($id, $request);
        if ($error) {
            return $error;
        }
        $suggestion->decide(ProductGroupingSuggestion::STATUS_DISMISSED);
        $this->entityManager->flush();

        return $this->json($this->shape($suggestion));
    }

    /** @return array{0: ?ProductGroupingSuggestion, 1: ?JsonResponse} */
    private function load(string $id, Request $request): array
    {
        $company = $this->organizationContext->resolveCompany($request);
        if (!$company) {
            return [null, $this->json(['error' => 'Company not found.'], Response::HTTP_NOT_FOUND)];
        }
        if (!$this->organizationContext->hasPermission(Permission::PRODUCT_EDIT)) {
            return [null, $this->json(['error' => 'Permission denied.'], Response::HTTP_FORBIDDEN)];
        }
        $suggestion = Uuid::isValid($id) ? $this->repository->find(Uuid::fromString($id)) : null;
        if (!$suggestion || !$suggestion->getCompany()->getId()->equals($company->getId())) {
            return [null, $this->json(['error' => 'Suggestion not found.'], Response::HTTP_NOT_FOUND)];
        }
        if ($suggestion->getStatus() !== ProductGroupingSuggestion::STATUS_OPEN) {
            return [null, $this->json(['error' => 'This suggestion was already decided.'], Response::HTTP_CONFLICT)];
        }

        return [$suggestion, null];
    }

    /** @return array<string, mixed> */
    private function shape(ProductGroupingSuggestion $s): array
    {
        return [
            'id' => $s->getId()->toRfc4122(),
            'proposedName' => $s->getProposedName(),
            'confidence' => $s->getConfidence(),
            'reason' => $s->getReason(),
            'notAppliedReason' => $s->getNotAppliedReason(),
            'origin' => $s->getOrigin(),
            'status' => $s->getStatus(),
            'createdAt' => $s->getCreatedAt()->format(\DATE_ATOM),
        ];
    }
}
