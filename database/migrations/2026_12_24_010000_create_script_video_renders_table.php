<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('script_video_renders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('script_id')->constrained('scripts')->cascadeOnDelete();
            $table->foreignId('script_audio_render_id')->nullable()->constrained('script_audio_renders')->nullOnDelete();
            $table->string('status')->default('pending')->index();
            $table->string('format', 20)->default('vertical');
            $table->string('video_path')->nullable();
            $table->string('video_disk')->default('public');
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->json('images')->nullable();
            $table->text('error_message')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('script_video_renders');
    }
};
