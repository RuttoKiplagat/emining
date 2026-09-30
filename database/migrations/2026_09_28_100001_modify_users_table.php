<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 100)->unique()->after('id');
            $table->string('email')->nullable()->change();
            $table->string('name')->nullable()->change();
            
            $table->boolean('is_active')->default(true)->after('password');
            $table->timestamp('locked_until')->nullable()->after('is_active');
            $table->unsignedTinyInteger('failed_login_attempts')->default(0)->after('locked_until');
            $table->timestamp('last_login_at')->nullable()->after('failed_login_attempts');
            $table->string('last_login_ip', 45)->nullable()->after('last_login_at');
            $table->timestamp('password_changed_at')->nullable()->after('last_login_ip');
            $table->boolean('must_change_password')->default(false)->after('password_changed_at');
            
            $table->softDeletes();
            
            $table->index('is_active');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['is_active']);
            $table->dropSoftDeletes();
            
            $table->dropColumn([
                'username',
                'is_active',
                'locked_until',
                'failed_login_attempts',
                'last_login_at',
                'last_login_ip',
                'password_changed_at',
                'must_change_password'
            ]);
            
            $table->string('email')->nullable(false)->change();
            $table->string('name')->nullable(false)->change();
        });
    }
};
