<?php

namespace App\Controller\Api\V1;

use App\Entity\User;
use App\Security\OrganizationContext;
use App\Service\LicenseManager;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/notification-preferences')]
class NotificationPreferenceController extends AbstractController
{
    public const EVENT_TYPES = [
        'invoice.validated',
        'invoice.rejected',
        'invoice.due_soon',
        'invoice.due_today',
        'invoice.overdue',
        'proforma.expiring_soon',
        'proforma.expired',
        'sync.error',
        'efactura.new_documents',
        'spv.document_received',
        'spv.new_documents',
        'spv.unpaid_balance',
        'token.expiring_soon',
        'token.refresh_failed',
        'token.missing',
        'fiscal.deadline',
        'declaration.draft_ready',
        'declaration.payment_due',
        'declaration.accepted',
        'declaration.rejected',
        'declaration.retry_exhausted',
        'partner.status_changed',
        'expiry.due',
        'export_ready',
        'report.monthly_summary',
        'backup_ready',
        'restore_completed',
    ];

    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly EntityManagerInterface $entityManager,
        private readonly OrganizationContext $organizationContext,
        private readonly LicenseManager $licenseManager,
    ) {}

    #[Route('', methods: ['GET'])]
    public function index(): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        $data = [];
        foreach (self::EVENT_TYPES as $eventType) {
            $pref = $this->notificationService->getUserPreference($user, $eventType);
            $data[] = [
                'eventType' => $pref->getEventType(),
                'emailEnabled' => $pref->isEmailEnabled(),
                'inAppEnabled' => $pref->isInAppEnabled(),
                'pushEnabled' => $pref->isPushEnabled(),
                'telegramEnabled' => $pref->isTelegramEnabled(),
                'whatsappEnabled' => $pref->isWhatsappEnabled(),
                'smsEnabled' => $pref->isSmsEnabled(),
            ];
        }

        return $this->json(['data' => $data]);
    }

    #[Route('', methods: ['PUT'])]
    public function update(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        $payload = json_decode($request->getContent(), true);
        $preferences = $payload['preferences'] ?? [];

        if (!is_array($preferences)) {
            return $this->json(['error' => 'Invalid payload.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // SMS / WhatsApp cost money per message: only allow enabling them when
        // the user has a phone number on file and the organization is on a paid plan.
        if ($this->requestsPhoneChannel($preferences) && !$this->canUsePhoneChannels($user)) {
            return $this->json([
                'error' => 'SMS and WhatsApp notifications require a phone number on your profile and a paid plan.',
                'code' => 'PHONE_CHANNEL_UNAVAILABLE',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        foreach ($preferences as $item) {
            $eventType = $item['eventType'] ?? null;
            if (!$eventType || !in_array($eventType, self::EVENT_TYPES, true)) {
                continue;
            }

            $pref = $this->notificationService->getUserPreference($user, $eventType);

            if (isset($item['emailEnabled'])) {
                $pref->setEmailEnabled((bool) $item['emailEnabled']);
            }
            if (isset($item['inAppEnabled'])) {
                $pref->setInAppEnabled((bool) $item['inAppEnabled']);
            }
            if (isset($item['pushEnabled'])) {
                $pref->setPushEnabled((bool) $item['pushEnabled']);
            }
            if (isset($item['telegramEnabled'])) {
                $pref->setTelegramEnabled((bool) $item['telegramEnabled']);
            }
            if (isset($item['whatsappEnabled'])) {
                $pref->setWhatsappEnabled((bool) $item['whatsappEnabled']);
            }
            if (isset($item['smsEnabled'])) {
                $pref->setSmsEnabled((bool) $item['smsEnabled']);
            }
        }

        $this->entityManager->flush();

        // Return full updated list
        $data = [];
        foreach (self::EVENT_TYPES as $eventType) {
            $pref = $this->notificationService->getUserPreference($user, $eventType);
            $data[] = [
                'eventType' => $pref->getEventType(),
                'emailEnabled' => $pref->isEmailEnabled(),
                'inAppEnabled' => $pref->isInAppEnabled(),
                'pushEnabled' => $pref->isPushEnabled(),
                'telegramEnabled' => $pref->isTelegramEnabled(),
                'whatsappEnabled' => $pref->isWhatsappEnabled(),
                'smsEnabled' => $pref->isSmsEnabled(),
            ];
        }

        return $this->json(['data' => $data]);
    }

    private function requestsPhoneChannel(array $preferences): bool
    {
        foreach ($preferences as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (!empty($item['smsEnabled']) || !empty($item['whatsappEnabled'])) {
                return true;
            }
        }

        return false;
    }

    private function canUsePhoneChannels(User $user): bool
    {
        if (trim((string) $user->getPhone()) === '') {
            return false;
        }

        $org = $this->organizationContext->getOrganization();
        if (!$org) {
            return false;
        }

        $plan = $this->licenseManager->getEffectivePlan($org);

        return !in_array($plan, [LicenseManager::PLAN_FREEMIUM, LicenseManager::PLAN_EXPIRED], true);
    }
}
