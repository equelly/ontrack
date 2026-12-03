<div class="dispatcher-panel-wrapper" x-data="{ tab: @entangle('activeTab') }">
    @include('livewire.dispatcher._header')
    <div class="tab-content">
        @include('livewire.dispatcher._trucks-tab')
        @include('livewire.dispatcher._miners-tab')
        @include('livewire.dispatcher._routes-tab')
        @include('livewire.dispatcher._assign-tab')
        @include('livewire.dispatcher._zones-tab')
        @include('livewire.dispatcher._pauses-tab')
        @include('livewire.dispatcher._analytics-tab')
        @include('livewire.dispatcher._settings-tab')

        {{-- Хронометраж — лента журнала process_events. Lazy-рендер через @if
             (по образцу requestsTab): SQL по журналу — только когда вкладка
             активна. Данные партиал берёт сам через вычисляемые свойства
             трейта WithProcessEvents ($this->journal_*), как pauses-tab. --}}
        @if($activeTab === 'journalTab')
            @include('livewire.dispatcher._journal-tab')
        @endif

        {{-- Заявки — по образцу мастера: общий трейт WithRequests + общий partial.
             Lazy-рендер через @if (как в master-panel.blade.php) — геттеры трейта
             срабатывают только когда вкладка активна, без оверхеда на каждый запрос. --}}
        @if($activeTab === 'requestsTab')
            @include('livewire.master._requests-tab')
        @endif
    </div>
    @include('livewire.dispatcher._modals')
    @include('livewire.dispatcher._scripts')
</div>