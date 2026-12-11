<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * library_save in parts: the finalize job checks the assembled bytes the way a one-request save checks its file
     * (the name's type, an MP4 or MOV's moov index, the sent sha256) before anything is published.
     */
    public function up(): void
    {
        Schema::table('dam_chunk_uploads', function (Blueprint $table) {
            $table->boolean('check_content')->default(false)->after('create_only');
        });
    }

    public function down(): void
    {
        Schema::table('dam_chunk_uploads', function (Blueprint $table) {
            $table->dropColumn('check_content');
        });
    }
};
