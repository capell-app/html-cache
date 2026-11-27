<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(TableName::resolve('html_cache_private_route_purges'), function (Blueprint $table): void {
            $table->id();
            $table->text('url');
            $table->string('url_hash', 64)->unique(TableName::namedIndex('html_cache_private_route_purges', 'html_cache_private_route_purges_url_hash_unique'));
            $table->json('tags');
            $table->unsignedInteger('attempts')->default(0);
            // Bumped each time the debt is reopened, so a worker that selected an earlier generation cannot acknowledge it.
            $table->unsignedInteger('generation')->default(0);
            // Set only once the origin artefacts are gone; until then an edge purge would refill from the origin copy.
            $table->dateTime('origin_cleared_at')->nullable();
            $table->dateTime('last_attempted_at')->nullable();
            $table->dateTime('purged_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamps();
            $table->index('last_attempted_at', TableName::namedIndex('html_cache_private_route_purges', 'html_cache_private_route_purges_attempted_index'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('html_cache_private_route_purges'));
    }
};
