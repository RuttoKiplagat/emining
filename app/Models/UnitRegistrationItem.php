<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UnitRegistrationItem extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        'unit_registration_id',
        'unit_id',
        'status',
    ];

    public function registration()
    {
        return $this->belongsTo(UnitRegistration::class, 'unit_registration_id');
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }
}