<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A brand's websites and each site's own key for its post receiver (SM-012, tracker #47).
        Schema::create('websites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brand_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('short_name');
            $table->string('address');
            $table->text('key')->nullable();
            $table->timestamp('key_saved_at')->nullable();
            $table->timestamp('last_test_at')->nullable();
            $table->text('last_test_result')->nullable();
            $table->timestamps();
            $table->unique(['brand_id', 'short_name']);
        });

        // Every live Instagram and Facebook post of a brand, read from Meta, whoever made it (#49; #27 reuses it).
        Schema::create('network_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brand_id')->constrained()->cascadeOnDelete();
            $table->string('network');
            $table->string('external_id');
            $table->string('permalink')->nullable();
            $table->timestamp('posted_at')->nullable()->index();
            $table->string('kind');
            $table->text('caption')->nullable();
            $table->text('picture_url')->nullable();
            $table->foreignId('post_target_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('twin_of_id')->nullable()->constrained('network_posts')->nullOnDelete();
            $table->timestamp('gone_at')->nullable();
            $table->text('website_caption')->nullable();
            $table->string('alt')->nullable();
            $table->boolean('ai')->nullable();
            $table->timestamps();
            $table->unique(['network', 'external_id']);
        });

        // One post picked (or unpicked) for one website, and where its sending stands (#48, #50).
        Schema::create('website_picks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_id')->constrained()->cascadeOnDelete();
            $table->foreignId('network_post_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('post_id')->nullable()->constrained()->cascadeOnDelete();
            $table->boolean('wanted')->default(false);
            $table->string('state')->default('off');
            $table->string('sent_fingerprint')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->text('last_error')->nullable();
            $table->boolean('notified')->default(false);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['website_id', 'network_post_id']);
            $table->unique(['website_id', 'post_id']);
        });

        // Website details for a post that is not live yet; copied to its live row when it appears.
        Schema::table('posts', function (Blueprint $table) {
            $table->text('website_caption')->nullable();
            $table->string('website_alt')->nullable();
            $table->boolean('website_ai')->nullable();
        });

        // The Moggies brand's two websites, without keys (the owner pastes each site's key).
        $brand = DB::table('brands')->where('slug', 'moggies-international')->value('id');
        if ($brand !== null) {
            foreach ([
                ['name' => 'moggiesinternational.com', 'short_name' => '.com', 'address' => 'https://moggiesinternational.com'],
                ['name' => 'moggies.in', 'short_name' => 'moggies.in', 'address' => 'https://moggies.in'],
            ] as $site) {
                DB::table('websites')->insertOrIgnore($site + ['brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->dropColumn(['website_caption', 'website_alt', 'website_ai']);
        });
        Schema::dropIfExists('website_picks');
        Schema::dropIfExists('network_posts');
        Schema::dropIfExists('websites');
    }
};
