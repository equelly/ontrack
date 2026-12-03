<?php

namespace App\Console\Commands;

use App\Services\EventLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Ретеншн журнала хронометража: события старше ONLINE_DAYS (30) переносятся
 * из process_events в process_events_archive. Онлайн-таблица остаётся
 * маленькой и быстрой, архив — бессрочный (выборка/выгрузка по запросу).
 *
 * Запуск вручную: php artisan process-events:archive
 * Планировщик: ежедневно 03:00 (Kernel.php).
 * Опция --days=N: нестандартный порог (например, для ручной чистки).
 *
 * Перенос чанками по 1000 строк в транзакции на чанк: вставка + удаление
 * одного окна — атомарно; падение на середине не теряет строки (следующий
 * прогон додержит). Дубли невозможны: переносится только то, что удаляется
 * в этой же транзакции.
 */
class ArchiveProcessEvents extends Command
{
    protected $signature = 'process-events:archive {--days= : Порог архивации в днях (по умолчанию 30)}';

    protected $description = 'Хронометраж: перенести события старше N дней в архив (process_events_archive)';

    private const CHUNK = 1000;

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?: EventLogger::ONLINE_DAYS);
        $cutoff = now()->subDays($days);

        // БД без журнала (миграция не применена) — тихо выходим, а не роняем
        // ежедневный cron-прогон. EventLogger в лог уже предупредил.
        if (!\Illuminate\Support\Facades\Schema::hasTable('process_events')) {
            $this->info('Таблицы process_events нет — архивировать нечего.');
            return self::SUCCESS;
        }

        $total = 0;

        // Чанки по id: удаляем строки в выборке окна — chunkById безопасен.
        \App\Models\ProcessEvent::where('occurred_at', '<', $cutoff)
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($events) use (&$total) {
                DB::transaction(function () use ($events, &$total) {
                    // context — массив на модели, но query builder не кодирует
                    // его сам → json_encode явно (null остаётся null).
                    $rows = $events->map(fn ($e) => [
                        'occurred_at'  => $e->occurred_at,
                        'actor_id'     => $e->actor_id,
                        'actor_role'   => $e->actor_role,
                        'entity_type'  => $e->entity_type,
                        'entity_id'    => $e->entity_id,
                        'entity_label' => $e->entity_label,
                        'action'       => $e->action,
                        'old_value'    => $e->old_value,
                        'new_value'    => $e->new_value,
                        'context'      => $e->context !== null ? json_encode($e->context, JSON_UNESCAPED_UNICODE) : null,
                        'source'       => $e->source,
                        'created_at'   => $e->created_at,
                    ])->all();

                    DB::table('process_events_archive')->insert($rows);
                    DB::table('process_events')->whereIn('id', $events->pluck('id'))->delete();

                    $total += count($rows);
                });
            });

        $this->info("Архивировано событий: {$total} (старше {$days} дн.)");

        return self::SUCCESS;
    }
}
