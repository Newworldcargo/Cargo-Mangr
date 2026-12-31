<?php

namespace App\Providers;

use Nwidart\Modules\Laravel\LaravelFileRepository;

final class BootstrapModuleRepository extends LaravelFileRepository
{
    private ?array $bootModules = null;

    public function scan()
    {
        if ($this->app->isBooted()) {
            $this->bootModules = null;

            return parent::scan();
        }

        return $this->bootModules ??= parent::scan();
    }
}
