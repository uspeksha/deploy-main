<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fcm_devices')) {
            $requiredColumns = [
                'id',
                'user_id',
                'token',
                'token_hash',
                'platform',
                'last_seen_at',
                'created_at',
                'updated_at',
            ];

            if (
                ! Schema::hasColumns('fcm_devices', $requiredColumns)
                || ! Schema::hasIndex('fcm_devices', ['token_hash'], 'unique')
            ) {
                throw new RuntimeException('The existing fcm_devices table does not match the required schema.');
            }

            return;
        }

        Schema::create('fcm_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('token');
            $table->char('token_hash', 64)->unique();
            $table->string('platform', 16);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fcm_devices');
    }
};
