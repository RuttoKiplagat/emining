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
        $this->addIndexIfMissing('departments', 'is_active', 'departments_is_active_index');
        $this->addIndexIfMissing('departments', 'deleted_at', 'departments_deleted_at_index');

        $this->addIndexIfMissing('programs', 'is_active', 'programs_is_active_index');
        $this->addIndexIfMissing('programs', 'deleted_at', 'programs_deleted_at_index');

        $this->addIndexIfMissing('units', 'is_active', 'units_is_active_index');
        $this->addIndexIfMissing('units', 'type', 'units_type_index');
        $this->addIndexIfMissing('units', 'deleted_at', 'units_deleted_at_index');

        $this->addIndexIfMissing('classes', 'deleted_at', 'classes_deleted_at_index');
        $this->addIndexIfMissing('class_student', 'status', 'class_student_status_index');
    }

    public function down(): void
    {
        $this->dropIndexIfExists('class_student', 'class_student_status_index');
        $this->dropIndexIfExists('classes', 'classes_deleted_at_index');

        $this->dropIndexIfExists('units', 'units_deleted_at_index');
        $this->dropIndexIfExists('units', 'units_type_index');
        $this->dropIndexIfExists('units', 'units_is_active_index');

        $this->dropIndexIfExists('programs', 'programs_deleted_at_index');
        $this->dropIndexIfExists('programs', 'programs_is_active_index');

        $this->dropIndexIfExists('departments', 'departments_deleted_at_index');
        $this->dropIndexIfExists('departments', 'departments_is_active_index');
    }

    private function addIndexIfMissing(string $table, string $column, string $indexName): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column) || $this->indexExists($table, $indexName)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column, $indexName) {
            $blueprint->index($column, $indexName);
        });
    }

    private function dropIndexIfExists(string $table, string $indexName): void
    {
        if (! Schema::hasTable($table) || ! $this->indexExists($table, $indexName)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($indexName) {
            $blueprint->dropIndex($indexName);
        });
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if (($row->name ?? null) === $indexName) {
                    return true;
                }
            }

            return false;
        }

        $rows = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);

        return count($rows) > 0;
    }
};
