<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Small key/value facts written by cron (cron_heartbeat_at, last_verified_backup_at).
        Schema::create('system_status', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->string('value')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->enum('status', ['running', 'verified', 'failed'])->default('running')->index();
            $table->string('file')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->char('plaintext_sha256', 64)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('system_status');
    }
};
