<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Catalogue of accelerators. Rows are created automatically the first
        // time the desktop app reports a run for a new accelerator key.
        Schema::create('accelerators', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();      // stable id from the desktop app, e.g. "zorvian-data-mapper"
            $table->string('name', 150);
            $table->string('category', 100)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accelerators');
    }
};
