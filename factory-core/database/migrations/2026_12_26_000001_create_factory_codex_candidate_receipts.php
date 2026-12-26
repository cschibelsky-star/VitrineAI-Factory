<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('factory_codex_candidate_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('source_mission_id', 36)->unique();
            $table->foreignId('factory_mission_id')->nullable()->unique()->constrained('factory_missions')->restrictOnDelete();
            $table->string('request_sha256', 64);
            $table->string('patch_sha256', 64);
            $table->string('package_sha256', 64);
            $table->longText('package');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factory_codex_candidate_receipts');
    }
};
