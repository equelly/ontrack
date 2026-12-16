<?php

namespace App\Livewire\Traits;


use App\Models\Mashine;
use App\Models\Order;
use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Livewire\WithFileUploads;

trait WithRequests
{
    // Загрузка фото в заявке (wire:model="newOrderImage" + temporaryUrl()).
    // Без этого трейта Livewire бросает MissingFileUploadsTraitException
    // при выборе файла в input. Подключён здесь — работает в обеих панелях
    // (мастер + диспетчер), т.к. трейт общий.
    use WithFileUploads;

    // 'current' — сенти́нел категории «текущие» (дефолтный фильтр вкладки):
    // категория рабочего состояния создаётся автоматически, её id заранее
    // неизвестен, поэтому в фильтре живёт строковый маркер, а не числовой id.
    public $categoryId = 'current';
    public $userId = '';
    public $mashineId = '';
    public $createdAt = '';
    public $contentSearch = '';
    public bool $showCreateOrderModal = false;
    public bool $showOrderDetailsModal = false;
    public ?int $viewingOrderId = null;
    public ?int $newOrderMashineId = null;
    public array $newOrderSets = [];
    public string $newOrderContent = '';
    public $newOrderImage = null;
    public $viewingOrder = null;
    public ?int $editOrderCategoryId = null;
    public ?int $editingOrderId = null;

    public function getMashinesProperty()
    {
        return Mashine::with(['orders' => function ($q) {
            // user/inspector/userExec — карточка вкладки показывает осмотр
            // (кто/когда), критичность, оценку времени и исполнителя.
            $q->with('user', 'inspector', 'userExec')
              ->where('content', '!=', '')
              ->when($this->contentSearch, function ($q) {
                  $q->where('content', 'like', '%' . $this->contentSearch . '%');
              })
              // 'current' = категория «текущие» (по названию), число = id категории
              ->when($this->categoryId === 'current', function ($q) {
                  $q->where('category_id', Order::currentCategory()->id);
              })
              ->when($this->categoryId && $this->categoryId !== 'current', function ($q) {
                  $q->where('category_id', $this->categoryId);
              })
              ->when($this->userId, function ($q) {
                  // Автор заявки — поле user_id_req (user_id в orders нет)
                  $q->where('user_id_req', $this->userId);
              })
              ->when($this->createdAt, function ($q) {
                  $q->whereDate('created_at', $this->createdAt);
              });
        }, 'sets'])
        ->when($this->mashineId, function ($query) {
            $query->where('id', $this->mashineId);
        })
        ->get()
        ->filter(function ($mashine) {
            return $mashine->sets->isNotEmpty() || $mashine->orders->isNotEmpty();
        })
        ->values();
    }

    public function getCategoriesProperty()
    {
        return Cache::remember('master_panel.categories', 3600, function () {
            return Category::all();
        });
    }

    public function getUsersProperty()
    {
        return Cache::remember('master_panel.users', 3600, function () {
            return User::orderBy('name')->get();
        });
    }

    public function getAllMashinesProperty()
    {
        return Cache::remember('master_panel.all_mashines', 300, function () {
            return Mashine::orderBy('number')->get();
        });
    }

    public function getOrdersCountProperty(): int
    {
        // Счётчик следует фильтру вкладки: по умолчанию — «текущие»
        $q = Order::where('content', '!=', '');
        if ($this->categoryId === 'current') {
            $q->where('category_id', Order::currentCategory()->id);
        } elseif ($this->categoryId) {
            $q->where('category_id', $this->categoryId);
        }
        return $q->count();
    }

    public function openCreateOrderModal(): void
    {
        $this->editingOrderId = null;
        $this->reset(['newOrderMashineId', 'newOrderSets', 'newOrderContent', 'newOrderImage']);
        $this->showCreateOrderModal = true;
    }

    public function closeCreateOrderModal(): void
    {
        if ($this->newOrderImage) {
            $this->newOrderImage = null;
        }
        $this->showCreateOrderModal = false;
        $this->editingOrderId = null;
        $this->reset(['newOrderMashineId', 'newOrderSets', 'newOrderContent', 'newOrderImage']);
    }

    public function editOrder(int $orderId): void
    {
        $order = \App\Models\Order::with(['mashine.sets'])->find($orderId);
        if (!$order) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Заявка не найдена']);
            return;
        }

        if ($order->user_id_req !== auth()->id() && auth()->user()?->role !== 'admin') {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Редактировать может только автор']);
            return;
        }

        $this->editingOrderId = $orderId;
        $this->newOrderMashineId = $order->mashine_id;
        $this->newOrderContent = $order->content ?? '';
        $this->newOrderImage = null;
        $this->newOrderSets = $order->mashine?->sets?->pluck('id')?->toArray() ?? [];

