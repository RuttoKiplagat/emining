<?php

declare(strict_types=1);

use App\Support\Money;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Expand invoices status column safely across SQLite and MariaDB without breaking legacy values
        if (Schema::hasTable('invoices')) {
            if (DB::getDriverName() === 'sqlite') {
                Schema::table('invoices', function (Blueprint $table) {
                    $table->string('status', 30)->default('issued')->change();
                });
            } else {
                DB::statement("ALTER TABLE `invoices` MODIFY `status` VARCHAR(30) NOT NULL DEFAULT 'issued'");
            }

            Schema::table('invoices', function (Blueprint $table) {
                if (! Schema::hasColumn('invoices', 'invoice_number')) {
                    $table->string('invoice_number', 50)->nullable()->after('id');
                }
                if (! Schema::hasColumn('invoices', 'student_account_id')) {
                    $table->foreignId('student_account_id')->nullable()->after('invoice_number')->constrained('student_accounts')->restrictOnDelete();
                }
                if (! Schema::hasColumn('invoices', 'program_id')) {
                    $table->foreignId('program_id')->nullable()->after('student_profile_id')->constrained('programs')->restrictOnDelete();
                }
                if (! Schema::hasColumn('invoices', 'student_enrollment_id')) {
                    $table->foreignId('student_enrollment_id')->nullable()->after('program_id')->constrained('student_enrollments')->nullOnDelete();
                }
                if (! Schema::hasColumn('invoices', 'issue_date')) {
                    $table->date('issue_date')->nullable()->after('description');
                }
                if (! Schema::hasColumn('invoices', 'subtotal')) {
                    $table->decimal('subtotal', 12, 2)->default(0)->after('due_date');
                }
                if (! Schema::hasColumn('invoices', 'discount_amount')) {
                    $table->decimal('discount_amount', 12, 2)->default(0)->after('subtotal');
                }
                if (! Schema::hasColumn('invoices', 'balance')) {
                    $table->decimal('balance', 12, 2)->default(0)->after('amount_paid');
                }
                if (! Schema::hasColumn('invoices', 'currency')) {
                    $table->string('currency', 10)->default('KES')->after('balance');
                }
                if (! Schema::hasColumn('invoices', 'is_additional_charge')) {
                    $table->boolean('is_additional_charge')->default(false)->after('status');
                }
                if (! Schema::hasColumn('invoices', 'adjustment_reason')) {
                    $table->text('adjustment_reason')->nullable()->after('is_additional_charge');
                }
                if (! Schema::hasColumn('invoices', 'notes')) {
                    $table->text('notes')->nullable()->after('adjustment_reason');
                }
                if (! Schema::hasColumn('invoices', 'student_name_snapshot')) {
                    $table->string('student_name_snapshot', 160)->nullable()->after('notes');
                }
                if (! Schema::hasColumn('invoices', 'admission_number_snapshot')) {
                    $table->string('admission_number_snapshot', 60)->nullable()->after('student_name_snapshot');
                }
                if (! Schema::hasColumn('invoices', 'program_name_snapshot')) {
                    $table->string('program_name_snapshot', 180)->nullable()->after('admission_number_snapshot');
                }
                if (! Schema::hasColumn('invoices', 'academic_year_name_snapshot')) {
                    $table->string('academic_year_name_snapshot', 120)->nullable()->after('program_name_snapshot');
                }
                if (! Schema::hasColumn('invoices', 'semester_name_snapshot')) {
                    $table->string('semester_name_snapshot', 120)->nullable()->after('academic_year_name_snapshot');
                }
                if (! Schema::hasColumn('invoices', 'created_by')) {
                    $table->foreignId('created_by')->nullable()->after('semester_name_snapshot')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('invoices', 'issued_by')) {
                    $table->foreignId('issued_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('invoices', 'issued_at')) {
                    $table->timestamp('issued_at')->nullable()->after('issued_by');
                }
                if (! Schema::hasColumn('invoices', 'cancelled_by')) {
                    $table->foreignId('cancelled_by')->nullable()->after('issued_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('invoices', 'cancelled_at')) {
                    $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
                }
                if (! Schema::hasColumn('invoices', 'cancellation_reason')) {
                    $table->text('cancellation_reason')->nullable()->after('cancelled_at');
                }
                if (! Schema::hasColumn('invoices', 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->after('cancellation_reason')->constrained('users')->nullOnDelete();
                }
            });

            Schema::table('invoices', function (Blueprint $table) {
                if (! Schema::hasIndex('invoices', 'uq_s62_invoices_number')) {
                    $table->unique('invoice_number', 'uq_s62_invoices_number');
                }
                if (! Schema::hasIndex('invoices', 'idx_s62_invoices_student_period_status')) {
                    $table->index(['student_profile_id', 'academic_year_id', 'semester_id', 'status'], 'idx_s62_invoices_student_period_status');
                }
                if (! Schema::hasIndex('invoices', 'idx_s62_invoices_due_status')) {
                    $table->index(['due_date', 'status'], 'idx_s62_invoices_due_status');
                }
            });
        }

        // 2. Create invoice_items table for immutable invoice line-item snapshots
        if (! Schema::hasTable('invoice_items')) {
            Schema::create('invoice_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
                $table->foreignId('fee_structure_id')->nullable()->constrained('fee_structures')->nullOnDelete();
                $table->foreignId('academic_year_id')->nullable()->constrained('academic_years')->restrictOnDelete();
                $table->foreignId('semester_id')->nullable()->constrained('semesters')->restrictOnDelete();
                $table->string('fee_code_snapshot', 50)->nullable();
                $table->string('description', 255);
                $table->string('category', 40)->default('other');
                $table->unsignedInteger('quantity')->default(1);
                $table->decimal('unit_amount', 12, 2);
                $table->decimal('total_amount', 12, 2);
                $table->timestamps();

                $table->index(['invoice_id', 'fee_structure_id'], 'idx_s62_invoice_items_inv_fee');
            });
        }

        // 3. Create DB-level duplicate fee charging protection table
        if (! Schema::hasTable('invoice_fee_locks')) {
            Schema::create('invoice_fee_locks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('student_profile_id')->constrained('student_profiles')->restrictOnDelete();
                $table->foreignId('fee_structure_id')->constrained('fee_structures')->restrictOnDelete();
                $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
                $table->string('period_scope_key', 100);
                $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
                $table->foreignId('invoice_item_id')->constrained('invoice_items')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(
                    ['student_profile_id', 'fee_structure_id', 'period_scope_key'],
                    'uq_s62_student_fee_period_lock'
                );
            });
        }

        // 4. Non-destructive backfill of existing historical invoices, line items, and active locks
        $defaultCurrency = DB::table('settings')->where('key', 'currency')->value('value') ?: 'KES';
        $invoices = DB::table('invoices')->orderBy('id')->get();

        foreach ($invoices as $inv) {
            $student = DB::table('student_profiles')->where('id', $inv->student_profile_id)->first();
            $account = DB::table('student_accounts')->where('student_profile_id', $inv->student_profile_id)->first();
            $program = $student && $student->program_id
                ? DB::table('programs')->where('id', $student->program_id)->first()
                : null;
            $ay = $inv->academic_year_id ? DB::table('academic_years')->where('id', $inv->academic_year_id)->first() : null;
            $sem = $inv->semester_id ? DB::table('semesters')->where('id', $inv->semester_id)->first() : null;
            $fee = $inv->fee_structure_id ? DB::table('fee_structures')->where('id', $inv->fee_structure_id)->first() : null;

            $amountStr = Money::fromDecimalString($inv->amount ?? 0);
            $paidStr = Money::fromDecimalString($inv->amount_paid ?? 0);
            $balanceStr = $inv->status === 'cancelled'
                ? '0.00'
                : Money::maxZero(Money::sub($amountStr, $paidStr));

            $yearPart = $inv->created_at ? substr((string) $inv->created_at, 0, 4) : date('Y');
            $invoiceNumber = $inv->invoice_number ?: sprintf('INV-%s-%06d', $yearPart, $inv->id);
            $issueDate = $inv->issue_date ?: ($inv->created_at ? substr((string) $inv->created_at, 0, 10) : date('Y-m-d'));

            $studentName = $inv->student_name_snapshot ?: ($student ? trim($student->first_name.' '.$student->last_name) : null);
            $admissionNo = $inv->admission_number_snapshot ?: ($student?->admission_number ?? null);
            $programName = $inv->program_name_snapshot ?: ($program ? "{$program->code} — {$program->name}" : null);
            $ayName = $inv->academic_year_name_snapshot ?: ($ay?->name ?? null);
            $semName = $inv->semester_name_snapshot ?: ($sem?->name ?? null);

            DB::table('invoices')->where('id', $inv->id)->update([
                'invoice_number' => $invoiceNumber,
                'student_account_id' => $inv->student_account_id ?: $account?->id,
                'program_id' => $inv->program_id ?: ($student?->program_id ?? null),
                'issue_date' => $issueDate,
                'subtotal' => Money::compare($inv->subtotal ?? '0.00', '0.00') > 0 ? $inv->subtotal : $amountStr,
                'discount_amount' => $inv->discount_amount ?? '0.00',
                'balance' => $balanceStr,
                'currency' => $inv->currency ?: ($account?->currency ?: $defaultCurrency),
                'student_name_snapshot' => $studentName,
                'admission_number_snapshot' => $admissionNo,
                'program_name_snapshot' => $programName,
                'academic_year_name_snapshot' => $ayName,
                'semester_name_snapshot' => $semName,
                'issued_at' => $inv->issued_at ?: (! in_array($inv->status, ['draft', 'cancelled'], true) ? $inv->created_at : null),
            ]);

            $hasItems = DB::table('invoice_items')->where('invoice_id', $inv->id)->exists();
            if (! $hasItems) {
                $itemId = DB::table('invoice_items')->insertGetId([
                    'invoice_id' => $inv->id,
                    'fee_structure_id' => $inv->fee_structure_id,
                    'academic_year_id' => $inv->academic_year_id,
                    'semester_id' => $inv->semester_id,
                    'fee_code_snapshot' => $fee?->code ?? null,
                    'description' => $inv->description ?: ($fee?->name ?? 'Fee Charge'),
                    'category' => $fee?->type ?? 'other',
                    'quantity' => 1,
                    'unit_amount' => $amountStr,
                    'total_amount' => $amountStr,
                    'created_at' => $inv->created_at ?? now(),
                    'updated_at' => $inv->updated_at ?? now(),
                ]);

                if ($inv->fee_structure_id && $inv->academic_year_id && $inv->status !== 'cancelled' && ! $inv->deleted_at) {
                    $scopeKey = 'ay:'.(int) $inv->academic_year_id.':sem:'.((int) ($inv->semester_id ?? 0));
                    $lockExists = DB::table('invoice_fee_locks')
                        ->where('student_profile_id', $inv->student_profile_id)
                        ->where('fee_structure_id', $inv->fee_structure_id)
                        ->where('period_scope_key', $scopeKey)
                        ->exists();

                    if (! $lockExists) {
                        DB::table('invoice_fee_locks')->insert([
                            'student_profile_id' => $inv->student_profile_id,
                            'fee_structure_id' => $inv->fee_structure_id,
                            'academic_year_id' => $inv->academic_year_id,
                            'period_scope_key' => $scopeKey,
                            'invoice_id' => $inv->id,
                            'invoice_item_id' => $itemId,
                            'created_at' => $inv->created_at ?? now(),
                            'updated_at' => $inv->updated_at ?? now(),
                        ]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_fee_locks');
        Schema::dropIfExists('invoice_items');

        if (Schema::hasTable('invoices')) {
            Schema::table('invoices', function (Blueprint $table) {
                if (Schema::hasIndex('invoices', 'uq_s62_invoices_number')) {
                    $table->dropUnique('uq_s62_invoices_number');
                }
                if (Schema::hasIndex('invoices', 'idx_s62_invoices_student_period_status')) {
                    $table->dropIndex('idx_s62_invoices_student_period_status');
                }
                if (Schema::hasIndex('invoices', 'idx_s62_invoices_due_status')) {
                    $table->dropIndex('idx_s62_invoices_due_status');
                }

                foreach (['student_account_id', 'program_id', 'student_enrollment_id', 'created_by', 'issued_by', 'cancelled_by', 'updated_by'] as $fkCol) {
                    if (Schema::hasColumn('invoices', $fkCol)) {
                        $table->dropConstrainedForeignId($fkCol);
                    }
                }

                $dropCols = array_values(array_filter([
                    'invoice_number', 'issue_date', 'subtotal', 'discount_amount', 'balance', 'currency',
                    'is_additional_charge', 'adjustment_reason', 'notes', 'student_name_snapshot',
                    'admission_number_snapshot', 'program_name_snapshot', 'academic_year_name_snapshot',
                    'semester_name_snapshot', 'issued_at', 'cancelled_at', 'cancellation_reason',
                ], fn ($col) => Schema::hasColumn('invoices', $col)));

                if (! empty($dropCols)) {
                    $table->dropColumn($dropCols);
                }
            });
        }
    }
};
