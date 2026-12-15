<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Set;
use App\Models\Order;

class Mashine extends Model
{
    use HasFactory;

    /** Тип техники: экскаватор (ЭКГ) */
    public const TYPE_EXCAVATOR = 'excavator';

    /** Тип техники: автомобиль (самосвал) */
    public const TYPE_AUTOMOBILE = 'automobile';

     //модель при создании связана с таблицей 'mashines' установим защиту дополнительно в модели
     protected $table = 'mashines';
     //снимем защиту для возможности записи атрибубутов модели в БД
     protected $guarded = []; // ... или false

    /**
     * Человекочитаемая подпись техники для UI. Раньше всё подписывалось
     * «ЭКГ №…» — включая автомобили, которые попадают в mashines из trucks
     * (номера вида А001АА). Теперь подпись зависит от типа:
     *   - автомобиль: «Автомобиль А001АА»
     *   - экскаватор: «ЭКГ-10» (номер уже содержит ЭКГ) или «ЭКГ №10»,
     *     если номер записан без префикса
     */
    public function label(): string
    {
        if ($this->type === self::TYPE_AUTOMOBILE) {
            return 'Автомобиль ' . $this->number;
        }

        return str_starts_with($this->number, 'ЭКГ') ? $this->number : 'ЭКГ №' . $this->number;
    }

    /**
     * Позиции комплектации, соответствующие типу этой техники
     * (у автомобилей — свой список, у экскаваторов — свой).
     */
    public function typeSets()
    {
        return Set::where('type', $this->type);
    }

     //one to many
      /**
     * Get the orders for the mashine.
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function sets(){
        return $this->belongsToMany(Set::class, 'mashine_sets', 'mashine_id', 'set_id') ;
    }
}
