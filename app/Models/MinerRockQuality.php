<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-rock параметры качества забоя (селективная выемка).
 *
 * miner_rock_quality.quality_params : {"fe": 38.5, "s": 0.12}
 *   Содержание компонентов F_c в забое для конкретной породы.
 *   Читается через Miner::getQualityParamsForRock($rockId).
 *
 * miners.quality_params — денормализованный кэш ТЕКУЩЕЙ породы
 * (current_rock_id); эта таблица — источник истины по каждой породе забоя.
 *
 * Связи: miner (Miner), rock (Rock). unique(miner_id, rock_id).
 */
class MinerRockQuality extends Model
{
    protected $table = 'miner_rock_quality';

    protected $fillable = ['miner_id', 'rock_id', 'quality_params'];

    protected $casts = ['quality_params' => 'array'];

    public function miner()
    {
        return $this->belongsTo(Miner::class);
    }

    public function rock()
    {
        return $this->belongsTo(Rock::class);
    }
}