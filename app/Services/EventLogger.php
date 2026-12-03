<?php

namespace App\Services;

use App\Models\ProcessEvent;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Единая точка записи журнала хронометража (process_events).
 *
 * ГАРАНТИИ (после инцидента «все самосвалы в отстое», 2026-12-03):
 *  1. log() НИКОГДА не бросает исключений и не ломает бизнес-поток.
 *  2. Запись НИКОГДА не выполняется внутри бизнес-транзакции. Если log()
 *     вызван из транзакции (DB::transactionLevel() > 0), запись
 *     откладывается через DB::afterCommit(): событие появляется ТОЛЬКО
 *     когда транзакция бизнеса закоммитилась. Иначе SQL-ошибка вставки
 *     абортит транзакцию в Postgres (25P02 In failed sql transaction) —
 *     EventLogger её поймает, но транзакция уже мертва: назначение
 *     маршрута откатывалось для каждого самосвала → весь парк «в отстое»
 *     весь день (assignRoutesToAllFree ловит per-truck и продолжает).
 *  3. Нет таблицы (миграция не применена) → тихо пропускаем запись и
 *     не трогаем БД вообще. Наличие проверяем два раза: каталог
 *     (Schema::hasTable) + SELECT-проба по search_path с savepoint-
 *     защитой внутри транзакций (кэш на процесс).
 *
 * Актёр (кто) подставляется автоматически из auth(); можно передать явно
 * (MinerStatusService несёт $changedBy). Без актёра = система (планировщик,
 * демо-симулятор). Источник (source): web — ручное действие пользователя
 * из auth-сессии (в т.ч. клики на демо-стенде); demo — консольный симулятор
 * демо (запись без auth в demo_mode); system — фон/авто вне демо.
 *
 * occurred_at: по умолчанию now(); для офлайн-replay передаём момент клика
 * на клиенте — событие и пауза начинаются с одного времени.
 *
 * Пример:
 *   EventLogger::log(
 *       entityType: 'truck', entityId: $truck->id, action: 'status_changed',
 *       oldValue: 'loading', newValue: 'transporting',
 *       entityLabel: "Самосвал {$truck->number}",
 *   );
 */
class EventLogger
{
    /** Онлайн-ретеншн журнала (дней) — старше уносит process-events:archive. */
    public const ONLINE_DAYS = 30;

    /** Таблица журнала существует? null = ещё не проверяли (кэш на процесс). */
    private static ?bool $tableExists = null;

    /** Уже предупредили в лог, что таблицы нет (не спамить каждый вызов). */
    private static bool $warnedMissing = false;

