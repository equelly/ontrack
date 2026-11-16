<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * MinerStatus — Eloquent-модель reference-таблицы miner_statuses.
 *
 * Статусы забоя, управляемые администратором (CRUD в админке).
 * Поведение системы ключится по колонке `category`:
 *   - active         — забой работает (маршруты активны, самосвалы назначаются)
 *   - breakdown      — поломка (самосвалы перенаправляются на другие забои)
 *   - planned_delay  — плановая остановка (самосвалы доезжают, новые не назначаются;
 *                      водители получают info-уведомление)
 *
 * Статические-читающие вызовы (label/color/all/...) идут через фасад
 * App\Domain\MinerStatus — он кеширует таблицу на запрос. Прямой запрос к модели
 * используется только в админке (CRUD) и при необходимости сброса кеша.
 *
 * `is_system = true` защищает статус от деактивации и удаления (active, breakdown) —
 * на их кодах завязана логика MinerStatusService.
 */
class MinerStatus extends Model
{
    protected $table = 'miner_statuses';

    protected $fillable = [
        'code',
        'label',
        'category',
        'badge_color',
        'icon',
        'is_problem',
        'is_assignable',
        'sort_order',
        'is_active',
        'is_system',
    ];

    protected $casts = [
        'is_problem'    => 'boolean',
        'is_assignable' => 'boolean',
        'is_active'     => 'boolean',
        'is_system'     => 'boolean',
        'sort_order'    => 'integer',
    ];

    public const CATEGORY_ACTIVE        = 'active';
    public const CATEGORY_BREAKDOWN     = 'breakdown';
    public const CATEGORY_PLANNED_DELAY = 'planned_delay';

    public const CATEGORIES = [
        self::CATEGORY_ACTIVE        => 'В работе',
        self::CATEGORY_BREAKDOWN     => 'Поломка',
        self::CATEGORY_PLANNED_DELAY => 'Плановая остановка',
    ];

    /**
     * Допустимые Bootstrap badge-цвета (для MinerStatus::color() и админки).
     */
    public const BADGE_COLORS = [
        'success'  => 'bg-emerald-500',
        'danger'   => 'bg-red-500',
        'warning'  => 'bg-amber-400',
        'info'     => 'bg-cyan-400',
        'primary'  => 'bg-blue-500',
        'secondary'=> 'bg-slate-500',
    ];

    /**
     * Русские подписи цветов для select в админке (ключи = badge_color).
     */
    public const BADGE_COLOR_LABELS = [
        'success'   => 'Зелёный',
        'danger'    => 'Красный',
        'warning'   => 'Жёлтый',
        'info'      => 'Голубой',
        'primary'   => 'Синий',
        'secondary' => 'Серый',
    ];

    /**
     * Забои, находящиеся в этом статусе.
     */
    public function miners()
    {
        return $this->hasMany(Miner::class, 'status', 'code');
    }

    /**
     * Встроенные дефолты (6 исходных статусов) — in-memory модели.
     *
     * Используются фасадом App\Domain\MinerStatus как fallback, когда таблицы
     * miner_statuses ещё нет (миграция не выполнена) или она пуста. Благодаря
     * этому приложение не падает на MinerStatus::label() до запуска migrate,
     * а после migrate автоматически переключается на данные из БД.
     */
    public static function defaultRows(): \Illuminate\Support\Collection
    {
        // Цвет бейджа вычисляется из badge_color через BADGE_COLORS, поэтому
        // tailwind_bg отдельно не храним. row_class убран (был мёртвым полем).
        $defs = [
            ['code'=>'active',           'label'=>'В работе',            'category'=>'active',        'badge_color'=>'success',   'icon'=>'fa-check-circle',  'is_problem'=>false, 'is_assignable'=>true,  'sort_order'=>1, 'is_active'=>true,  'is_system'=>true],
            ['code'=>'breakdown',        'label'=>'Поломка',             'category'=>'breakdown',     'badge_color'=>'danger',    'icon'=>'fa-wrench',        'is_problem'=>true,  'is_assignable'=>false, 'sort_order'=>2, 'is_active'=>true,  'is_system'=>true],
            ['code'=>'maintenance',      'label'=>'Обслуживание',        'category'=>'planned_delay', 'badge_color'=>'warning',   'icon'=>'fa-tools',         'is_problem'=>false, 'is_assignable'=>false, 'sort_order'=>3, 'is_active'=>true,  'is_system'=>false],
            ['code'=>'face_dismantling', 'label'=>'Разбор забоя',        'category'=>'planned_delay', 'badge_color'=>'info',      'icon'=>'fa-hammer',        'is_problem'=>false, 'is_assignable'=>false, 'sort_order'=>4, 'is_active'=>true,  'is_system'=>false],
            ['code'=>'access_setup',     'label'=>'Устройство подъезда', 'category'=>'planned_delay', 'badge_color'=>'secondary', 'icon'=>'fa-road',          'is_problem'=>false, 'is_assignable'=>false, 'sort_order'=>5, 'is_active'=>true,  'is_system'=>false],
            ['code'=>'relocation',       'label'=>'Переезд',             'category'=>'planned_delay', 'badge_color'=>'primary',   'icon'=>'fa-truck-moving',  'is_problem'=>false, 'is_assignable'=>false, 'sort_order'=>6, 'is_active'=>true,  'is_system'=>false],
        ];

        return collect($defs)->map(fn ($a) => new self($a));
    }
}