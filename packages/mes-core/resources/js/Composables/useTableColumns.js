// 직접 그린 표( table )의 열 설정 — DataGrid 의 열 설정과 같은 창 · 같은 저장( 사용자 × 화면 × 키 ) ( 12-17 )
//   const { columns, ready, resizing, startResize, resetWidth, openSettings } = useTableColumns([{ name, header, width, minWidth?, lockHide?, … }], 'main')
//     columns : 설정을 입힌 열 전부( 순서 · header · width · hidden ) — 화면은 hidden 이 아닌 것만 그린다
//     ready   : 저장한 설정을 읽었나 ( 읽기 전에 그리면 너비가 한 번 튄다 )
//     머리 칸 경계 손잡이 : @pointerdown="e => startResize(e, c.name)" @dblclick="resetWidth(c.name)"
//   열마다 width 를 준다 ( 남는 폭을 채우는 열은 없다 )
import { ref, shallowRef, onMounted, onBeforeUnmount } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import GridColumnSettings from '@core/Components/Common/GridColumnSettings.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { applyGridSetting, toSetting } from '@core/Utils/gridSetting';

const WIDTH_MIN = 30, WIDTH_MAX = 800;   // 끌 때 ( 설정 창 · 서버는 20 ~ 2000 )
const CACHE = new Map();                 // 화면 · 키 → 설정 ( 화면을 다시 열 때 바로 그리게 )

export function useTableColumns(base, key = 'main') {
    const params     = { page: usePage().component, key };
    const cacheKey   = `${params.page}|${key}`;
    const modalStore = useModalStore();
    const ready   = ref(CACHE.has(cacheKey));
    const columns = shallowRef(applyGridSetting(base, CACHE.get(cacheKey) ?? null));

    function apply(list) {
        CACHE.set(cacheKey, list);
        columns.value = applyGridSetting(base, list);
    }
    onMounted(async () => {
        if (ready.value) return;
        try {
            const { data } = await window.axios.get(route('common.gridSetting.show'), { params });
            apply(data.columns ?? null);
        } catch (e) { /* 못 읽으면 기본 구성 */ }
        ready.value = true;
    });

    const save = (list) => window.axios.post(route('common.gridSetting.save'), { ...params, columns: list });
    function openSettings() {
        modalStore.open(GridColumnSettings, {
            modalTitle: '열 설정',
            columns: columns.value,
            onApply: async (list) => { await save(list); apply(list); },
            onReset: async () => { await window.axios.post(route('common.gridSetting.reset'), params); apply(null); },
        }, { size: 'lg' });
    }

    // ---- 너비 끌기 ( 놓으면 저장 · 저장에 실패해도 이 화면에서는 그대로 ) ----
    const resizing = ref('');
    let stop = null;
    const setWidth = (name, width) => {
        columns.value = columns.value.map(c => c.name === name ? { ...c, width: width ?? c._origWidth, _savedWidth: width } : c);
    };
    function keep() {
        const list = toSetting(columns.value);
        CACHE.set(cacheKey, list);
        save(list).catch(() => {});
    }
    function startResize(e, name) {
        if (e.button !== 0) return;
        e.preventDefault();
        stop?.();
        const x0 = e.clientX, col = columns.value.find(c => c.name === name), w0 = col.width;
        let moved = false;
        resizing.value = name;
        const move = (ev) => {
            const w = Math.min(WIDTH_MAX, Math.max(col.minWidth ?? WIDTH_MIN, Math.round(w0 + ev.clientX - x0)));
            if (!moved && w === w0) return;
            moved = true;
            setWidth(name, w);
        };
        const up = () => { stop?.(); if (moved) keep(); };
        stop = () => {
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', up);
            window.removeEventListener('pointercancel', up);
            resizing.value = '';
            stop = null;
        };
        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', up);
        window.addEventListener('pointercancel', up);
    }
    // 두 번 누르면 화면 기본 너비로
    function resetWidth(name) {
        if (!columns.value.find(c => c.name === name)?._savedWidth) return;
        setWidth(name, null);
        keep();
    }
    onBeforeUnmount(() => stop?.());

    return { columns, ready, resizing, startResize, resetWidth, openSettings };
}
