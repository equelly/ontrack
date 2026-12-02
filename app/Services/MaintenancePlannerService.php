<?php

namespace App\Services;

use App\Models\AiAlert;
use App\Models\Miner;
use App\Models\Order;
use App\Models\ServicePost;
use Illuminate\Support\Facades\Log;

/**
 * MaintenancePlannerService — балансировка парка через ТО/ремонты.
 *
 * Запускается по трём триггерам:
 *   - плановый: в начале каждой смены (07:30 / 19:30) через cron;
 *   - событийный (аномалия цепи): часовым контуром ai:analyze-fleet при
 *     |D| ≥ Θ_bal хотя бы по одному забою — метод runIfChainImbalanced();
 *   - событийный (критическая заявка): при эскалации заявки в priority=critical
 *     в MaintenancePanel::updatePriority (немедленное переформирование).
 *
 * Логика:
 *   1. Для каждого активного забоя — получить recommended (требуемое кол-во самосвалов)
 *      и current (фактическое)
 *   2. Определить перекос:
 *      - current > recommended → ИЗБЫТОК самосвалов → можно провести ТО/ремонт грузовиков
 *      - current < recommended → ДЕФИЦИТ самосвалов → можно остановить экскаватор для ТО/ремонта
 *   3. Проанализировать очередь заявок (orders) с оценкой времени (estimated_minutes)
 *   4. Проверить свободные сервисные посты (ServicePost)
 *   5. Сформировать рекомендации → AiAlert типа TYPE_BALANCE_SUGGESTION
 *
 * Сценарии:
 *   A: Перекос — избыток или дефицит самосвалов → рекомендации по ТО/ремонту
 *   B: Накопление работ — мелкие ремонты во время крупных
 *   C: Критическая заявка — приоритет над плановым ТО (с учётом свободных постов)
 */
class MaintenancePlannerService
{
    /**
     * Главный метод — анализ баланса и создание AiAlert.
     *
     * @return int — 1 если алерт создан/обновлён, 0 если нет
     */
    public function analyzeBalance(): int
    {
        Log::info('MaintenancePlanner: analyzeBalance START');

        // === 1. Анализ забоев ===
        $minersAnalysis = $this->analyzeMiners();

        // === 2. Анализ очереди заявок ===
        $ordersAnalysis = $this->analyzeOrders();

        // === 3. Анализ свободных постов ===
        $postsAnalysis = $this->analyzeServicePosts();

        // === 4. Формирование рекомендаций ===
        $recommendations = $this->buildRecommendations($minersAnalysis, $ordersAnalysis, $postsAnalysis);

        if (empty($recommendations)) {
            // Нет рекомендаций — закрываем существующий алерт если был
            $existing = AiAlert::active()
                ->where('type', AiAlert::TYPE_BALANCE_SUGGESTION)
                ->first();
            if ($existing) {
                $existing->resolve();
                Log::info('MaintenancePlanner: алерт балансировки закрыт (нет рекомендаций)');
            }
            return 0;
        }

        // === 5. Создаём/обновляем AiAlert ===
        $message = "Рекомендации по балансировке парка на текущую смену:\n\n";
        $message .= implode("\n", $recommendations);

        $alertData = [
            'miners_analysis'  => $minersAnalysis,
            'orders_analysis'   => $ordersAnalysis,
            'posts_analysis'    => $postsAnalysis,
            'recommendations'   => $recommendations,
            'shift_time'        => now()->format('H:i'),
            // Свежая метка времени — при обновлении алерта карточка показывает
            // актуальное время, а не застывшее с момента создания.
            // Демо-режим → sim-время, реальный → текущее now().
            'sim_time'          => AiAlert::getSimTime() ?? now()->format('d.m H:i'),
        ];

        $existing = AiAlert::active()
            ->where('type', AiAlert::TYPE_BALANCE_SUGGESTION)
            ->first();

        if ($existing) {
            $existing->update([
                'severity' => AiAlert::SEVERITY_INFO,
                'title'    => 'Балансировка парка: ' . count($recommendations) . ' рекомендаций',
                'message'  => $message,
                'data'     => $alertData,
            ]);
            Log::info('MaintenancePlanner: алерт обновлён', ['recs_count' => count($recommendations)]);
        } else {
            AiAlert::create([
                'type'        => AiAlert::TYPE_BALANCE_SUGGESTION,
                'severity'    => AiAlert::SEVERITY_INFO,
                'title'       => 'Балансировка парка: ' . count($recommendations) . ' рекомендаций',
                'message'     => $message,
                'data'        => $alertData,
                'entity_type' => 'fleet',
                'entity_id'   => null,
                'status'      => AiAlert::STATUS_NEW,
            ]);
            Log::info('MaintenancePlanner: алерт создан', ['recs_count' => count($recommendations)]);
        }

        return 1;
    }

