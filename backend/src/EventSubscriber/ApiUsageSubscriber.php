<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\ApiToken;
use App\Entity\OAuth2AccessToken;
use App\Entity\User;
use App\Service\ApiUsage\ApiUsageRecorder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Counts every request for the admin API usage page. The caller is read while the security
 * token is still set (kernel.response), the counters are written once the response is out
 * (kernel.terminate). API_USAGE_TRACKING=0 turns it off.
 */
class ApiUsageSubscriber implements EventSubscriberInterface
{
    private const ATTRIBUTE = '_api_usage_actor';
    private const MOBILE_PLATFORMS = ['ios', 'android', 'huawei'];

    public function __construct(
        private readonly ApiUsageRecorder $recorder,
        private readonly Security $security,
        #[Autowire('%env(bool:API_USAGE_TRACKING)%')]
        private readonly bool $enabled,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['onResponse', -1024],
            KernelEvents::TERMINATE => ['onTerminate', -1024],
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$this->enabled || !$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $request->attributes->set(self::ATTRIBUTE, $this->resolveActor($request));
    }

    public function onTerminate(TerminateEvent $event): void
    {
        if (!$this->enabled) {
            return;
        }

        $request = $event->getRequest();
        if ($request->getMethod() === Request::METHOD_OPTIONS) {
            return;
        }

        $route = (string) $request->attributes->get('_route', '');
        if ($route === '') {
            $route = ApiUsageRecorder::ROUTE_UNMATCHED;
        } elseif (str_starts_with($route, '_wdt') || str_starts_with($route, '_profiler') || $route === '_preview_error') {
            return;
        }

        $actor = $request->attributes->get(self::ATTRIBUTE);
        if (!is_array($actor)) {
            // An exception before kernel.response (a broken listener, for one) still gets counted.
            $actor = [ApiUsageRecorder::CHANNEL_ANONYMOUS, ApiUsageRecorder::ACTOR_IP, $request->getClientIp() ?? 'unknown'];
        }
        [$channel, $actorType, $actorId] = $actor;

        $startedAt = (float) $request->server->get('REQUEST_TIME_FLOAT', microtime(true));

        $this->recorder->record(
            $route,
            $request->getMethod(),
            $channel,
            $actorType,
            $actorId,
            $event->getResponse()->getStatusCode(),
            (int) round((microtime(true) - $startedAt) * 1000),
            $request->getClientIp(),
        );
    }

    /** @return array{0: string, 1: string, 2: string} channel, actor type, actor id */
    private function resolveActor(Request $request): array
    {
        $apiToken = $request->attributes->get('_api_token');
        if ($apiToken instanceof ApiToken && $apiToken->getId() !== null) {
            return [ApiUsageRecorder::CHANNEL_API_KEY, ApiUsageRecorder::ACTOR_API_KEY, $apiToken->getId()->toRfc4122()];
        }

        $accessToken = $request->attributes->get('_oauth2_access_token');
        if ($accessToken instanceof OAuth2AccessToken && $accessToken->getClient()?->getId() !== null) {
            return [ApiUsageRecorder::CHANNEL_OAUTH, ApiUsageRecorder::ACTOR_OAUTH, $accessToken->getClient()->getId()->toRfc4122()];
        }

        $user = $this->security->getUser();
        if ($user instanceof User && $user->getId() !== null) {
            $platform = strtolower((string) $request->headers->get('X-Platform', ''));
            $channel = in_array($platform, self::MOBILE_PLATFORMS, true)
                ? ApiUsageRecorder::CHANNEL_MOBILE
                : ApiUsageRecorder::CHANNEL_WEB;

            return [$channel, ApiUsageRecorder::ACTOR_USER, $user->getId()->toRfc4122()];
        }

        return [ApiUsageRecorder::CHANNEL_ANONYMOUS, ApiUsageRecorder::ACTOR_IP, $request->getClientIp() ?? 'unknown'];
    }
}
