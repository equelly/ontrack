<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Запись журнала хронометража: кто? где? когда? что сделал?
 *
 * Пишется ТОЛЬКО через App\Services\EventLogger (единая точка с
 * автоподстановкой актёра и source). Чтение — будущая вкладка
 * «Хронометраж» / выгрузка CSV.
 *
 * Ретеншн: 30 дней онлайн, старше — process-events:archive →
 * process_events_archive (команда в планировщике, ежедневно).
 */
class ProcessEvent extends Model
{
    /**
     * Журнал append-only: updated_at в таблице нет (и не должно быть —
     * события неизменяемы), поэтому выключаем только его. created_at
     * Eloquent продолжает заполнять сам: HasTimestamps::updateTimestamps()
     * пропускает updated_at при UPDATED_AT = null.
     *
     * Иначе каждая вставка падает 42703 «column "updated_at" does not
     * exist», EventLogger это гасит (журнал не роняет бизнес) — и журнал
     * молча остаётся пустым (инцидент 2026-12-03).
     */
    const UPDATED_AT = null;

    protected $fillable = [
        'occurred_at',
        'actor_id',
        'actor_role',
        'entity_type',
        'entity_id',
        'entity_label',
        'action',
        'old_value',
        'new_value',
        'context',
        'source',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
        'context'     => 'array',
    ];

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * Человекочитаемая строка события для ленты/выгрузки:
     * «2026-12-02 14:31 — водитель Иванов (Самосвал К-003):
     *  статус: погрузка → в пути».
     */
    public function describe(): string
    {
        $who = $this->actor_role
            ? ($this->actor?->name ?? $this->actor_role)
            : 'система';

        $what = $this->entity_label
            ?? "{$this->entity_type}#" . ($this->entity_id ?? '—');

        $change = $this->old_value || $this->new_value
            ? ': ' . trim(($this->old_value ?? '—') . ' → ' . ($this->new_value ?? '—'), ' :→')
            : '';

        return sprintf(
            '%s — %s (%s) [%s] %s%s',
            $this->occurred_at?->format('Y-m-d H:i:s'),
            $who,
            $this->actor_role ?? 'system',
            $what,
            $this->action,
            $change,
        );
    }
}
