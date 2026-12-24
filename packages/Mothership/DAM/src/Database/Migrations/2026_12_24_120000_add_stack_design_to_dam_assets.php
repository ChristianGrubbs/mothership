<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The one design a stack holds: a short name for the area or view its files show (StackDesign). Null is a stack with
 * no design recorded, which accepts files as before; existing rows stay null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dam_assets', function (Blueprint $table): void {
            $table->string('stack_design', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dam_assets', function (Blueprint $table): void {
            $table->dropColumn('stack_design');
        });
    }
};
