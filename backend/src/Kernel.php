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
            // A container compiled before this parameter existed is still in use between a code
            // pull and the cache rebuild, so its absence must not stop the boot.
            $container = $this->getContainer();
            $key = $container->hasParameter('app.column_secret_key') ? $container->getParameter('app.column_secret_key') : null;
            ColumnSecret::configure(\is_string($key) ? $key : null);

            SafeError::setLogger(static fn () => $container->has('app.error_logger') ? $container->get('app.error_logger') : null);
        }
    }
}
