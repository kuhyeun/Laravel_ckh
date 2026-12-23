import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

// 브라우저 전체화면을 우선 사용한다. 지원하지 않는 환경에서는 창 안에서만 확대한다.
export function useMonitorFullscreen(target) {
    const native = ref(false);
    const expanded = ref(false);
    const busy = ref(false);
    const exitFailed = ref(false);
    const active = computed(() => native.value || expanded.value);

    function sync() {
        native.value = !!target.value && document.fullscreenElement === target.value;
        if (native.value) expanded.value = false;
        else exitFailed.value = false;
    }

    async function toggle() {
        const element = target.value;
        if (!element || busy.value) return;
        if (expanded.value) {
            expanded.value = false;
            return;
        }
        const exiting = document.fullscreenElement === element;
        busy.value = true;
        try {
            if (exiting) await document.exitFullscreen();
            else await element.requestFullscreen();
        } catch {
            if (exiting) exitFailed.value = true;
            else expanded.value = true;
        } finally {
            busy.value = false;
            sync();
        }
    }

    function escape(event) {
        if (event.key !== 'Escape' || event.defaultPrevented || !expanded.value) return;
        if (target.value?.querySelector(':fullscreen, [data-monitor-expanded]')) return;
        event.preventDefault();
        expanded.value = false;
    }

    onMounted(() => {
        sync();
        document.addEventListener('fullscreenchange', sync);
        document.addEventListener('keydown', escape);
    });
    onBeforeUnmount(() => {
        document.removeEventListener('fullscreenchange', sync);
        document.removeEventListener('keydown', escape);
    });

    return { active, expanded, busy, exitFailed, toggle };
}
