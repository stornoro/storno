<?php

namespace App\Controller\Api\V1;

use App\Entity\User;
use App\Message\ProcessTelemetryBatchMessage;
use App\Service\Telemetry\InstanceReportCollector;
use App\Service\Telemetry\InstanceTokenMismatchException;
use App\Service\Telemetry\TelemetrySignature;
use App\Service\Telemetry\InstanceReportValidator;
use App\Service\Telemetry\InstanceTelemetry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/telemetry')]
class TelemetryController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly InstanceTelemetry $instanceTelemetry,
    ) {}

    private const MAX_REPORT_BYTES = 16384;

    /**
     * Daily report of a self-hosted install, counts only. Public: the instance id is the only identity.
     */
    #[Route('/instances', methods: ['POST'])]
    public function storeInstanceReport(
        Request $request,
        RateLimiterFactory $telemetryInstanceLimiter,
        InstanceReportValidator $validator,
        InstanceReportCollector $collector,
    ): JsonResponse {
        $limiter = $telemetryInstanceLimiter->create($request->getClientIp());
        if (!$limiter->consume()->isAccepted()) {
            return $this->json(['error' => 'Too many requests.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        if (!$this->instanceTelemetry->isEnabled()) {
            return $this->json(['status' => 'accepted'], Response::HTTP_ACCEPTED);
        }

        $body = $request->getContent();
        if (strlen($body) > self::MAX_REPORT_BYTES) {
            return $this->json(['error' => 'Body is larger than 16 KB.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        try {
            $report = $validator->validate($body);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        try {
            $token = $collector->collect(
                $report,
                $request->getClientIp(),
                $request->headers->get(TelemetrySignature::HEADER_FINGERPRINT),
                $request->headers->get(TelemetrySignature::HEADER_SIGNATURE),
                $body,
            );
        } catch (InstanceTokenMismatchException) {
            return $this->json(['error' => 'Instance token mismatch.'], Response::HTTP_FORBIDDEN);
        }

        return $this->json($token === null ? ['status' => 'accepted'] : ['status' => 'accepted', 'token' => $token], Response::HTTP_ACCEPTED);
    }

    #[Route('', methods: ['POST'])]
    public function store(Request $request): JsonResponse
    {
        if (!$this->instanceTelemetry->isEnabled()) {
            return $this->json(['status' => 'accepted'], Response::HTTP_ACCEPTED);
        }

        /** @var User $user */
        $user = $this->getUser();

        $data = json_decode($request->getContent(), true);
        if (!$data || !is_array($data['events'] ?? null) || empty($data['events'])) {
            return $this->json(['error' => 'Missing or empty events array.'], Response::HTTP_BAD_REQUEST);
        }

        if (count($data['events']) > 100) {
            return $this->json(['error' => 'Maximum 100 events per batch.'], Response::HTTP_BAD_REQUEST);
        }

        $companyId = $request->headers->get('X-Company');

        $this->messageBus->dispatch(new ProcessTelemetryBatchMessage(
            userId: $user->getId()->toRfc4122(),
            companyId: $companyId,
            events: $data['events'],
            platform: $data['platform'] ?? 'unknown',
            appVersion: $data['app_version'] ?? null,
        ));

        return $this->json(['status' => 'accepted'], Response::HTTP_ACCEPTED);
    }
}
