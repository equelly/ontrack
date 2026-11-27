<?php


namespace App\Models;

use App\Services\Demo\SimClock;
use App\Support\VolumeConverter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TruckTrip extends Model
{
    protected $fillable = [
        'truck_id',
        'driver_id',
        'miner_id',
        'dump_id',
        'mining_order_id',
        'load_volume',
        'rock_id',
        'started_at',
        'wait_start',
        'load_start',
        'loaded_at',
        'unloading_started_at',
        'completed_at',
        'zone_id',
        'quality_snapshot',
    ];

    protected $casts = [
        'started_at'   => 'datetime',
        'wait_start'   => 'datetime',
        'load_start'   => 'datetime',
        'loaded_at'    => 'datetime',
        'unloading_started_at' => 'datetime',
        'completed_at' => 'datetime',
        'quality_snapshot' => 'array',
    ];

    public function truck()
    {
        return $this->belongsTo(Truck::class);
    }

    public function zone()
    {
        return $this->belongsTo(Zone::class);
    }

    public function miner()
    {
        return $this->belongsTo(Miner::class);
    }

    public function dump()
    {
        return $this->belongsTo(Dump::class);
    }

    public function miningOrder()
    {
        return $this->belongsTo(MiningOrder::class);
    }

    public function rock()
    {
        return $this->belongsTo(Rock::class);
    }

    /**
     * Все паузы рейса
     */
    public function pauses()
    {
        return $this->hasMany(TripPause::class, 'truck_trip_id');
    }

    /**
     * Активная (незавершённая) пауза
     */
    public function activePause()
    {
        return $this->hasOne(TripPause::class, 'truck_trip_id')->whereNull('ended_at');
    }

    /**
     * Есть ли активная пауза?
     */
    public function isPaused(): bool
    {
        return $this->activePause()->exists();
    }

    /**
     * Общее время всех пауз (для таймера)
     */
    public function getTotalPauseSeconds(): int
    {
        $total = 0;

        // Используем загруженную коллекцию если есть
        $pauses = $this->relationLoaded('pauses')
            ? $this->pauses
            : $this->pauses()->get();

        foreach ($pauses as $pause) {
            if ($pause->ended_at) {
                $total += $pause->duration_seconds;
            } else {
                // Активная пауза - считаем текущую длительность
                $total += $pause->getCurrentDuration();
            }
        }

        return (int) $total;
    }

    /**
     * Чистое время рейса (без пауз) в секундах
     */
    public function getNetTripSeconds(): int
    {
        if (!$this->started_at) {
            return 0;
        }

        $endTime = $this->completed_at ?? SimClock::now();
        $totalSeconds = $this->started_at->diffInSeconds($endTime);
        $pauseSeconds = $this->getTotalPauseSeconds();

        return max(0, $totalSeconds - $pauseSeconds);
    }

    /**
     * Форматированное время рейса
     */
    public function getFormattedTripDuration(): string
    {
        $seconds = $this->getNetTripSeconds();

        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $secs = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%d:%02d:%02d', $hours, $minutes, $secs);
        }

        return sprintf('%02d:%02d', $minutes, $secs);
    }

    // ==========================================
    // ВРЕМЯ ОЖИДАНИЯ И ПОГРУЗКИ
    // ==========================================

    /**
     * Время ожидания погрузки в секундах
     */
    public function getWaitSeconds(): int
    {
        if (!$this->wait_start) {
            return 0;
        }

        $endTime = $this->load_start ?? SimClock::now();
        return (int) $this->wait_start->diffInSeconds($endTime);
    }

    /**
     * Время погрузки в секундах
     */
    public function getLoadSeconds(): int
    {
        if (!$this->load_start) {
            return 0;
        }

        $endTime = $this->loaded_at ?? SimClock::now();
        return (int) $this->load_start->diffInSeconds($endTime);
    }

    /**
     * Форматированное время ожидания
     */
    public function getFormattedWaitTime(): string
    {
        $seconds = $this->getWaitSeconds();
        $minutes = floor($seconds / 60);
        $secs = $seconds % 60;

        if ($minutes > 0) {
            return sprintf('%d мин %d сек', $minutes, $secs);
        }
        return sprintf('%d сек', $secs);
    }

    /**
     * Форматированное время погрузки
     */
    public function getFormattedLoadTime(): string
    {
        $seconds = $this->getLoadSeconds();
        $minutes = floor($seconds / 60);
        $secs = $seconds % 60;

        if ($minutes > 0) {
            return sprintf('%d мин %d сек', $minutes, $secs);
        }
        return sprintf('%d сек', $secs);
    }

    /**
     * Форматированное время ожидания (только минуты)
     */
    public function getFormattedWaitTimeShort(): string
    {
        $seconds = $this->getWaitSeconds();
        $minutes = floor($seconds / 60);

        return sprintf('%d мин', $minutes);
    }

    /**
     * Форматированное время погрузки (только минуты)
     */
    public function getFormattedLoadTimeShort(): string
    {
        $seconds = $this->getLoadSeconds();
        $minutes = floor($seconds / 60);

        return sprintf('%d мин', $minutes);
    }

    // ==========================================
    // ВРЕМЯ ПЕРЕВОЗКИ (БЕЗ РАЗГРУЗКИ)
    // ==========================================

    /**
     * Время перевозки в секундах (loaded_at -> unloading_started_at)
     * Это чистое время движения с грузом, без разгрузки
     */
    public function getTransportingSeconds(): int
    {
        if (!$this->loaded_at) {
            return 0;
        }

        // Конец перевозки - начало разгрузки или completed_at для завершённых рейсов
        $endTime = $this->unloading_started_at ?? $this->completed_at;
        if (!$endTime) {
            return 0;
        }

        return (int) $this->loaded_at->diffInSeconds($endTime);
    }

    /**
     * Время перевозки в часах
     */
    public function getTransportingHours(): float
    {
        return $this->getTransportingSeconds() / 3600;
    }

    // ==========================================
    // ОБЪЁМ РЕЙСА (м³)
    // ==========================================

    /**
     * Объём рейса в м³: load_volume (тонны) / rock.density. Для аналитики и
     * дашбордов (SUM по коллекциям, группировки в PHP-циклах).
     * ВНИМАНИЕ: читает связь rock — вызывающий обязан eager-load 'rock',
     * иначе N+1. Зеркало инкремента TruckStatusService::onCompleted
     * (VolumeConverter::tripLoadM3).
     */
    public function volumeM3(): float
    {
        $density = $this->rock?->density;

        return VolumeConverter::tripLoadM3(
            (float) ($this->load_volume ?? 0),
            $density !== null ? (float) $density : null,
        );
    }

    /**
     * Скалярная SUM объёмов рейсов (м³) для query-builder:
     * SUM(truck_trips.load_volume / NULLIF(COALESCE(rocks.density, default), 0))
     * через LEFT JOIN rocks. Клонируем $query — не мутируем (он может
     * переиспользоваться для count / sum('distance_km') и т.п.). Один SQL, без N+1.
     */
    public static function sumVolumeM3(Builder $query): float
    {
        $default = VolumeConverter::defaultDensity();

        $row = (clone $query)
            ->leftJoin('rocks', 'rocks.id', '=', 'truck_trips.rock_id')
            ->selectRaw(
                'SUM(truck_trips.load_volume / NULLIF(COALESCE(rocks.density, ?), 0)) as total_volume',
                [$default],
            )
            ->first();

        return (float) ($row?->total_volume ?? 0);
    }
}