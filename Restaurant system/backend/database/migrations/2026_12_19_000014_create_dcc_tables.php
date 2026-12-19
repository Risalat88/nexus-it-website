<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dcc_keys', function (Blueprint $table) {
            $table->id();
            $table->string('key_id', 32)->unique();
            $table->string('client', 80)->index();
            $table->text('secret'); // Crypt-encrypted with APP_KEY; HMAC needs the raw secret, so it cannot be a one-way hash
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
        });

        Schema::create('dcc_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('key_id', 64)->nullable()->index();
            $table->string('ip', 45)->nullable();
            $table->string('method', 8);
            $table->string('path', 255);
            $table->unsignedSmallInteger('status');
            $table->string('outcome', 255);
            $table->char('body_sha256', 64);
            $table->char('prev_hash', 64);
            $table->char('hash', 64)->unique();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dcc_audit_logs');
        Schema::dropIfExists('dcc_keys');
    }
};
