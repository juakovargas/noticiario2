<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bulletin_types', function (Blueprint $table): void {
            $table->boolean('auto_generate_video')->default(false)->after('requires_approval');
            $table->string('video_format', 20)->default('vertical')->after('auto_generate_video');
        });
    }

    public function down(): void
    {
        Schema::table('bulletin_types', function (Blueprint $table): void {
            $table->dropColumn(['auto_generate_video', 'video_format']);
        });
    }
};
