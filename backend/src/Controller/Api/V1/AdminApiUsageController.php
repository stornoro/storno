<?php

namespace App\Controller\Api\V1;

use App\Service\ApiUsage\ApiUsageRecorder;
use App\Service\ApiUsage\ApiUsageReport;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * API usage for the super admin: which routes are called, through which channel, by whom, and
 * which callers hit the rate limit, fail authentication or mostly get errors.
 */
#[Route('/api/v1/admin/api-usage')]
#[IsGranted('ROLE_SUPER_ADMIN')]
class AdminApiUsageController extends AbstractController
{
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    public function __construct(
        private readonly ApiUsageReport $report,
    ) {}

    #[Route('', methods: ['GET'])]
    public function overview(Request $request): JsonResponse
    {
        $channel = $this->oneOf($request, 'channel', ApiUsageRecorder::CHANNELS);
        if ($channel instanceof JsonResponse) {
            return $channel;
        }

        return $this->json($this->report->overview(
            $this->hours($request),
            min(max($request->query->getInt('routes', 50), 1), 500),
            $channel,
        ));
    }

    #[Route('/actors', methods: ['GET'])]
    public function actors(Request $request): JsonResponse
    {
        $type = $this->oneOf($request, 'type', ApiUsageRecorder::ACTOR_TYPES);
        if ($type instanceof JsonResponse) {
            return $type;
        }

        $hours = $this->hours($request);
        $flagged = $request->query->getBoolean('flagged');
        $limit = min(max($request->query->getInt('limit', 50), 1), 200);

        return $this->json([
            'data' => $this->report->actors($hours, $type, $flagged, $limit),
            'hours' => $hours,
            'type' => $type,
            'flagged' => $flagged,
            'limit' => $limit,
            'thresholds' => [
                'authFailures' => ApiUsageReport::AUTH_FAILURES_THRESHOLD,
                'errorRate' => ApiUsageReport::ERROR_RATE_THRESHOLD,
                'errorRateMinHits' => ApiUsageReport::ERROR_RATE_MIN_HITS,
                'highVolumePerHour' => ApiUsageReport::HIGH_VOLUME_PER_HOUR,
            ],
        ]);
    }

    #[Route('/credentials/{id}', methods: ['GET'], requirements: ['id' => self::UUID])]
    public function credential(string $id, Request $request): JsonResponse
    {
        return $this->json($this->report->credential($id, $this->hours($request)));
    }

    /** The routes one caller used. `id` is a UUID, or the IP address when `type` is `ip`. */
    #[Route('/actors/{type}/{id}', methods: ['GET'], requirements: ['type' => 'api_key|oauth|user|ip', 'id' => '[0-9A-Fa-f:.\-]{2,45}'])]
    public function actor(string $type, string $id, Request $request): JsonResponse
    {
        $valid = $type === ApiUsageRecorder::ACTOR_IP
            ? filter_var($id, \FILTER_VALIDATE_IP) !== false
            : preg_match('/^' . self::UUID . '$/', $id) === 1;
        if (!$valid) {
            return $this->json(['error' => 'Invalid id for this caller type.'], Response::HTTP_BAD_REQUEST);
        }

        return $this->json($this->report->actor($type, $id, $this->hours($request)));
    }

    private function hours(Request $request): int
    {
        return ApiUsageReport::clampHours($request->query->getInt('hours', ApiUsageReport::DEFAULT_HOURS));
    }

    /** @param list<string> $allowed */
    private function oneOf(Request $request, string $name, array $allowed): string|JsonResponse|null
    {
        $value = $request->query->get($name);
        if ($value === null || $value === '') {
            return null;
        }
        if (!in_array($value, $allowed, true)) {
            return $this->json([
                'error' => sprintf('Unknown %s. Allowed: %s.', $name, implode(', ', $allowed)),
            ], Response::HTTP_BAD_REQUEST);
        }

        return $value;
    }
}
