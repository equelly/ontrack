<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-rock параметры качества забоя (селективная выемка).
 *
 * Один забой может добывать несколько пород (miner_rock). Содержание
 * компонентов F_c зависит от породы, поэтому хранится по каждой паре
 * (забой, порода), а не одной плоской строкой в miners.quality_params.
 *
 *   miner_rock_quality.quality_params : {"fe": 38.5, "s": 0.12}
 *
 * miners.quality_params остаётся как ДЕНОРМАЛИЗОВАННЫЙ КЭШ параметров
 * ТЕКУЩЕЙ породы (current_rock_id) — для обратной совместимости и для
 * отображения в списке забоев. Источник истины для F_c — эта таблица,
 * читается через Miner::getQualityParamsForRock($rockId).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('miner_rock_quality', function (Blueprint $table) {
            $table->id();
            $table->foreignId('miner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rock_id')->constrained()->cascadeOnDelete();
            $table->json('quality_params')->nullable();
            $table->timestamps();
            $table->unique(['miner_id', 'rock_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('miner_rock_quality');
    }
};