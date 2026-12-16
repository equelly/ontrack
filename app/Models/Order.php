<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Order — заявка на ремонт/обслуживание оборудования.
 *
 * Жизненный цикл (поле status):
 *   new         — только что создана, ждёт исполнителя
 *   in_progress — исполнитель взял в работу
 *   paused      — пауза (ждём запчасти / разрешение / погоду)
 *   completed   — выполнена (в архиве)
 *   cancelled   — отменена автором или админом
 *
 * Тип работ (work_type) — определяет, кто из обслуживающего персонала может взять заявку:
 *   mechanic    — механик (canTakeBy: mechanic, maintenance_dispatcher)
 *   electric    — электрик (canTakeBy: electric, maintenance_dispatcher)
 *   hydraulic   — гидравлика (canTakeBy: mechanic, maintenance_dispatcher)
 *   to1         — ТО-1 (плановое)
 *   to2         — ТО-2 (плановое)
 *   tire_service — шиномонтаж (подкачка, обтяжка колёс)
 *   berm        — обваловка зоны
 *   other       — прочее (canTakeBy: any maintenance)
 *
 * Приоритет (priority):
 *   low      — низкий (не критично)
 *   medium   — средний (по умолчанию)
 *   high     — высокий (нужно в течение смены)
 *   critical — критический (оборудование простаивает, срочно)
 */