        $this->showOrderDetailsModal = false;
        $this->showCreateOrderModal = true;
    }

    /**
     * При смене выбранной техники отсеиваем из newOrderSets позиции
     * другого типа: комплектация экскаваторов и автомобилей раздельная,
     * чекбоксы другого типа просто не отображаются, но уже отмеченные id
     * могли остаться в состоянии компонента.
     */
    public function updatedNewOrderMashineId(): void
    {
        $mashine = $this->newOrderMashineId
            ? \App\Models\Mashine::find($this->newOrderMashineId)
            : null;

        if (!$mashine) {
            return;
        }

        $allowedIds = \App\Models\Set::ofType($mashine->type)->pluck('id')->all();
        $this->newOrderSets = array_values(array_intersect($this->newOrderSets ?? [], $allowedIds));
    }

    public function saveOrder(): void
    {
        if ($this->editingOrderId) {
            $this->updateOrder();
        } else {
            $this->createOrder();
        }
    }

    public function updateOrder(): void
    {
        $order = \App\Models\Order::find($this->editingOrderId);
        if (!$order) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Заявка не найдена']);
            return;
        }

        if ($order->user_id_req !== auth()->id() && auth()->user()?->role !== 'admin') {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Редактировать может только автор']);
            return;
        }

        $this->validate([
            'newOrderMashineId'  => 'required|exists:mashines,id',
            'newOrderContent'    => 'required|string|max:2000',
            'newOrderImage'     => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        $order->update([
            'content'     => $this->newOrderContent,
            'mashine_id'  => $this->newOrderMashineId,
        ]);

        if ($this->newOrderImage) {
            $imagePath = $this->newOrderImage->store('orders', 'public');
            $order->update(['image' => $imagePath]);
        }

        // Обновляем комплектацию — только позиции типа выбранной техники
        // (раздельные каталоги для экскаваторов и автомобилей).
        $allowedSetIds = \App\Models\Set::ofType($order->mashine->type ?? 'excavator')->pluck('id')->all();
        \App\Models\MashineSet::where('mashine_id', '=', $order->mashine->id)->delete();
        foreach (array_intersect($this->newOrderSets ?? [], $allowedSetIds) as $setId) {
            \App\Models\MashineSet::firstOrCreate([
                'mashine_id' => $this->newOrderMashineId,
                'set_id'     => $setId,
            ]);
        }

        \App\Models\Order::logEvent($order, 'updated');

        $this->dispatch('notify', [
            'type'    => 'success',
            'message' => 'Заявка обновлена',
        ]);

        $this->closeCreateOrderModal();
    }

    public function createOrder(): void
    {
        $this->validate([
            'newOrderMashineId'  => 'required|exists:mashines,id',
            'newOrderContent'    => 'required|string|max:2000',
            'newOrderSets'       => 'array',
            'newOrderSets.*'    => 'exists:sets,id',
            'newOrderImage'     => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        // Находим или создаём категорию "текущие"
        $currentCategory = Order::currentCategory();

        // Сохраняем фото, если загружено
        $imagePath = null;
        if ($this->newOrderImage) {
            $imagePath = $this->newOrderImage->store('orders', 'public');
        }

        // Создаём заявку
        $order = \App\Models\Order::create([
            'content'     => $this->newOrderContent,
            'mashine_id'  => $this->newOrderMashineId,
            'category_id' => $currentCategory->id,
            'user_id_req' => auth()->id(),
            'image'       => $imagePath,
        ]);
        \App\Models\Order::logEvent($order, 'created', null, \App\Models\Order::STATUS_NEW, [
            'mashine_id' => $order->mashine_id,
        ]);

        // Сохраняем выбранные расходники в mashine_sets — только позиции
        // того же типа техники (раздельная комплектация).
        $allowedSetIds = \App\Models\Set::ofType($order->mashine->type ?? 'excavator')->pluck('id')->all();
        foreach (array_intersect($this->newOrderSets ?? [], $allowedSetIds) as $setId) {
            \App\Models\MashineSet::firstOrCreate([
                'mashine_id' => $this->newOrderMashineId,
                'set_id'     => $setId,
            ]);
        }

        $this->dispatch('notify', [
            'type'    => 'success',
            'message' => 'Заявка создана и направлена мастеру',
        ]);

        $this->closeCreateOrderModal();
    }

    public function viewOrder(int $orderId): void
    {
        $this->viewingOrderId = $orderId;
        $this->viewingOrder = \App\Models\Order::with(['category', 'mashine.sets', 'user', 'userExec', 'inspector'])
            ->find($orderId);
        $this->editOrderCategoryId = $this->viewingOrder?->category_id;
        $this->showOrderDetailsModal = true;
    }

    public function closeOrderDetailsModal(): void
    {
        $this->showOrderDetailsModal = false;
        $this->viewingOrderId = null;
        $this->viewingOrder = null;
        $this->editOrderCategoryId = null;
    }

    public function deleteOrder(int $orderId): void
    {
        $order = \App\Models\Order::find($orderId);
        if (!$order) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Заявка не найдена']);
            return;
        }

        // Проверка: только автор может удалить
        if ($order->user_id_req !== auth()->id() && auth()->user()?->role !== 'admin') {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Удалить заявку может только её автор']);
            return;
        }

        $order->delete();
        \App\Models\Order::logEvent($order, 'deleted', $order->status, null, ['soft_delete' => true]);

        $this->dispatch('notify', [
            'type'    => 'info',
            'message' => 'Заявка удалена',
        ]);

        if ($this->viewingOrderId === $orderId) {
            $this->closeOrderDetailsModal();
        }
    }

    /**
     * Отметить заявку выполненной.
     *
     * По процессу «выполнено» может поставить любой работник (легко
     * устранимая заявка) — панель уже ролевая (мастер/диспетчер/админ).
     * Полный переход: статус completed + completed_at + исполнитель
     * (user_exec) + категория «выполненные» (синхронно со статусом).
     */
    public function completeOrder(int $orderId): void
    {
        $order = \App\Models\Order::find($orderId);
        if (!$order) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Заявка не найдена']);
            return;
        }

        if ($order->status === \App\Models\Order::STATUS_COMPLETED) {
            $this->dispatch('notify', ['type' => 'info', 'message' => 'Заявка уже выполнена']);
            return;
        }

        $oldStatus = $order->status;
        $order->update([
            'status'       => \App\Models\Order::STATUS_COMPLETED,
            'completed_at' => now(),
            'user_exec'    => auth()->id(),
        ]);
        // Категория «выполненные» — автоматически по статусу
        $order->syncWorkingCategory();
        \App\Models\Order::logEvent($order, 'completed', $oldStatus, \App\Models\Order::STATUS_COMPLETED, ['user_exec' => auth()->id()]);

        $this->dispatch('notify', [
            'type'    => 'success',
            'message' => 'Заявка отмечена как выполненная',
        ]);

        if ($this->viewingOrderId === $orderId) {
            $this->viewingOrder = \App\Models\Order::with(['category', 'mashine.sets', 'user', 'userExec', 'inspector'])
                ->find($orderId);
        }
    }

    public function changeOrderCategory(int $orderId): void
    {
        $order = \App\Models\Order::find($orderId);
        if (!$order) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Заявка не найдена']);
            return;
        }

        $this->validate([
            'editOrderCategoryId' => 'nullable|exists:categories,id',
        ]);

        $oldCategory = $order->category_id;
        $order->update(['category_id' => $this->editOrderCategoryId]);
        \App\Models\Order::logEvent($order, 'category_changed', (string) $oldCategory, (string) $order->category_id);

        $this->dispatch('notify', [
            'type'    => 'info',
            'message' => 'Категория заявки изменена',
        ]);

        // Обновляем viewingOrder
        $this->viewingOrder = \App\Models\Order::with(['category', 'mashine.sets', 'user', 'userExec', 'inspector'])
            ->find($orderId);
    }

    public function toggleSet(int $mashineId, int $setId): void
    {
        $mashine = \App\Models\Mashine::find($mashineId);
        $set = \App\Models\Set::find($setId);

        // Кросс-типовая защита: позиция другого типа техники (например,
        // экскаваторная позиция на автомобиле) не привязывается.
        if (!$mashine || !$set || $set->type !== $mashine->type) {
            $this->dispatch('notify', ['type' => 'error', 'message' => 'Позиция не подходит для этого типа техники']);
            return;
        }

        $existing = \App\Models\MashineSet::where('mashine_id', $mashineId)
            ->where('set_id', $setId)
            ->first();

        if ($existing) {
            // Снимаем галочку — позиция не требуется
            $existing->delete();
        } else {
            // Устанавливаем галочку — позиция требуется
            \App\Models\MashineSet::create([
                'mashine_id' => $mashineId,
                'set_id'     => $setId,
            ]);
        }

        // Обновляем viewingOrder, чтобы чекбоксы перерисовались
        // Визуальное переключение (зелёный ↔ серый) — это и есть обратная связь
        if ($this->viewingOrderId) {
            $this->viewingOrder = \App\Models\Order::with(['category', 'mashine.sets', 'user', 'userExec', 'inspector'])
                ->find($this->viewingOrderId);
        }
    }

    public function updated($name, $value): void
    {
        if (in_array($name, ['categoryId', 'userId', 'mashineId', 'createdAt', 'contentSearch'], true)) {
            // isset() защита — чтобы не получить PHP Notice "Undefined property"
            // если getter mashines ни разу не вычислялся в текущем запросе.
            if (isset($this->mashines)) {
                unset($this->mashines);
            }
        }
    }

}