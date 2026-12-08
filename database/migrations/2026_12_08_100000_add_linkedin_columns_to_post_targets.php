<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('post_targets', function (Blueprint $table) {
            // A LinkedIn document's title (SM-013).
            $table->string('title')->nullable();
            // The LinkedIn version's own approval: what was approved, when and by whom (spec §7.3).
            $table->string('approved_fingerprint')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('approved_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('post_targets', function (Blueprint $table) {
            $table->dropColumn(['title', 'approved_fingerprint', 'approved_at', 'approved_by']);
        });
    }
};
