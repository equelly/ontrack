<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Carbon\Carbon;

/**
 * AiAlert — алерт, обнаруженный системой аномалий.
 *
 * Алерты персистентны: хранятся в БД, пока диспетчер не подтвердит.
 */
class AiAlert extends Model
{
    use HasFactory;

    // Типы
    const TYPE_TRUCK_ANOMALY = 'truck_anomaly';
    const TYPE_ZONE_OVERFLOW = 'zone_overflow';
    const TYPE_ZONE_VOLUME_ACTION = 'zone_volume_action'; // объём в зоне ≥ порога — необходимы действия
    const TYPE_AVG_DISTANCE_HIGH = 'avg_distance_high';   // среднее расстояние перевозки за смену > порога
    const TYPE_BALANCE_SUGGESTION = 'balance_suggestion'; // балансировка парка (ТО/ремонты для выравнивания забои↔грузовики)
    const TYPE_PRODUCTIVITY_DROP = 'productivity_drop';
    const TYPE_EMPTY_RUN_HIGH = 'empty_run_high';
    const TYPE_MAINTENANCE_PREDICT = 'maintenance_predict';

    // Важность
    const SEVERITY_INFO = 'info';
    const SEVERITY_WARNING = 'warning';
    const SEVERITY_CRITICAL = 'critical';

    // Статусы
    const STATUS_NEW = 'new';
    const STATUS_ACKNOWLEDGED = 'acknowledged';
    const STATUS_RESOLVED = 'resolved';

    /**
     * Типы алертов, направляемые ТОЛЬКО водителю самосвала (привязка по
     * entity_id = truck_id → Truck.driver_id): «Аномалия рейса» и «Риск поломки».
     * Диспетчер и мастер их НЕ видят (исключены в их трейтах WithAlerts через
     * whereNotIn('type', DRIVER_ONLY_TYPES)) — чтобы не дублировать уведомления,
     * адресованные конкретному водителю. См. Driver\WithAlerts.
     */
    public const DRIVER_ONLY_TYPES = [
        self::TYPE_TRUCK_ANOMALY,
        self::TYPE_MAINTENANCE_PREDICT,
    ];

    protected $fillable = [
        'type',
        'severity',
        'title',
        'message',
        'data',
        'entity_type',
        'entity_id',
        'status',
        'acknowledged_at',
        'acknowledged_by',
    ];

    protected $casts = [
        'data' => 'array',
        'acknowledged_at' => 'datetime',
    ];

    /**
     * Сменное sim-время (HH:MM) для маркировки алертов демо-смены.
     * Вне симуляции = null → алерты маркируются реальным created_at.
     * Устанавливается ShiftSimulator перед запуском AI-анализа и сбрасывается
     * после, чтобы «конкретное время отклонения» в карточке совпадало со
     * временем смены (а не с wall-clock сжатого прогона ~31с).
     */
    protected static ?string $simTime = null;

    public static function setSimTime(?string $time): void
    {
        self::$simTime = $time;
    }

    public static function getSimTime(): ?string
    {
        return self::$simTime;
    }

    protected static function booted(): void
    {
        // При создании алерта — если идёт демо-смена (установлено sim-время),
        // впрыскиваем его в JSON data, чтобы карточка показывала время отклонения
        // в часах смены, а не относительное «несколько секунд назад» сжатого прогона.
        static::creating(function (self $alert) {
            if (self::$simTime !== null) {
                $data = $alert->data ?? [];
                if (!is_array($data)) {
                    $data = [];
                }
                $data['sim_time'] = self::$simTime;
                $alert->data = $data;
                // created_at в СИМ-времени — чтобы отчёт (shiftBounds = сегодня
                // 07:30-19:30) считал алерты, созданные при прогоне демо вне
                // РЕАЛЬНОГО окна смены (ночью/вечером). Иначе whereBetween их теряет.
                $alert->created_at = Carbon::today()->setTimeFromTimeString(self::$simTime);
            }
        });
    }

    // ==========================================
    // СВЯЗИ
    // ==========================================

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    // ==========================================
    // СКОПЫ
    // ==========================================

    public function scopeNew($query)
    {
        return $query->where('status', self::STATUS_NEW);
    }

    public function scopeActive($query)
    {
        return $query->whereIn('status', [self::STATUS_NEW, self::STATUS_ACKNOWLEDGED]);
    }

    public function scopeCritical($query)
    {
        return $query->where('severity', self::SEVERITY_CRITICAL);
    }

    // ==========================================
    // ПОМОЩНИКИ
    // ==========================================

    public function isNew(): bool
    {
        return $this->status === self::STATUS_NEW;
    }

    public function isCritical(): bool
    {
        return $this->severity === self::SEVERITY_CRITICAL;
    }

    /**
     * Подтвердить алерт (диспетчер увидел).
     */
    public function acknowledge(int $userId): void
    {
        $this->update([
            'status' => self::STATUS_ACKNOWLEDGED,
            'acknowledged_at' => now(),
            'acknowledged_by' => $userId,
        ]);
    }

    /**
     * Отметить как решённый.
     */
    public function resolve(): void
    {
        $this->update(['status' => self::STATUS_RESOLVED]);
    }

    /**
     * Проверить, есть ли уже активный алерт этого типа для этой сущности.
     * Чтобы не создавать дубликаты.
     */
    public static function hasActiveAlert(string $type, ?int $entityId = null, ?string $entityType = null): bool
    {
        $query = self::active()->where('type', $type);

        if ($entityId && $entityType) {
            $query->where('entity_type', $entityType)
                  ->where('entity_id', $entityId);
        }

        return $query->exists();
    }

    /**
     * Обновить временную метку алерта при повторном обнаружении отклонения.
     *
     * Вызывается в AnomalyDetectionService / MaintenancePlannerService в ветке
     * «обновить существующий» (cron ai:analyze-fleet раз в час): ставит created_at
     * и data.sim_time на актуальное sim-время демо-смены (или now() вне демо).
     * Иначе «висящий» алерт (Мало материала / Переполнение зоны / Расстояние
     * перевозки / Риск поломки) застывает на времени ПЕРВОЙ фиксации — карточка
     * показывает устаревшее время, хотя отклонение актуально прямо сейчас.
     *
     * Статус НЕ трогаем: подтверждённый алерт остаётся подтверждённым (обновляем
     * только «когда последний раз зафиксировано», без нового тоста).
     */
    public function refreshTimestamp(): void
    {
        $simTime = self::getSimTime();
        $data = $this->data ?? [];
        if (!is_array($data)) {
            $data = [];
        }

        if ($simTime !== null) {
            // Демо-смена: sim-время — и для data.sim_time (карточка), и для created_at
            // (orderBy «свежие наверху» + tooltip «создан»). Совпадает с creating-хуком.
            $data['sim_time'] = $simTime;
            $this->data = $data;
            $this->created_at = Carbon::today()->setTimeFromTimeString($simTime);
        } else {
            // Вне демо: real wall-clock. sim_time убираем — иначе карточка покажет
            // застывший demo-снапшот вместо свежего created_at.
            if (array_key_exists('sim_time', $data)) {
                unset($data['sim_time']);
                $this->data = $data;
            }
            $this->created_at = Carbon::now();
        }

        $this->save();
    }
}