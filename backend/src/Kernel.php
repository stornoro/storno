<?php

namespace App;

use App\Http\SafeError;
use App\Security\ColumnSecret;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        $booted = $this->booted;
        parent::boot();

        if (!$booted) {
            // Entities seal and open their secret columns through a static codec, so it needs the key
            // before the first entity is hydrated.
            $key = $this->getContainer()->getParameter('app.column_secret_key');
            ColumnSecret::configure(\is_string($key) ? $key : null);

            $container = $this->getContainer();
            SafeError::setLogger(static fn () => $container->has('app.error_logger') ? $container->get('app.error_logger') : null);
        }
    }
}
