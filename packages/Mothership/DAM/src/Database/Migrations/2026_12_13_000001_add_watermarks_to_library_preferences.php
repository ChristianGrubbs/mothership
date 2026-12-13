<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dam_library_preferences', function (Blueprint $table): void {
            $table->json('watermarks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dam_library_preferences', function (Blueprint $table): void {
            $table->dropColumn('watermarks');
        });
    }
};
