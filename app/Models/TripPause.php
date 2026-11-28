<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Enums\Trip\TripPauseType;
use App\Services\Demo\SimClock;

class TripPause extends Model
{
    // ==========================================================
    // TYPE CONSTANTS — DEPRECATED, use App\Enums\Trip\TripPauseType
    // ==========================================================
    // Оставлены для backwards-compatibility. Будут удалены после
    // полной миграции кода на PHP enum.
    //
    // ВАЖНО: после добавления cast 'type' => TripPauseType::class,
    // $this->type — это TripPauseType enum, не string.
    // Сравнение $this->type === self::TYPE_BREAKDOWN (string) — ВСЕГДА FALSE.
    // Используйте: $this->type === TripPauseType::Breakdown
    //              или $this->type?->value === self::TYPE_BREAKDOWN
    const TYPE_BREAKDOWN = 'breakdown';
    const TYPE_ROAD_WORKS = 'road_works';
    const TYPE_WAITING_LOADING = 'waiting_loading';
    const TYPE_WAITING_UNLOADING = 'waiting_unloading';
    const TYPE_WEATHER = 'weather';
    const TYPE_TRAFFIC = 'traffic';
    const TYPE_OTHER = 'other';

    public static function types(): array
    {
        return array_combine(
            array_column(TripPauseType::cases(), 'value'),
            array_map(fn ($t) => $t->label(), TripPauseType::cases())
        );
    }

    /**
     * Лейбл типа паузы. Принимает enum, string или null.
     *
     * @param TripPauseType|string|null $type
     */
    public static function typeLabel(TripPauseType|string|null $type): string
    {
        if ($type === null) {
            return 'Не указано';
        }
        if (is_string($type)) {
            $type = TripPauseType::tryFrom($type);
            if ($type === null) {
                return 'Не указано';
            }
        }
        return $type->label();
    }

    protected $fillable = [
        'truck_trip_id',
        'truck_id',
        'type',
        'reason',
        'notes',
        'started_at',
        'ended_at',
        'duration_seconds',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        // Тип паузы — нативный PHP enum (TripPauseType).
        // В БД хранится как string (одно из case-значений).
        // В PHP — как TripPauseType enum объект.
        'type' => TripPauseType::class,
    ];

    public function trip()
    {
        return $this->belongsTo(TruckTrip::class, 'truck_trip_id');
    }

    public function truck()
    {
        return $this->belongsTo(Truck::class);
    }

    /**
     * Активная (незавершённая) пауза?
     */
    public function isActive(): bool
    {
        return $this->ended_at === null;
    }

    /**
     * Завершить паузу
     */
    public function end(): void
    {
        if ($this->ended_at) {
            return;
        }

        // SimClock::now(): started_at в демо ставится в сим-времени — real-now
        // давал бы отрицательные duration_seconds; вне демо = now().
        $now = SimClock::now();
        $duration = (int) $now->diffInSeconds($this->started_at);

        $this->update([
            'ended_at' => $now,
            'duration_seconds' => $duration,
        ]);
    }

    /**
     * Текущая длительность (если активна) или сохранённая
     */
    public function getCurrentDuration(): int
    {
        if ($this->ended_at) {
            return $this->duration_seconds ?? 0;
        }

        // SimClock::now(): активная пауза в демо идёт по сим-часам (как и
        // getNetTripSeconds у рейса), вне демо = now().
        return (int) SimClock::now()->diffInSeconds($this->started_at);
    }

    /**
     * Алиас для getCurrentDuration
     */
    public function getDurationSeconds(): int
    {
        return $this->getCurrentDuration();
    }

    /**
     * Форматированная длительность
     */
    public function getFormattedDuration(): string
    {
        $seconds = $this->getCurrentDuration();
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $secs = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%d ч %d мин %d сек', $hours, $minutes, $secs);
        }
        return sprintf('%d мин %d сек', $minutes, $secs);
    }
}