    /**
     * Событийный триггер балансировки: переформировать AI-рекомендацию по
     * балансировке парка, только если обнаружен перекос цепи — модуль
     * отклонения |D| = |N_cur − N_opt| хотя бы по одному забою не менее
     * порога Θ_bal. Вызывается часовым контуром аномалий (ai:analyze-fleet),
     * чтобы не дожидаться планового запуска в начале смены (07:30 / 19:30).
     *
     * @param int $threshold  порог Θ_bal (по умолчанию 2 самосвала)
     * @return int  1 если рекомендация переформирована, 0 если цепь сбалансирована
     */
    public function runIfChainImbalanced(int $threshold = 2): int
    {
        $minersAnalysis = $this->analyzeMiners();

        $maxAbsDiff = 0;
        foreach ($minersAnalysis['miners'] as $m) {
            $maxAbsDiff = max($maxAbsDiff, abs($m['diff']));
        }

        // Оптимизация: цепь сбалансирована И активного алерта нет — пропускаем.
        // ВАЖНО: если цепь сбалансирована НО алерт ЕСТЬ — ОБЯЗАТЕЛЬНО вызываем
        // analyzeBalance(), чтобы он ЗАКРЫЛ стейлый алерт. Раньше здесь был ранний
        // return 0 → при выправлении ситуации алерт от 07:30 висел всю смену
        // (бага 27.11: «предупреждение висит с 8:00 всю смену, ситуация не
        // исправилась, хотя каждый час пересматривается»). analyzeBalance() сам
        // закроет алерт (resolve) при отсутствии рекомендаций.
        if ($maxAbsDiff < $threshold) {
            $hasAlert = AiAlert::active()
                ->where('type', AiAlert::TYPE_BALANCE_SUGGESTION)
                ->exists();
            if (!$hasAlert) {
                return 0; // сбалансировано + алерта нет — нечего обновлять
            }
            Log::info('MaintenancePlanner: цепь сбалансирована — закрываем стейлый алерт', [
                'max_abs_diff' => $maxAbsDiff,
            ]);
        } else {
            Log::info('MaintenancePlanner: событийный триггер (аномалия баланса цепи)', [
                'max_abs_diff' => $maxAbsDiff,
                'threshold'    => $threshold,
            ]);
        }

        return $this->analyzeBalance();
    }

    /**
     * Анализ забоев — для каждого активного забоя получить recommended и current.
     */
    protected function analyzeMiners(): array
    {
        $miners = Miner::where('status', Miner::STATUS_ACTIVE)
            ->where('status', Miner::STATUS_ACTIVE)
            ->get();

        $result = [];
        $totalRecommended = 0;
        $totalCurrent = 0;

        foreach ($miners as $miner) {
            $data = $miner->getRecommendedTruckCount();
            if (!$data) {
                continue;
            }

            $recommended = $data['recommended'] ?? 0;
            $current = $data['current'] ?? 0;
            $diff = $current - $recommended;

            $result[] = [
                'miner_id'    => $miner->id,
                'miner_name'   => $miner->name_miner,
                'recommended' => $recommended,
                'current'     => $current,
                'diff'        => $diff,
                'balance'     => $data['balance'] ?? '—',
            ];

            $totalRecommended += $recommended;
            $totalCurrent += $current;
        }

        return [
            'miners'           => $result,
            'total_recommended' => $totalRecommended,
            'total_current'     => $totalCurrent,
            'total_diff'        => $totalCurrent - $totalRecommended,
        ];
    }