    public static function log(
        string $entityType,
        int|string|null $entityId,
        string $action,
        ?string $oldValue = null,
        ?string $newValue = null,
        array $context = [],
        ?string $entityLabel = null,
        ?int $actorId = null,
        ?string $actorRole = null,
        ?Carbon $occurredAt = null,
        ?string $source = null,
    ): void {
        try {
            // Гарантия 3: журнал не мигрирован — не пишем и не трогаем БД.
            if (!self::journalTableExists()) {
                return;
            }

            // Актёр: явный > текущий auth > система.
            $user = $actorId === null ? Auth::user() : null;
            $actorId ??= $user?->id;
            $actorRole ??= $user?->role;

            if ($source === null) {
                // Источник по умолчанию:
                //  web    — живой пользователь в auth-сессии. РУЧНОЙ ввод: и в
                //           боевом режиме, и на демо-стенде (клики диспетчера/
                //           экскаваторщика в прогоне демо = фильтр «пользователи»);
                //  demo   — демо-стенд без auth-сессии: консольный тикер
                //           demo:run-shift (фоновый процесс), сидер, demo:reset;
                //  system — фон/авто вне демо (планировщик, команды).
                if (Auth::check()) {
                    $source = 'web';
                } elseif (config('app.demo_mode')) {
                    $source = 'demo';
                } else {
                    $source = 'system';
                }
            }

            $row = [
                'occurred_at'  => $occurredAt ?? Carbon::now(),
                'actor_id'     => $actorId,
                'actor_role'   => $actorRole,
                'entity_type'  => $entityType,
                'entity_id'    => $entityId !== null ? (int) $entityId : null,
                'entity_label' => $entityLabel !== null ? mb_substr($entityLabel, 0, 120) : null,
                'action'       => $action,
                'old_value'    => $oldValue !== null ? mb_substr($oldValue, 0, 120) : null,
                'new_value'    => $newValue !== null ? mb_substr($newValue, 0, 120) : null,
                'context'      => $context ?: null,
                'source'       => $source,
            ];

            // Гарантия 2: внутри бизнес-транзакции — только afterCommit.
            // Откат транзакции → событие не запишется (никаких «сирот»);
            // ошибка вставки → поймана внутри колбэка, бизнес уже закоммичен.
            if (DB::transactionLevel() > 0) {
                DB::afterCommit(function () use ($row) {
                    try {
                        ProcessEvent::create($row);
                    } catch (\Throwable $e) {
                        // Гарантия 1: сбой записи после коммита не роняет
                        // бизнес-код (колбэки afterCommit выполняются внутри
                        // commit-пути вызывающего транзакцию).
                        Log::error('EventLogger: отложенная запись не удалась', [
                            'action' => $row['action'],
                            'error'  => $e->getMessage(),
                        ]);
                    }
                });
            } else {
                try {
                    ProcessEvent::create($row);
                } catch (\Throwable $e) {
                    Log::error('EventLogger: запись события не удалась', [
                        'entity_type' => $row['entity_type'],
                        'entity_id'   => $row['entity_id'],
                        'action'      => $row['action'],
                        'error'       => $e->getMessage(),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            // Гарантия 1: журнал не имеет права сломать бизнес-операцию.
            Log::error('EventLogger: log() упал на входе', [
                'entity_type' => $entityType,
                'entity_id'   => $entityId,
                'action'      => $action,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * Таблица process_events доступна на соединении? Два уровня проверки,
     * результат кэшируется статически: одна проверка на процесс
     * (php-fpm = на запрос, artisan = на запуск).
     *
     * Уровень 1 — Schema::hasTable (каталожный запрос: не падает из-за
     * отсутствия таблицы → безопасен даже внутри транзакции).
     *
     * Уровень 2 (если каталог сказал «нет») — SELECT той же таблицы, в
     * которую пишет INSERT: тот же search_path, то же имя. Каталог может
     * врать (схема соединения ≠ схема таблицы, префиксы, managed-PG
     * капризы search_path) — а INSERT пишет ровно туда, куда смотрит
     * SELECT. Проба внутри бизнес-транзакции оборачивается в savepoint
     * (DB::transaction создаёт SAVEPOINT): ошибка SELECT откатывается к
     * точке сохранения и НЕ убивает транзакцию — иначе вернёмся к
     * инциденту «все самосвалы в отстое».
     */
    private static function journalTableExists(): bool
    {
        if (self::$tableExists !== null) {
            return self::$tableExists;
        }

        try {
            if (Schema::hasTable('process_events')) {
                return self::$tableExists = true;
            }

            if (self::selectProbe()) {
                Log::warning(
                    'EventLogger: Schema::hasTable не видит process_events, но SELECT по '
                    . 'текущему search_path проходит — запись событий включена. Проверьте '
                    . 'search_path/схему соединения БД (config database.connections).'
                );
                return self::$tableExists = true;
            }
        } catch (\Throwable) {
            // БД недоступна — считаем «нет» и не блокируем бизнес.
            return self::$tableExists = false;
        }

        self::$tableExists = false;

        if (!self::$warnedMissing) {
            self::$warnedMissing = true;
            Log::warning(
                'EventLogger: таблица process_events недоступна — запись хронометража '
                . 'отключена, бизнес-поток не затронут. Диагностика: '
                . 'php artisan process-events:check' . self::missingDetails()
            );
        }

        return self::$tableExists;
    }

    /**
     * Проба доступности таблицы реальным SELECT'ом (то же имя и тот же
     * search_path, что у INSERT). true = писать можно.
     */
    private static function selectProbe(): bool
    {
        try {
            if (DB::transactionLevel() === 0) {
                DB::select('select 1 from "process_events" limit 1');
            } else {
                // Внутри бизнес-транзакции: savepoint-обёртка. Ошибка SELECT
                // откатывается к SAVEPOINT и транзакция выживает.
                DB::transaction(fn () => DB::select('select 1 from "process_events" limit 1'));
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Подробности для warning «таблица недоступна»: где приложение реально
     * ищет таблицу. Только вне транзакции — диагностические запросы не
     * должны рисковать отравить чужую транзакцию.
     */
    private static function missingDetails(): string
    {
        if (DB::transactionLevel() > 0) {
            return '';
        }

        try {
            $searchPath = DB::select('show search_path')[0]->search_path ?? '?';
            $current    = DB::select('select current_schema() as s')[0]->s ?? '?';
            $any        = DB::selectOne(
                "select string_agg(table_schema, ', ') as schemas from information_schema.tables where table_name = 'process_events'"
            );

            return sprintf(
                ' [search_path: %s; current_schema: %s; process_events существует в схемах: %s]',
                $searchPath,
                $current,
                $any?->schemas ?? '— нигде (примените миграцию: php artisan migrate)',
            );
        } catch (\Throwable) {
            return '';
        }
    }
}
