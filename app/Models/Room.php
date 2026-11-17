<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;

class Room extends Model
{
    use SoftDeletes, HasFactory, Auditable;

    protected $fillable = ['name', 'capacity', 'type', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function timetableEntries()
    {
        return $this->hasMany(TimetableEntry::class);
    }
}
