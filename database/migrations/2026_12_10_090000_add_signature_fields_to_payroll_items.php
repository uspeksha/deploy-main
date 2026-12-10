<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_items', function (Blueprint $table) {
            $table->string('signature_path')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->string('signature_sha256', 64)->nullable();
            $table->text('signature_acknowledgment')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payroll_items', function (Blueprint $table) {
            $table->dropColumn([
                'signature_path',
                'signed_at',
                'signature_sha256',
                'signature_acknowledgment',
            ]);
        });
    }
};
