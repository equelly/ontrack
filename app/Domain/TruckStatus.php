<?php

namespace App\Domain;

use App\Enums\Truck\TruckStatus as TruckStatusEnum;

/**
 * Domain service для статусов самосвала.
 *
 * ПОДДЕРЖИВАЕТ И string И PHP enum — для backwards compatibility.
 * Все методы принимают TruckStatusEnum|string|null.
 */
class TruckStatus
{
    private static function toString(TruckStatusEnum|string|null $status): ?string
    {
        if ($status instanceof TruckStatusEnum) {
            return $status->value;
        }
        return $status;
    }

    public static function label(TruckStatusEnum|string|null $status): string
    {
        if ($status instanceof TruckStatusEnum) {
            return $status->label();
        }
        if ($status === null) {
            return '—';
        }
        return match ($status) {
            'free'               => 'Готов к работе',
            'to_miner'           => 'В пути к забою',
            'loading'            => 'Идёт загрузка',
            'transporting'       => 'Движение к месту выгрузки',
            'unloading'          => 'Разгрузка',
            'completed'          => 'Ожидает назначения',
            'waiting_loading'    => 'Ожидание погрузки',
            'waiting_unloading'  => 'Ожидание назначения зоны разгрузки',
            'delayed'            => 'Задержка в пути',
            'breakdown'          => 'Поломка',
            'maintenance'        => 'Обслуживание',
            'fueling'            => 'Заправка',
            'service'            => 'Сервис',
            default              => $status,
        };
    }

    public static function color(TruckStatusEnum|string|null $status): string
    {
        $statusValue = self::toString($status);
        if ($statusValue === null) return 'secondary';
        return match ($statusValue) {
            'free'               => 'secondary',
            'to_miner'           => 'info',
            'loading'            => 'warning',
            'transporting'       => 'primary',
            'unloading'          => 'secondary',
            'completed'          => 'success',
            'waiting_loading'    => 'warning',
            'waiting_unloading'  => 'danger',
            'delayed'            => 'warning',
            'breakdown'          => 'danger',
            'maintenance'        => 'secondary',
            'fueling'            => 'info',
            'service'            => 'warning',
            default              => 'secondary',
        };
    }

    public static function nextTransition(TruckStatusEnum|string|null $status): ?array
    {
        $statusValue = self::toString($status);
        if ($statusValue === null) return null;
        return match ($statusValue) {
            'free'              => ['to' => 'to_miner',    'label' => 'Получить маршрут'],
            'completed'         => ['to' => 'to_miner',    'label' => 'Получить маршрут'],
            'to_miner'          => ['to' => 'loading',     'label' => 'Начать загрузку'],
            'loading'           => ['to' => 'transporting','label' => 'Завершить загрузку'],
            'transporting'      => ['to' => 'unloading',   'label' => 'Прибыл на выгрузку'],
            'unloading'         => ['to' => 'completed',   'label' => 'Завершить рейс'],
            'waiting_loading'   => ['to' => 'loading',     'label' => 'Начать загрузку'],
            'waiting_unloading' => ['to' => 'transporting','label' => 'Зона назначена, в пути'],
            'delayed'           => ['to' => 'transporting','label' => 'Продолжить путь'],
            'breakdown'         => ['to' => 'free',        'label' => 'Поломка устранена'],
            'maintenance'       => ['to' => 'free',        'label' => 'Готов к работе'],
            'fueling'           => ['to' => 'free',        'label' => 'Готов к работе'],
            'service'           => ['to' => 'free',        'label' => 'Готов к работе'],
            default             => null,
        };
    }

    public static function canTransition(TruckStatusEnum|string $from, TruckStatusEnum|string $to): bool
    {
        $fromValue = self::toString($from);
        $toValue   = self::toString($to);
        $allowed = [
            'free'              => ['to_miner', 'maintenance', 'fueling', 'service'],
            'completed'         => ['to_miner', 'free'],
            'to_miner'          => ['loading', 'delayed', 'breakdown'],
            'loading'           => ['transporting', 'waiting_loading', 'delayed', 'breakdown'],
            'transporting'      => ['unloading', 'delayed', 'breakdown'],
            'unloading'         => ['completed', 'waiting_unloading', 'breakdown'],
            'waiting_loading'   => ['loading', 'breakdown'],
            'waiting_unloading' => ['transporting', 'breakdown'],
            'delayed'           => ['transporting', 'breakdown'],
            'breakdown'         => ['free'],
            'maintenance'       => ['free'],
            'fueling'           => ['free'],
            'service'           => ['free'],
        ];
        return in_array($toValue, $allowed[$fromValue] ?? []);
    }

    public static function getAllowedTransitions(TruckStatusEnum|string|null $status): array
    {
        $statusValue = self::toString($status);
        $transitions = [
            'free' => [['to' => 'to_miner', 'label' => 'Получить маршрут']],
            'completed' => [
                ['to' => 'to_miner', 'label' => 'Получить маршрут'],
                ['to' => 'free', 'label' => 'В отстой'],
            ],
            'to_miner' => [['to' => 'loading', 'label' => 'Начать загрузку']],
            'loading' => [['to' => 'transporting', 'label' => 'Завершить загрузку']],
            'transporting' => [['to' => 'unloading', 'label' => 'Прибыл на выгрузку']],
            'unloading' => [['to' => 'completed', 'label' => 'Завершить рейс']],
            'waiting_loading' => [['to' => 'loading', 'label' => 'Начать загрузку']],
            'waiting_unloading' => [['to' => 'transporting', 'label' => 'Зона назначена, в пути']],
            'delayed' => [['to' => 'transporting', 'label' => 'Продолжить путь']],
            'breakdown' => [['to' => 'free', 'label' => 'Поломка устранена']],
            'maintenance' => [['to' => 'free', 'label' => 'Готов к работе']],
            'fueling' => [['to' => 'free', 'label' => 'Готов к работе']],
            'service' => [['to' => 'free', 'label' => 'Готов к работе']],
        ];
        return $transitions[$statusValue] ?? [];
    }

    public static function workingStatuses(): array
    {
        return ['to_miner', 'loading', 'transporting', 'unloading'];
    }

    public static function waitingStatuses(): array
    {
        return ['waiting_loading', 'waiting_unloading', 'delayed'];
    }
}