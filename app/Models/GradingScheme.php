<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class GradingScheme extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'program_id',
        'is_default',
        'min_exam_pass_percentage',
        'rounding_decimals',
        'supplementary_max_grade',
        'retake_max_grade',
        'description',
        'is_active',
    ];

    protected $attributes = [
        'is_default' => false,
        'min_exam_pass_percentage' => 40.00,
        'rounding_decimals' => 2,
        'supplementary_max_grade' => 'C',
        'retake_max_grade' => null,
        'is_active' => true,
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'min_exam_pass_percentage' => 'decimal:2',
        'rounding_decimals' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (GradingScheme $scheme) {
            if ($scheme->is_default) {
                static::query()
                    ->when($scheme->exists, fn ($q) => $q->where('id', '!=', $scheme->id))
                    ->when(
                        $scheme->program_id !== null,
                        fn ($q) => $q->where('program_id', $scheme->program_id),
                        fn ($q) => $q->whereNull('program_id')
                    )
                    ->where('is_default', true)
                    ->update(['is_default' => false]);
            }
        });
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function rules(): HasMany
    {
        return $this->hasMany(GradingSchemeRule::class)->orderByDesc('min_score');
    }

    public function unitResults(): HasMany
    {
        return $this->hasMany(StudentUnitResult::class, 'grading_scheme_id');
    }
}
