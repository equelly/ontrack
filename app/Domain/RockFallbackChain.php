<?php

namespace App\Domain;

use App\Models\RockFallbackChain as RockFallbackChainModel;
use Illuminate\Support\Collection;

/**
 * Фасад чтения fallback-цепочек пород (с кешем на время запроса).
 *
 * Весь рантайм (RouteAssignmentService, ZoneStatusService, диспетчерские
 * панели) читает цепочки через этот фасад, а не напрямую из БД —
 * чтобы кешировать карту на один запрос и сбрасывать её после правок
 * в админке (forgetCache()).
 *
 * Паттерн повторяет App\Domain\MinerStatus.
 */
class RockFallbackChain
{
    /** @var \Illuminate\Support\Collection<string, RockFallbackChainModel>|null */
    private static ?Collection $cache = null;

    /**
     * Карта активных цепочек, сгруппированная по primary_rock.
     * Если таблица отсутствует или пуста — fallback на defaultRows().
     */
    protected static function map(): Collection
    {
        if (self::$cache === null) {
            try {
                $rows = RockFallbackChainModel::where('is_active', true)
                    ->orderBy('primary_rock')
                    ->orderBy('id')
                    ->get();
            } catch (\Throwable $e) {
                // Таблица rock_fallback_chains не существует — fallback на дефолты.
                $rows = collect();
            }

            if ($rows->isEmpty()) {
                $rows = RockFallbackChainModel::defaultRows()->filter(fn ($r) => $r->is_active);
            }

            self::$cache = $rows->keyBy('primary_rock');
        }

        return self::$cache;
    }

    /**
     * Приоритетный список НАЗВАНИЙ пород, допустимых для выгрузки
     * при запросе породы $rockName (по убыванию приоритета).
     * Если цепочка не настроена — возвращает только саму породу.
     *
     * @return array<int, string>
     */
    public static function acceptableRocks(string $rockName): array
    {
        $row = self::map()->get($rockName);
        if (!$row) {
            return [$rockName];
        }

        $chain = $row->fallback_rocks ?? [];
        return is_array($chain) && !empty($chain) ? array_values($chain) : [$rockName];
    }

    /**
     * Полная карта: primary_rock => приоритетный список допустимых пород.
     *
     * @return array<string, array<int, string>>
     */
    public static function chainMap(): array
    {
        return self::map()->mapWithKeys(function ($row) {
            $chain = $row->fallback_rocks ?? [];
            return [$row->primary_rock => is_array($chain) ? array_values($chain) : []];
        })->all();
    }

    /**
     * Сбросить кеш (вызывать после add/edit/delete/toggle из админки).
     */
    public static function forgetCache(): void
    {
        self::$cache = null;
    }
}