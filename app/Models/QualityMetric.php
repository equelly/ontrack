<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Показатель качества руды (справочник, привязанный к породе).
 *
 * Каждая порода имеет свой набор показателей (per-rock scoping):
 *   - «руда» → fe, s
 *   - «руда_магнетитовая» → fe, fe_mag, s
 *   - «вскрыша» → показателей нет (K_q ≡ 1)
 * rock_id + key образуют уникальную пару. Управляется в админ-панели
 * (вкладка «Справочники» → выбор породы → её показатели).
 * Чтение в рантайме — через фасад App\Domain\QualityMetrics (с кешем на запрос).
 *
 * Позволяет применять систему усреднения на разных карьерах:
 *   - железорудный: fe (maximize), s (minimize)
 *   - магнетитовый: fe, fe_mag (maximize), s (minimize)
 *   - россыпной золотоносный: au (г/т, maximize), глинистость (minimize)
 *
 * direction:
 *   maximize — больше = лучше (полезный компонент); при дефиците в бункере
 *              забои с превышением target получают K_q > 1 (буст).
 *   minimize — меньше = лучше (вредная примесь); формула K_q инвертирует знак:
 *              при превышении target забои с меньшим значением получают буст.
 *
 * Per-component настройка K_q:
 *   weight        — важность в свёртке (взвешенное среднее по активным метрикам)
 *   sensitivity   — α, коэффициент усиления отклика (0.1..1.0)
 *   dead_zone_pct — мёртвая зона как доля коридора (внутри K_q = 1)
 */
class QualityMetric extends Model
{
    protected $table = 'quality_metrics';

    protected $fillable = [
        'rock_id',
        'key',
        'label',
        'direction',
        'unit',
        'default_target',
        'default_tolerance',
        'weight',
        'sensitivity',
        'dead_zone_pct',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'default_target'    => 'decimal:4',
        'default_tolerance' => 'decimal:4',
        'weight'            => 'decimal:3',
        'sensitivity'       => 'decimal:3',
        'dead_zone_pct'     => 'decimal:4',
        'is_active'         => 'boolean',
        'sort_order'        => 'integer',
    ];

    protected $attributes = [
        'direction'         => 'maximize',
        'unit'              => '%',
        'default_tolerance' => 1.0000,
        'weight'            => 1.000,
        'sensitivity'       => 0.500,
        'dead_zone_pct'     => 0.3000,
        'is_active'         => true,
        'sort_order'        => 0,
    ];

    public const DIRECTION_MAXIMIZE = 'maximize';
    public const DIRECTION_MINIMIZE = 'minimize';

    /**
     * Порода, к которой привязан показатель (per-rock scoping).
     */
    public function rock()
    {
        return $this->belongsTo(Rock::class, 'rock_id');
    }

    /**
     * Дефолтные показатели (используются сидером для породы «руда» и как
     * отображаемый fallback в админке, если таблица ещё не создана).
     * Тестовый карьер: fe + s.
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function defaultRows(): Collection
    {
        $defs = [
            ['key' => 'fe', 'label' => 'Железо общее (Fe)', 'direction' => 'maximize', 'unit' => '%',
             'default_target' => 34.5000, 'default_tolerance' => 1.0000,
             'weight' => 1.000, 'sensitivity' => 0.500, 'dead_zone_pct' => 0.3000,
             'is_active' => true, 'sort_order' => 1],
            ['key' => 's', 'label' => 'Сера (S)', 'direction' => 'minimize', 'unit' => '%',
             'default_target' => 0.4000, 'default_tolerance' => 0.1000,
             'weight' => 1.000, 'sensitivity' => 0.500, 'dead_zone_pct' => 0.3000,
             'is_active' => true, 'sort_order' => 2],
        ];

        return collect($defs)->map(fn ($a) => new self($a));
    }
}