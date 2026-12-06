<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per accelerator run reported by the desktop app.
        Schema::create('accelerator_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('accelerator_id')->constrained()->cascadeOnDelete();

            // Id the desktop app generated for the run. Unique per user so a
            // batch that is re-sent after a network failure is not counted twice.
            $table->string('client_run_id', 64);

            $table->enum('status', ['completed', 'failed', 'cancelled'])->default('completed');
            $table->dateTime('started_at');
            $table->unsignedInteger('duration_ms')->nullable();

            $table->unsignedInteger('files_count')->default(1);
            $table->unsignedBigInteger('bytes_processed')->default(0);
            $table->string('input_file_name')->nullable();
            $table->string('output_file_name')->nullable();

            $table->string('accelerator_version', 32)->nullable();
            $table->string('app_version', 32)->nullable();
            $table->string('mac_address', 50)->nullable();

            $table->timestamps();

            $table->unique(['user_id', 'client_run_id']);
            $table->index(['user_id', 'started_at']);
            $table->index(['accelerator_id', 'started_at']);
            $table->index('started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accelerator_runs');
    }
};