    /**
     * Анализ очереди заявок — активные с оценкой времени.
     */
    protected function analyzeOrders(): array
    {
        $activeOrders = Order::whereIn('status', [
            Order::STATUS_NEW,
            Order::STATUS_IN_PROGRESS,
            Order::STATUS_PAUSED,
        ])
            ->whereNotNull('estimated_minutes')
            ->orderByRaw("CASE priority
                WHEN 'critical' THEN 1
                WHEN 'high' THEN 2
                WHEN 'medium' THEN 3
                WHEN 'low' THEN 4
                ELSE 5 END")
            ->with(['mashine', 'inspector'])
            ->get();

        $totalEstimatedMinutes = $activeOrders->sum('estimated_minutes');
        $criticalCount = $activeOrders->where('priority', Order::PRIORITY_CRITICAL)->count();

        return [
            'active_with_estimate' => $activeOrders->count(),
            'total_estimated_hours' => round($totalEstimatedMinutes / 60, 1),
            'critical_count'        => $criticalCount,
            'orders'                => $activeOrders->map(fn($o) => [
                'id'              => $o->id,
                'mashine_number'  => $o->mashine?->number,
                'work_type'       => $o->workTypeLabel(),
                'priority'        => $o->priorityLabel(),
                'estimated_time'  => $o->estimatedTimeFormatted(),
                'estimated_minutes' => $o->estimated_minutes,
                'status'          => $o->statusLabel(),
            ])->toArray(),
        ];
    }

    /**
     * Анализ свободных сервисных постов.
     */
    protected function analyzeServicePosts(): array
    {
        $posts = ServicePost::with('currentTruck')->get();

        $free = $posts->filter(fn($p) => !$p->currentTruck);
        $occupied = $posts->filter(fn($p) => $p->currentTruck);

        return [
            'total'    => $posts->count(),
            'free'     => $free->count(),
            'occupied' => $occupied->count(),
            'free_types' => $free->pluck('type')->map(fn ($t) => $t instanceof \App\Enums\Service\ServicePostType ? $t->value : $t)->unique()->values()->toArray(),
        ];
    }

    /**
     * Формирование рекомендаций на основе анализа.
     */
    protected function buildRecommendations(array $miners, array $orders, array $posts): array
    {
        $recs = [];

        // === Сценарий A: Перекос баланса парка ===
        // Отклонение + рекомендация по направлению перекоса. ТО советуем
        // только под реальные заявки и свободные посты; распределение машин
        // по забоям (переброска или глобальный сдвиг) — в детализации ниже,
        // чтобы парк и забои не дублировали друг друга.
        $totalDiff = $miners['total_diff'] ?? 0;

        // Встречные перекосы отдельных забоев (порог ±2 — как в детализации ниже)
        $hasSurplusMiners = (bool) array_filter($miners['miners'], fn($m) => $m['diff'] >= 2);
        $hasDeficitMiners = (bool) array_filter($miners['miners'], fn($m) => $m['diff'] <= -2);

        if ($totalDiff > 0) {
            // ИЗБЫТОК по парку: резерв сверх суммарной потребности забоев
            $recs[] = sprintf(
                "📊 Парк в избытке: самосвалов на забоях %d, требуется %d (избыток +%d)."
                . " Резерв — кандидат на ТО."
                . ($hasDeficitMiners
                    ? " Дефицитные забои сначала закрываются переброской (см. ниже), резерв от этого не меняется."
                    : ''),
                $miners['total_current'],
                $miners['total_recommended'],
                $totalDiff
            );
        } elseif ($totalDiff < 0) {
            // ДЕФИЦИТ по парку: переброска машин не добавит
            $deficit = abs($totalDiff);
            $recs[] = sprintf(
                "📊 Парк в дефиците: самосвалов на забоях %d, требуется %d (дефицит -%d)."
                . ($hasSurplusMiners
                    ? " Встречные избытки отдельных забоев частично закроют дефицит переброской (см. ниже)."
                    : " Встречных избытков нет — переброской не закрыть, забои недогружены."),
                $miners['total_current'],
                $miners['total_recommended'],
                $deficit
            );
        }

        // Окно для ТО уместно при перекосе в любую сторону, но только при
        // реальных заявках и свободных постах — вслепую не советуем.
        if ($totalDiff !== 0 && $orders['active_with_estimate'] > 0 && $posts['free'] > 0) {
            $recs[] = sprintf(
                "🔧 Окно для ТО: свободно постов %d, заявок с оценкой времени %d (≈%s ч)."
                . " Работы можно вести в порядке приоритета.",
                $posts['free'],
                $orders['active_with_estimate'],
                $orders['total_estimated_hours']
            );
        }

        // === Сценарий B: Накопление работ ===
        if ($orders['active_with_estimate'] >= 3 && $orders['total_estimated_hours'] > 2) {
            $criticalOrders = array_filter($orders['orders'], fn($o) =>
                in_array(strtolower($o['priority']), ['критический', 'critical'])
            );

            if (!empty($criticalOrders)) {
                $first = reset($criticalOrders);
                $recs[] = sprintf(
                    "⚡ Критическая заявка #%d (%s, %s) — оценка %s. " .
                    "Проведите её в первую очередь, параллельно можно начать " .
                    "мелкие работы на других постах.",
                    $first['id'],
                    $first['mashine_number'] ?? '—',
                    $first['work_type'],
                    $first['estimated_time']
                );
            }

            // Если есть несколько мелких заявок (< 60 мин) — можно сгруппировать
            $quickOrders = array_filter($orders['orders'], fn($o) =>
                ($o['estimated_minutes'] ?? 0) > 0 && ($o['estimated_minutes'] ?? 0) <= 60
            );
            if (count($quickOrders) >= 2 && $posts['free'] >= 1) {
                $recs[] = sprintf(
                    "📋 Накоплено %d мелких работ (≤60 мин каждая). " .
                    "Их можно выполнить последовательно на одном свободном посту за %s ч.",
                    count($quickOrders),
                    round(array_sum(array_column($quickOrders, 'estimated_minutes')) / 60, 1)
                );
            }
        }

        // === Сценарий C: Нет свободных постов ===
        if ($orders['active_with_estimate'] > 0 && $posts['free'] == 0) {
            $recs[] = sprintf(
                "⚠ Все %d сервисных постов заняты. Заявок в очереди: %d. " .
                "Дождитесь освобождения поста перед началом новых работ.",
                $posts['total'],
                $orders['active_with_estimate']
            );
        }

        // === Детализация по забоям с перекосом ===
        // Перекос отдельного забоя — ещё не повод для ТО. Если у других забоев
        // есть встречный избыток, дефицит закрывается переброской машин
        // (балансировщик сделает это сам), а пара советов «остановить экскаватор»
        // + «отправить на ТО» только сбивает диспетчера. ТО-советы валидны,
        // только когда перебрасывать нечего: избытков нет нигде (глобальный
        // дефицит) или дефицитов нет нигде (глобальный избыток).
        $surplusMiners = array_values(array_filter(
            $miners['miners'],
            fn($m) => $m['diff'] > 0 && $m['diff'] >= 2
        ));
        $deficitMiners = array_values(array_filter(
            $miners['miners'],
            fn($m) => $m['diff'] < 0 && abs($m['diff']) >= 2
        ));

        if (!empty($surplusMiners) && !empty($deficitMiners)) {
            // Перекосы компенсируют друг друга → одна рекомендация по переброске
            // вместо пары взаимоисключающих ТО-советов.
            usort($surplusMiners, fn($a, $b) => $b['diff'] <=> $a['diff']);
            usort($deficitMiners, fn($a, $b) => abs($b['diff']) <=> abs($a['diff']));
            $from = $surplusMiners[0];
            $to   = $deficitMiners[0];

            $recs[] = sprintf(
                "📍 Перекос парка: избыток на «%s» (самосвалов %d, нужно %d), " .
                "дефицит на «%s» (самосвалов %d, нужно %d). Рекомендуется переброска " .
                "до %d самосвал(ов) — останавливать экскаватор или отрывать машины " .
                "в ТО по этому перекосу не нужно.",
                $from['miner_name'],
                $from['current'],
                $from['recommended'],
                $to['miner_name'],
                $to['current'],
                $to['recommended'],
                min($from['diff'], abs($to['diff']))
            );
        } else {
            // Перебрасывать нечего: перекос глобальный — показываем, как он
            // распределён по забоям; направление и окно для ТО дал парк выше.
            foreach ($miners['miners'] as $m) {
                if ($m['diff'] > 0 && $m['diff'] >= 2) {
                    $recs[] = sprintf(
                        "📍 Забой «%s»: самосвалов %d (нужно %d, избыток +%d).",
                        $m['miner_name'],
                        $m['current'],
                        $m['recommended'],
                        $m['diff']
                    );
                } elseif ($m['diff'] < 0 && abs($m['diff']) >= 2) {
                    $recs[] = sprintf(
                        "📍 Забой «%s»: самосвалов %d (нужно %d, дефицит %d).",
                        $m['miner_name'],
                        $m['current'],
                        $m['recommended'],
                        $m['diff']
                    );
                }
            }
        }

        return $recs;
    }
}