<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A space's reading visibility and profile (stage «Э1», core TZ core.scope_model): who reads its published pages
 * (public, signed_in, members; none is members) and the solution that presents it (documentation for Docara).
 * Empty for every other scope.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('larena_core_scopes', static function (Blueprint $table): void {
            $table->string('reading', 16)->nullable();
            $table->string('profile', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('larena_core_scopes', static function (Blueprint $table): void {
            $table->dropColumn(['reading', 'profile']);
        });
    }
};
