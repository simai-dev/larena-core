<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Larena\Core\Starter\ScopeBaselineInstaller;

/**
 * An installation whose main site has no data scope gets it by the step a new one takes (ScopeBaselineInstaller). A site
 * that has one keeps it; an installation without a main site yet, and one whose root is no site, change nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $app = Container::getInstance();
        if ($app->bound(ScopeBaselineInstaller::class)) {
            $app->make(ScopeBaselineInstaller::class)->nameDataScope();
        }
    }

    public function down(): void
    {
        // The name stays: data may be stored under it already.
    }
};
