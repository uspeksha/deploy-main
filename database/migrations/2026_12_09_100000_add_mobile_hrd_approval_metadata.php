<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('absensis', function (Blueprint $table) {
            $table->string('hrd_approval_status', 30)->nullable()->index();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('approval_logs', function (Blueprint $table) {
            $table->string('status_before', 30)->nullable();
            $table->string('status_after', 30)->nullable();
            $table->json('details')->nullable();
        });

        Schema::table('attendance_corrections', function (Blueprint $table) {
            $table->timestamp('approved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_corrections', function (Blueprint $table) {
            $table->dropColumn('approved_at');
        });

        Schema::table('approval_logs', function (Blueprint $table) {
            $table->dropColumn(['status_before', 'status_after', 'details']);
        });

        Schema::table('absensis', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropIndex(['hrd_approval_status']);
            $table->dropColumn('hrd_approval_status');
        });
    }
};
