<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Цепочка fallback-пород для исходной породы забоя.
 *
 * Правило «в худшее можно добавить лучшее»: при недоступности зоны
 * с нужной породой самосвал перенаправляется на зону с породой худшего
 * качества. Цепочка задаёт приоритетный список допустимых пород
 * (первый элемент совпадает с primary_rock — сама исходная порода).
 *
 * Хранится в БД (управляется в админ-панели). Чтение в рантайме —
 * через фасад App\Domain\RockFallbackChain (с кешем на запрос).
 */
class RockFallbackChain extends Model
{
    protected $table = 'rock_fallback_chains';

    protected $fillable = [
        'primary_rock',
        'fallback_rocks',
        'is_active',
    ];

    protected $casts = [
        'fallback_rocks' => 'array',
        'is_active'      => 'boolean',
    ];

    /**
     * Дефолтные цепочки (используются сидом миграции и фасадом,
     * если таблица ещё не создана или пуста).
     *
     * Правило по убыванию качества:
     *   руда_ЦПТ (лучшее) → руда → руда_S (худшее)
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function defaultRows(): Collection
    {
        $defs = [
            // Лучшее качество → может выгружаться в зоны любого худшего качества.
            ['primary_rock' => 'руда_ЦПТ', 'fallback_rocks' => ['руда_ЦПТ', 'руда', 'руда_S'], 'is_active' => true],
            // Среднее качество → может выгружаться в зоны своего или худшего качества.
            ['primary_rock' => 'руда',     'fallback_rocks' => ['руда', 'руда_S'],             'is_active' => true],
        ];

        return collect($defs)->map(fn ($a) => new self($a));
    }
}