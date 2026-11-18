<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Rock extends Model
{
    use HasFactory;

    protected $table = 'rocks';

    protected $fillable = [
        'name_rock',
        'quality_controlled',
        'density',
    ];

    protected $casts = [
        'quality_controlled' => 'boolean',
        'density' => 'decimal:3',
    ];


    public function zones() {
        return $this->belongsToMany(Zone::class, 'rock_zone');
    }

    public function restrictedTrucks()
    {
        return $this->belongsToMany(Truck::class, 'truck_restrictions', 'rock_id', 'truck_id');
    }

    /**
     * Показатели качества, определённые для этой породы (per-rock scoping).
     * Вскрыша и породы с quality_controlled=false обычно не имеют строк.
     */
    public function qualityMetrics()
    {
        return $this->hasMany(QualityMetric::class, 'rock_id')->orderBy('sort_order');
    }
}