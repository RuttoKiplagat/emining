<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'phone')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('phone', 30)->nullable()->after('email');
            });
        }

        if (! Schema::hasTable('notification_templates')) {
            Schema::create('notification_templates', function (Blueprint $table) {
                $table->id();
                $table->string('code', 80)->unique();
                $table->string('name', 150);
                $table->string('category', 50)->default('system');
                $table->string('severity', 20)->default('info');
                $table->string('title_template', 255);
                $table->text('body_template');
                $table->string('email_subject_template', 255)->nullable();
                $table->text('email_body_template')->nullable();
                $table->string('sms_template', 480)->nullable();
                $table->json('default_channels')->nullable();
                $table->json('allowed_variables')->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('is_system')->default(false);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['category', 'is_active'], 'idx_s9_ntpl_cat_active');
            });
        }

        if (! Schema::hasTable('notification_preferences')) {
            Schema::create('notification_preferences', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('category', 50);
                $table->boolean('in_app_enabled')->default(true);
                $table->boolean('email_enabled')->default(false);
                $table->boolean('sms_enabled')->default(false);
                $table->timestamps();

                $table->unique(['user_id', 'category'], 'uniq_s9_notif_pref_user_cat');
            });
        }

        if (! Schema::hasTable('announcements')) {
            Schema::create('announcements', function (Blueprint $table) {
                $table->id();
                $table->string('title', 200);
                $table->text('body');
                $table->string('category', 50)->default('system');
                $table->string('severity', 20)->default('info');
                $table->string('target_scope', 30)->default('all'); // all | roles | department | program | class_group
                $table->json('target_ids')->nullable();
                $table->json('channels')->nullable();
                $table->string('action_url', 255)->nullable();
                $table->string('status', 20)->default('draft'); // draft | published | archived
                $table->boolean('is_pinned')->default(false);
                $table->timestamp('published_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedInteger('recipients_count')->default(0);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['status', 'expires_at'], 'idx_s9_ann_status_exp');
            });
        }

        if (! Schema::hasTable('notification_deliveries')) {
            Schema::create('notification_deliveries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->char('notification_id', 36)->nullable();
                $table->foreignId('announcement_id')->nullable()->constrained('announcements')->nullOnDelete();
                $table->string('template_code', 80)->nullable();
                $table->string('channel', 20); // database | mail | sms
                $table->string('recipient_address', 255)->nullable();
                $table->string('subject', 255)->nullable();
                $table->string('payload_preview', 500)->nullable();
                $table->string('status', 20)->default('sent'); // queued | sent | failed | skipped
                $table->string('provider', 60)->nullable();
                $table->text('error_message')->nullable();
                $table->unsignedSmallInteger('attempts')->default(1);
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('last_attempted_at')->nullable();
                $table->timestamps();

                $table->index(['status', 'channel', 'created_at'], 'idx_s9_ndel_status_ch');
                $table->index(['user_id', 'created_at'], 'idx_s9_ndel_user');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('announcements');
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('notification_templates');

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'phone')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('phone');
            });
        }
    }
};
