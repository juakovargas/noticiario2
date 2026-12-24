<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bulletin_types', function (Blueprint $table): void {
            $table->boolean('requires_approval')->default(true)->after('default_auto_extract_sources');
        });
    }

    public function down(): void
    {
        Schema::table('bulletin_types', function (Blueprint $table): void {
            $table->dropColumn('requires_approval');
        });
    }
};
