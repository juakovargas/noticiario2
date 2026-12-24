<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The main language stays in bulletin_types.language_id. These are the extra ones.
        Schema::create('bulletin_type_language', function (Blueprint $table): void {
            $table->foreignId('bulletin_type_id')->constrained('bulletin_types')->cascadeOnDelete();
            $table->foreignId('language_id')->constrained('languages')->cascadeOnDelete();
            $table->primary(['bulletin_type_id', 'language_id']);
        });

        Schema::table('bulletin_prompt_runs', function (Blueprint $table): void {
            $table->foreignId('language_id')->nullable()->after('bulletin_type_id')->constrained('languages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bulletin_prompt_runs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('language_id');
        });

        Schema::dropIfExists('bulletin_type_language');
    }
};
