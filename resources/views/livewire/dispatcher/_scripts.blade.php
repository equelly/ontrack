    <script>
        function updateTripTimers() {
            // sim-часы демо-смены: симулятор идёт 5 сим-мин / 5 реал-сек (compression 60),
            // shiftStart..shiftEnd (today 07:30..19:30). JS считает simNow из run-start + compression,
            // clamp к shiftEnd. Рейсы ставят started_at в сим-времени — без simNow таймер считал
            // real-now - sim-start: для sim-future started_at totalSeconds<0 -> skip -> «стояли»,
            // для sim-past — часы вместо минут. С simNow: simNow - started_at = корректный sim-elapsed.
            const clockEl = document.getElementById('demo-sim-clock');
            const realNow = new Date();
            let simNow = realNow;
            if (clockEl && clockEl.dataset.simClock) {
                try {
                    const c = JSON.parse(clockEl.dataset.simClock);
                    if (c && c.run_started_at && c.shift_start && c.shift_end) {
                        const runStart = new Date(c.run_started_at).getTime();
                        const sStart   = new Date(c.shift_start).getTime();
                        const sEnd     = new Date(c.shift_end).getTime();
                        const compression = c.compression || 60;
                        let s = sStart + (realNow.getTime() - runStart) * compression;
                        if (s > sEnd) s = sEnd;
                        if (s < sStart) s = sStart;
                        simNow = new Date(s);
                    }
                } catch (e) { /* fallback на realNow для не-демо контекста */ }
            }
            document.querySelectorAll('.trip-timer').forEach(el => {
                const startedAtStr = el.dataset.startedAt;
                if (!startedAtStr) return;
                const startedAt = new Date(startedAtStr);
                const totalSeconds = Math.floor((simNow - startedAt) / 1000);
                if (totalSeconds < 0) return;
                const completedPauseSeconds = parseInt(el.dataset.pauseSeconds) || 0;
                let activePauseSeconds = 0;
                const activePauseStartStr = el.dataset.activePauseStart;
                if (activePauseStartStr) {
                    const activePauseStart = new Date(activePauseStartStr);
                    activePauseSeconds = Math.max(0, Math.floor((simNow - activePauseStart) / 1000));
                }
                const pauseSeconds = completedPauseSeconds + activePauseSeconds;
                const netSeconds = Math.max(0, totalSeconds - pauseSeconds);
                const hours = Math.floor(netSeconds / 3600);
                const minutes = Math.floor((netSeconds % 3600) / 60);
                const seconds = netSeconds % 60;
                let timeStr;
                if (hours > 0) { timeStr = `${hours}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`; }
                else { timeStr = `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`; }
                el.textContent = timeStr;
            });

            // Таймер активной паузы в колонке «Задержка»: тикает с момента
            // инициализации паузы (simNow — сим-часы, как у таймера рейса).
            document.querySelectorAll('.pause-timer').forEach(el => {
                const pauseStartStr = el.dataset.pauseStart;
                if (!pauseStartStr) return;
                const pauseStart = new Date(pauseStartStr);
                const seconds = Math.max(0, Math.floor((simNow - pauseStart) / 1000));
                const h = Math.floor(seconds / 3600);
                const m = Math.floor((seconds % 3600) / 60);
                const s = seconds % 60;
                el.textContent = h > 0
                    ? `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`
                    : `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
            });
        }
        setInterval(updateTripTimers, 1000);

        document.addEventListener('livewire:init', () => {
            updateTripTimers();

            Livewire.hook('morphed', () => {
                updateTripTimers();
            });

            if (window.Echo) {
                window.Echo.channel('dispatcher')
                    .listen('.truck-updated', (data) => { Livewire.dispatch('refresh-dispatcher-data'); })
                    .listen('.miner-productivity-updated', (eventData) => { Livewire.dispatch('miner-productivity-updated', { data: eventData }); })
                    // demo:reset завершился — данные смены очищены. Без этого графики
                    // аналитики/KPI остаются со старыми данными прошлой смены (Chart.js
                    // под wire:ignore не морфится, а .truck-updated новой смены придёт
                    // только при первом рейсе — до этого графики стейлые). refresh →
                    // loadData() → analytics_trends пересчитается пустым → morph-хук
                    // переинитит графики по пустому #analytics-data.
                    .listen('.shift-reset', () => { Livewire.dispatch('refresh-dispatcher-data'); });
            }
        });
    </script>
