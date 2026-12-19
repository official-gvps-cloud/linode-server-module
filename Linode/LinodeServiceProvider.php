<?php

namespace Modules\Servers\Linode;

use Illuminate\Support\ServiceProvider;

class LinodeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadRoutesFrom(__DIR__.'/routes.php');
    }
}
