<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('classes', function (Blueprint $table) {
            if (!Schema::hasColumn('classes', 'code')) {
                $table->string('code', 50)->nullable()->unique()->after('id');
            }
            if (!Schema::hasColumn('classes', 'description')) {
                $table->text('description')->nullable()->after('name');
            }
            if (!Schema::hasColumn('classes', 'is_active')) {
                $table->boolean('is_active')->default(true)->after('capacity');
                $table->index('is_active');
            }
        });

        // Backfill any pre-existing classes rows that lack a code without altering other fields
        $missing = DB::table('classes')->whereNull('code')->select('id')->get();
        foreach ($missing as $row) {
            $candidate = 'CLS-' . str_pad((string) $row->id, 4, '0', STR_PAD_LEFT);
            while (DB::table('classes')->where('code', $candidate)->exists()) {
                $candidate .= 'X';
            }
            DB::table('classes')->where('id', $row->id)->update(['code' => $candidate]);
        }
    }

    public function down(): void
    {
        Schema::table('classes', function (Blueprint $table) {
            if (Schema::hasColumn('classes', 'is_active')) {
                $table->dropIndex(['is_active']);
                $table->dropColumn('is_active');
            }
            if (Schema::hasColumn('classes', 'description')) {
                $table->dropColumn('description');
            }
            if (Schema::hasColumn('classes', 'code')) {
                $table->dropUnique(['code']);
                $table->dropColumn('code');
            }
        });
    }
};
