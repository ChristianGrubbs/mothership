<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dam_collections', function (Blueprint $table) {
            $table->dateTime('selection_prune_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('dam_collections', function (Blueprint $table) {
            $table->dropIndex(['selection_prune_at']);
            $table->dropColumn('selection_prune_at');
        });
    }
};
