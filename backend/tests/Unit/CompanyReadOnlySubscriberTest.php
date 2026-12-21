<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Company;
use App\EventSubscriber\CompanyReadOnlySubscriber;
use App\Security\OrganizationContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class CompanyReadOnlySubscriberTest extends TestCase
{
    private function dispatch(string $method, string $path): void
    {
        $company = $this->createMock(Company::class);
        $company->method('isReadOnly')->willReturn(true);
        $context = $this->createMock(OrganizationContext::class);
        $context->method('resolveCompany')->willReturn($company);

        $request = Request::create($path, $method);
        $event = new ControllerEvent(
            $this->createMock(HttpKernelInterface::class),
            static fn () => null,
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        (new CompanyReadOnlySubscriber($context))->onKernelController($event);
    }

    public function testBlocksWritesOnAReadOnlyCompany(): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->dispatch('POST', '/api/v1/clients');
    }

    public function testMarkingANotificationReadIsAllowed(): void
    {
        $this->dispatch('PATCH', '/api/v1/notifications/0192f6a0-0000-7000-8000-000000000000/read');
        $this->addToAssertionCount(1);
    }

    public function testMarkingAllNotificationsReadIsAllowed(): void
    {
        $this->dispatch('POST', '/api/v1/notifications/read-all');
        $this->addToAssertionCount(1);
    }
}