class Order extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'orders';
    protected $guarded = [];

    // ==========================================
    // ДОБАВЛЕНО: поля оценки ремонта (механик/электрик после осмотра)
    // ==========================================
    protected $fillable = [
        'mashine_id',
        'category_id',
        'user_id_req',
        'user_exec',
        'content',
        'image',
        'status',
        'work_type',
        'priority',
        'assigned_to',
        'started_at',
        'completed_at',
        'cancelled_at',
        'cancelled_reason',
        'estimated_minutes',
        'inspector_id',
        'inspected_at',
        'pause_reason',
    ];

    // Даты жизненного цикла — Carbon для translatedFormat()/diffForHumans()
    // в карточках и модалке заявки (created_at/updated_at кастует сам фреймворк).
    protected $casts = [
        'inspected_at' => 'datetime',
        'started_at'   => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    // ==========================================
    // СТАТУСЫ
    // ==========================================
    const STATUS_NEW         = 'new';
    const STATUS_IN_PROGRESS = 'in_progress';
    const STATUS_PAUSED      = 'paused';
    const STATUS_COMPLETED   = 'completed';
    const STATUS_CANCELLED   = 'cancelled';

    public const STATUS_LABELS = [
        self::STATUS_NEW         => 'Новая',
        self::STATUS_IN_PROGRESS => 'В работе',
        self::STATUS_PAUSED      => 'Пауза',
        self::STATUS_COMPLETED   => 'Выполнена',
        self::STATUS_CANCELLED   => 'Отменена',
    ];

    public const STATUS_COLORS = [
        self::STATUS_NEW         => 'amber',
        self::STATUS_IN_PROGRESS => 'blue',
        self::STATUS_PAUSED      => 'orange',
        self::STATUS_COMPLETED   => 'emerald',
        self::STATUS_CANCELLED   => 'red',
    ];

    /** Статусы активной (текущей) заявки — вплоть до выполнения/отклонения. */
    public const ACTIVE_STATUSES = [
        self::STATUS_NEW,
        self::STATUS_IN_PROGRESS,
        self::STATUS_PAUSED,
    ];

    // ==========================================
    // КАТЕГОРИИ РАБОЧЕГО СОСТОЯНИЯ
    // Единый источник состояния — поле status. Категория («текущие» /
    // «выполненные» / «отклонено») выставляется автоматически по статусу
    // в syncWorkingCategory() при каждом статусном переходе, чтобы панели,
    // построенные на категориях, не расходились с панелями по статусам.
    // ==========================================
    public const CATEGORY_CURRENT  = 'текущие';
    public const CATEGORY_DONE     = 'выполненные';
    public const CATEGORY_REJECTED = 'отклонено';

    /**
     * Фиксированные позиции справочника categories: название => id.
     * Единственный источник позиций для OrderCategorySeeder и ensure().
     * На них опирается orders.category_id (DEFAULT 1 + FK) и фильтры панелей.
     */
    public const WORKING_CATEGORY_IDS = [
        self::CATEGORY_CURRENT  => 1,
        self::CATEGORY_DONE     => 2,
        self::CATEGORY_REJECTED => 3,
    ];

    /** Названия системных категорий (админке запрещено их менять/удалять). */
    public static function workingTitles(): array
    {
        return [self::CATEGORY_CURRENT, self::CATEGORY_DONE, self::CATEGORY_REJECTED];
    }

    /**
     * Гарантировать системные категории на фиксированных позициях (id 1/2/3).
     *
     * Зачем фиксированные id:
     *  - orders.category_id: DEFAULT 1 + FK на categories — на пустом
     *    справочнике вставка заявки без явной категории молча падает;
     *  - режим сравнения: пересевы демо-стенда дают одинаковые id от
     *    прогона к прогону — снимки и логи сравнимы без пересчёта ссылок;
     *  - боевой: деплой идёт migrate --force без --seed (deploy/README) —
     *    позиции восстанавливает workingCategory() при первой же заявке.
     *
     * Идемпотентно и не портит чужие данные:
     *  - позиция свободна → вставка с явным id;
     *  - название уже есть на другой позиции БЕЗ заявок → переезд на
     *    фиксированную (FK пуст, ссылок нет), включая обмен местами
     *    («текущие»@2 ↔ «выполненные»@1) — сначала снимаем, потом сеем;
     *  - у категории есть заявки → не двигаем (FK), работаем по названию;
     *  - фиксированная позиция занята НЕ системной категорией → не
     *    отбираем, сеем название на свободную позицию, в отчёт — варнинг.
     *
     * @return string[] строки отчёта (сидер печатает их в консоль)
     */
    public static function ensureWorkingCategories(): array
    {
        $report   = [];
        $detached = []; // title => прежний id (сняты в фазе 1, сеем заново)

        // Фаза 1: системные категории не на своих позициях БЕЗ заявок —
        // снимаем с мест. Иначе обмен местами не разрешается: каждая
        // занимает позицию другой.
        foreach (self::WORKING_CATEGORY_IDS as $title => $fixedId) {
            $row = Category::where('title', $title)->first();
            if (!$row || $row->id === $fixedId) {
                continue;
            }
            if ($row->orders()->exists()) {
                $report[] = "⚠ «{$title}» остаётся на id {$row->id}: есть заявки, перенос сломал бы FK";
                continue;
            }
            $detached[$title] = $row->id;
            $row->delete();
        }

        // Фаза 2: недостающие сеем на фиксированные позиции.
        $explicitIds = false;
        foreach (self::WORKING_CATEGORY_IDS as $title => $fixedId) {
            if (Category::where('title', $title)->exists()) {
                continue;
            }
            $old = $detached[$title] ?? null;
            if ($occupant = Category::find($fixedId)) {
                Category::create(['title' => $title]);
                $suffix = $old !== null ? " (была id {$old})" : '';
                $report[] = "⚠ id {$fixedId} занят «{$occupant->title}» — «{$title}»{$suffix} на свободной позиции";
                continue;
            }
            Category::create(['id' => $fixedId, 'title' => $title]);
            $explicitIds = true;
            $report[] = $old !== null
                ? "✓ «{$title}»: id {$old} → id {$fixedId} (фиксированная позиция)"
                : "✓ «{$title}» → id {$fixedId}";
        }

        // PostgreSQL: вставка с явным id не двигает sequence — следующий
        // Category::create() из админки получил бы duplicate key на id 1.
        // Подтягиваем sequence к MAX(id). SQLite последовательностей
        // не имеет (id сам берётся по max rowid).
        if ($explicitIds && Category::query()->getConnection()->getDriverName() === 'pgsql') {
            \Illuminate\Support\Facades\DB::statement(
                "SELECT setval(pg_get_serial_sequence('categories','id'),"
                . " (SELECT COALESCE(MAX(id), 1) FROM categories))"
            );
        }

        return $report;
    }

    public static function categoryTitleForStatus(?string $status): string
    {
        return match ($status) {
            self::STATUS_COMPLETED => self::CATEGORY_DONE,
            self::STATUS_CANCELLED => self::CATEGORY_REJECTED,
            default                => self::CATEGORY_CURRENT, // new / in_progress / paused
        };
    }

    /**
     * Найти категорию рабочего состояния по названию (одна из workingTitles).
     * Если справочник пуст — восстановить его на фиксированных позициях:
     * боевой деплой сеет только миграции (deploy/README: migrate без --seed),
     * демо стартует с затёртого categories — и там, и там первая же
     * заявка сама ставит системные категории на места.
     */
    public static function workingCategory(string $title): Category
    {
        $existing = Category::where('title', $title)->first();
        if ($existing) {
            return $existing;
        }

        static::ensureWorkingCategories();

        return Category::where('title', $title)->firstOrFail();
    }

    /** Категория «текущие» (куда попадает заявка при создании). */
    public static function currentCategory(): Category
    {
        return static::workingCategory(static::CATEGORY_CURRENT);
    }

    /**
     * Синхронизировать категорию рабочего состояния с текущим статусом.
     * Вызывается после каждого изменения статуса заявки.
     */
    public function syncWorkingCategory(): void
    {
        $category = static::workingCategory(static::categoryTitleForStatus($this->status));
        if ($this->category_id !== $category->id) {
            $this->category_id = $category->id;
            $this->save();
            // сбросить закэшированную связь: иначе $order->category отдаёт старую
            $this->unsetRelation('category');
        }
    }

    /**
     * Записать действие с заявкой в журнал событий (кто, когда, что сделал).
     * Актёр подставляется EventLogger'ом из auth() либо передаётся явно.
     */
    public static function logEvent(self $order, string $action, ?string $oldValue = null, ?string $newValue = null, array $context = []): void
    {
        \App\Services\EventLogger::log(
            entityType: 'order',
            entityId: $order->id,
            action: $action,
            oldValue: $oldValue,
            newValue: $newValue,
            context: $context,
            entityLabel: 'Заявка #' . $order->id,
        );
    }

    // ==========================================
    // ТИПЫ РАБОТ
    // ==========================================
    const WORK_MECHANIC     = 'mechanic';
    const WORK_ELECTRIC     = 'electric';
    const WORK_TO1          = 'to1';
    const WORK_TO2          = 'to2';
    const WORK_TIRE_SERVICE = 'tire_service';
    const WORK_OTHER        = 'other';

    public const WORK_TYPE_LABELS = [
        self::WORK_MECHANIC     => 'Механика',
        self::WORK_ELECTRIC     => 'Электрика',
        self::WORK_TO1          => 'ТО-1 (плановое)',
        self::WORK_TO2          => 'ТО-2 (плановое)',
        self::WORK_TIRE_SERVICE => 'Шиномонтаж',
        self::WORK_OTHER        => 'Прочее',
    ];

    /**
     * Кто может взять заявку данного типа работ.
     * Возвращает массив должностей (position).
     * 'maintenance_dispatcher' может взять любую заявку (он — руководитель).
     */
    public const WORK_TYPE_ALLOWED_POSITIONS = [
        self::WORK_MECHANIC     => [User::POSITION_MECHANIC],
        self::WORK_ELECTRIC     => [User::POSITION_ELECTRIC],
        self::WORK_TO1          => [User::POSITION_MECHANIC, User::POSITION_ELECTRIC],
        self::WORK_TO2          => [User::POSITION_MECHANIC, User::POSITION_ELECTRIC],
        self::WORK_TIRE_SERVICE => [User::POSITION_MECHANIC],
        self::WORK_OTHER        => [User::POSITION_MECHANIC, User::POSITION_ELECTRIC],
    ];

    // ==========================================
    // ПРИОРИТЕТЫ
    // ==========================================
    const PRIORITY_LOW      = 'low';
    const PRIORITY_MEDIUM   = 'medium';
    const PRIORITY_HIGH     = 'high';
    const PRIORITY_CRITICAL = 'critical';

    public const PRIORITY_LABELS = [
        self::PRIORITY_LOW      => 'Низкий',
        self::PRIORITY_MEDIUM   => 'Средний',
        self::PRIORITY_HIGH     => 'Высокий',
        self::PRIORITY_CRITICAL => 'Критический',
    ];

    public const PRIORITY_COLORS = [
        self::PRIORITY_LOW      => 'slate',
        self::PRIORITY_MEDIUM   => 'blue',
        self::PRIORITY_HIGH     => 'amber',
        self::PRIORITY_CRITICAL => 'red',
    ];

    public const PRIORITY_WEIGHTS = [
        self::PRIORITY_LOW      => 1,
        self::PRIORITY_MEDIUM   => 2,
        self::PRIORITY_HIGH     => 3,
        self::PRIORITY_CRITICAL => 4,
    ];

    // ==========================================
    // ОТНОШЕНИЯ
    // ==========================================
    public function category()
    {
        return $this->belongsTo(Category::class, 'category_id', 'id');
    }

    public function mashine()
    {
        return $this->belongsTo(Mashine::class, 'mashine_id', 'id');
    }

    /**
     * Автор заявки (кто создал).
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id_req', 'id');
    }

    /**
     * Исполнитель (старое поле user_exec — оставлено для обратной совместимости).
     * Используется как alias для assigned_to в старых вызовах.
     */
    public function userExec()
    {
        return $this->belongsTo(User::class, 'user_exec', 'id');
    }

    /**
     * Инспектор (механик/электрик, который осмотрел оборудование).
     */
    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspector_id', 'id');
    }

    /**
     * Исполнитель (новое поле assigned_to — кто взял заявку в работу).
     * Для новых заявок — кто взял в работу. Для legacy user_exec — тот же человек.
     */
    public function assignee(): BelongsTo
    {
        // Если assigned_to пустой, fallback на старое поле user_exec
        return $this->belongsTo(User::class, 'assigned_to', 'id')
            ->withDefault(fn() => $this->userExec()->getResults());
    }

    // ==========================================
    // ДАТЫ
    // ==========================================
    public function getDateAsCarbonAttribute()
    {
        return Carbon::parse($this->created_at);
    }

    public function getDateExecAsCarbonAttribute()
    {
        return Carbon::parse($this->updated_at);
    }

    // ==========================================
    // ХЕЛПЕРЫ
    // ==========================================

    /**
     * Может ли пользователь взять заявку в работу?
     * Зависит от типа работ (work_type) и должности пользователя.
     */
    public function canBeTakenBy(User $user): bool
    {
        // Админ и диспетчер ТОиР могут взять любую заявку
        if ($user->isAdmin() || $user->isMaintenanceDispatcher()) {
            return true;
        }

        // Для заявки без work_type — может взять любой maintenance
        if (!$this->work_type) {
            return $user->isMaintenance();
        }

        $allowed = self::WORK_TYPE_ALLOWED_POSITIONS[$this->work_type] ?? [];
        return in_array($user->position, $allowed, true);
    }

    /**
     * Можно ли взять заявку в работу (она в статусе new/paused).
     */
    public function isAvailableForAssignment(): bool
    {
        return in_array($this->status, [self::STATUS_NEW, self::STATUS_PAUSED], true);
    }

    /**
     * Активна ли заявка (не завершена и не отменена).
     */
    public function isActive(): bool
    {
        return in_array($this->status, [
            self::STATUS_NEW,
            self::STATUS_IN_PROGRESS,
            self::STATUS_PAUSED,
        ], true);
    }

    /**
     * Человекочитаемый статус.
     */
    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /**
     * Цвет статуса (Tailwind color name).
     */
    public function statusColor(): string
    {
        return self::STATUS_COLORS[$this->status] ?? 'slate';
    }

    /**
     * Человекочитаемый тип работ.
     */
    public function workTypeLabel(): string
    {
        return self::WORK_TYPE_LABELS[$this->work_type] ?? '—';
    }

    /**
     * Человекочитаемый приоритет.
     */
    public function priorityLabel(): string
    {
        return self::PRIORITY_LABELS[$this->priority] ?? self::PRIORITY_LABELS[self::PRIORITY_MEDIUM];
    }

    public function priorityColor(): string
    {
        return self::PRIORITY_COLORS[$this->priority] ?? 'slate';
    }

    public function priorityWeight(): int
    {
        return self::PRIORITY_WEIGHTS[$this->priority] ?? 2;
    }

    /**
     * Оценка времени ремонта в читабельном формате.
     * Например: 90 минут → "1 ч 30 мин"
     *           60 минут → "1 ч"
     *           45 минут → "45 мин"
     */
    public function estimatedTimeFormatted(): string
    {
        if (!$this->estimated_minutes) {
            return '—';
        }
        $hours = intdiv($this->estimated_minutes, 60);
        $mins = $this->estimated_minutes % 60;

        if ($hours > 0 && $mins > 0) {
            return "{$hours} ч {$mins} мин";
        } elseif ($hours > 0) {
            return "{$hours} ч";
        } else {
            return "{$mins} мин";
        }
    }

    /**
     * Осмотрена ли заявка (есть inspector_id + inspected_at).
     */
    public function isInspected(): bool
    {
        return !empty($this->inspector_id) && !empty($this->inspected_at);
    }
}
