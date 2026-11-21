<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Enums\Berm\BermRequestStatus;
use Carbon\Carbon;

/**
 * BermRequest — запрос на обваловку зоны.
 *
 * Обваловка — это отсыпка предохранительного вала для безопасности
 * ведения горных работ.
 *
 * Жизненный цикл:
 *   pending → in_progress → completed
 *                       ↘ cancelled (мастер отменил)
 *
 * Пока запрос активен (pending или in_progress):
 *  - обычные маршруты на эту зону не назначаются
 *  - свободные самосвалы направляются на обваловку в первую очередь
 *
 * Завершается когда:
 *  - trucks_completed достиг trucks_needed (автоматически)
 *  - мастер вручную отменяет запрос (cancelled)
 */
class BermRequest extends Model
{
    use HasFactory;

    /**
     * Сменное sim-время (HH:MM) для маркировки запросов обваловки демо-смены.
     * Вне симуляции = null → created_at реальный. Зеркалит AiAlert::setSimTime.
     * Устанавливается ShiftSimulator в обработчике berm-события и сбрасывается
     * после, чтобы отчёт (shiftBounds = сегодня 07:30-19:30) считал запросы,
     * созданные при прогоне демо вне реального окна смены (ночью/вечером).
     */
    protected static ?string $simTime = null;

    public static function setSimTime(?string $time): void
    {
        self::$simTime = $time;
    }

    protected static function booted(): void
    {
        // При создании запроса — если идёт демо-смена, ставим created_at в СИМ-время,
        // чтобы он попал в окно shiftBounds отчёта (как completed_at у рейсов).
        static::creating(function (self $request) {
            if (self::$simTime !== null) {
                $request->created_at = Carbon::today()->setTimeFromTimeString(self::$simTime);
            }
        });
    }

    // ==========================================================
    // STATUS CONSTANTS — DEPRECATED, use App\Enums\Berm\BermRequestStatus
    // ==========================================================
    // Оставлены для backwards-compatibility. Будут удалены после
    // полной миграции кода на PHP enum.
    const STATUS_PENDING     = 'pending';
    const STATUS_IN_PROGRESS = 'in_progress';
    const STATUS_COMPLETED   = 'completed';
    const STATUS_CANCELLED   = 'cancelled';

    const STATUSES_ACTIVE = [self::STATUS_PENDING, self::STATUS_IN_PROGRESS];

    protected $fillable = [
        'zone_id',
        'dump_id',
        'trucks_needed',
        'trucks_assigned',
        'trucks_completed',
        'rock_id',
        'status',
        'created_by',
        'completed_by',
        'completed_at',
    ];

    protected $casts = [
        'trucks_needed'     => 'integer',
        'trucks_assigned'   => 'integer',
        'trucks_completed'  => 'integer',
        'completed_at'      => 'datetime',
        // Статус — PHP enum (BermRequestStatus).
        // В БД хранится как string, в PHP — как enum объект.
        'status'            => BermRequestStatus::class,
    ];

    // ==========================================
    // СВЯЗИ
    // ==========================================

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function dump(): BelongsTo
    {
        return $this->belongsTo(Dump::class);
    }

    public function rock(): BelongsTo
    {
        return $this->belongsTo(Rock::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    // ==========================================
    // ПОМОЩНИКИ
    // ==========================================

    public function isActive(): bool
    {
        return $this->status !== null && $this->status->isActive();
    }

    public function isCompleted(): bool
    {
        return $this->status === BermRequestStatus::Completed;
    }

    public function isCancelled(): bool
    {
        return $this->status === BermRequestStatus::Cancelled;
    }

    /**
     * Сколько самосвалов ещё нужно назначить.
     */
    public function remainingToAssign(): int
    {
        return max(0, $this->trucks_needed - $this->trucks_assigned);
    }

    /**
     * Сколько рейсов ещё должно завершиться до окончания обваловки.
     */
    public function remainingToComplete(): int
    {
        return max(0, $this->trucks_needed - $this->trucks_completed);
    }

    /**
     * Прогресс в процентах (по завершённым рейсам).
     */
    public function progressPercent(): float
    {
        if ($this->trucks_needed === 0) {
            return 100.0;
        }
        return round(($this->trucks_completed / $this->trucks_needed) * 100, 1);
    }

    /**
     * Скоуп: активные запросы.
     */
    public function scopeActive($query)
    {
        return $query->whereIn('status', array_column(BermRequestStatus::activeCases(), 'value'));
    }

    /**
     * Скоуп: активные запросы для конкретной зоны.
     */
    public function scopeActiveForZone($query, int $zoneId)
    {
        return $query->where('zone_id', $zoneId)
            ->whereIn('status', array_column(BermRequestStatus::activeCases(), 'value'));
    }
}