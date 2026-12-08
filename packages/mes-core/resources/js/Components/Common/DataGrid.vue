<!-- 재사용 데이터 그리드 ( TUI Grid / useGrid 기반 ) — 화면정의 CMP-01 MesGrid
     - data 를 받아 렌더만 한다 ( 조회는 화면이 한다 ). data 가 바뀌면 resetData
     - 행 클릭 → row-click ( 행 객체 )
     - 오른쪽 클릭 메뉴는 복사( 셀 · 열 · 행 )만 — 내보내기는 ExcelExportButton 하나로 ( 양식 · 서버 페이징 전체를 반영하는 쪽 )
     - 체크박스( options.rowHeaders: 'checkbox' ) 선택이 바뀌면 → select ( 선택된 행 배열 ). 데이터가 바뀌면 [] 로 다시 알린다
     - pagination { page, perPage, total } 을 주면 서버 페이징 : 아래 페이지 바 → page { page, perPage }
       이때 열에 sortable: true 를 주면 그리드가 직접 정렬하지 않고 → sort { key, dir } ( 서버가 정렬 )
     - empty-text : 결과 0건일 때 문구
     - 트리( options.treeColumnOptions ) : 하위 행이 있는 행은 트리 칸을 누르면 펼침 / 접기 ( row-click 대신 ). 아이콘은 그리드가 처리
       빈 _children( [] )은 지운다 — 남아 있으면 하위 행이 없는데도 펼침 아이콘이 생긴다
     - 엑셀은 ExcelExportButton 을 화면의 목록 머리에 둔다 ( columns · data 를 그대로 넘긴다 )
     - setting-key : 사용자별 열 설정( 표시 · 이름 · 순서 · 너비 — 사용자 × 화면 × 키 ) 켜기. 오른쪽 클릭 "열 설정…" · GridSettingButton
       열에 lockHide: true 를 주면 숨길 수 없다 / 끌어서 바꾼 너비는 저장된다 / 엑셀은 ExcelExportButton :grid 로 이 설정을 따른다
     - active-field · active-key : 지금 고른 행 하나만 색칠( row-selected ) — 목록 · 상세가 나란한 화면 ( 데이터가 바뀌어도 다시 찾아 칠한다 )
     - loading : 조회 중이면 그리드 위를 덮고 "불러오는 중…" ( 0.3 초가 넘을 때만 — 짧은 조회는 깜빡이지 않게 · useDelayedBusy )
     - 기능은 더하기만 한다 — 새 prop 을 안 쓰는 화면은 예전과 같다 ( 공통컴포넌트 §7 ) -->
<template>
    <div class="flex flex-col min-h-0">
        <!-- 그리드 자리 : TUI 의 fitToParent 는 그리드 요소의 바로 위 부모 높이에 맞춘다 → 페이징 바를 뺀 이 칸만 부모가 되게 감싼다 -->
        <div class="relative flex-1 min-h-0">
            <div ref="gridContainer" class="absolute inset-0 overflow-hidden" :class="{ 'mes-grid-pending': !loadedOnce }"></div>
            <!-- 조회 중 : 앞 결과를 가리고 알림 ( 끝나면 새 목록 ) — 첫 조회 때는 가릴 앞 결과가 없어 띄우지 않는다( 12-01 · 빈 그리드 → 덮개 → 목록으로 깜빡였다 ) -->
            <div v-if="showLoading && loadedOnce" class="absolute inset-0 z-10 flex items-center justify-center bg-white/75" aria-live="polite">
                <div class="flex items-center gap-2 px-4 py-2 rounded-md border border-gray-200 bg-white shadow-sm text-sm text-gray-600">
                    <svg class="w-4 h-4 animate-spin text-blue-600" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25" />
                        <path d="M22 12a10 10 0 0 1-10 10" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
                    </svg>
                    불러오는 중…
                </div>
            </div>
        </div>

        <!-- 서버 페이징 바 -->
        <div v-if="pagination" class="flex items-center justify-between gap-2 px-3 py-2.5 border-t text-sm text-gray-600 shrink-0">
            <span class="whitespace-nowrap shrink-0">총 <b>{{ total.toLocaleString() }}</b> 건</span>
            <div class="flex items-center gap-1">
                <button type="button" class="pg-btn" :disabled="current <= 1" @click="go(1)">«</button>
                <button type="button" class="pg-btn" :disabled="current <= 1" @click="go(current - 1)">‹</button>
                <button
                    v-for="p in pageNumbers"
                    :key="p"
                    type="button"
                    class="pg-btn"
                    :class="{ 'is-current': p === current }"
                    @click="go(p)"
                >{{ p }}</button>
                <button type="button" class="pg-btn" :disabled="current >= lastPage" @click="go(current + 1)">›</button>
                <button type="button" class="pg-btn" :disabled="current >= lastPage" @click="go(lastPage)">»</button>
            </div>
            <select class="shrink-0 h-8 border border-gray-300 rounded px-2 text-sm cursor-pointer" :value="perPage" @change="e => changePerPage(Number(e.target.value))">
                <option v-for="n in PER_PAGE_OPTIONS" :key="n" :value="n">{{ n }}개씩</option>
            </select>
        </div>
    </div>
</template>

<script>
// 열 설정 기억 ( 화면 · 키 → 설정 ) — 모든 DataGrid 가 같이 쓴다( 모듈 하나 ) · 브라우저를 새로 고치면 다시 읽는다 ( 12-01 )
const SETTING_CACHE = new Map();
// 내 열 설정 전부 ( 12-04 ) — 세션에 한 번 · 같이 뜨는 그리드들은 같은 요청을 기다린다 · 실패하면 다음에 다시
let ALL_SETTINGS = null;
function loadAllSettings() {
    ALL_SETTINGS ??= window.axios.get(route('common.gridSetting.show'), { params: { all: 1 } })
        .then(({ data }) => data.settings ?? {})
        .catch((e) => { ALL_SETTINGS = null; throw e; });
    return ALL_SETTINGS;
}
</script>

<script setup>
import { decorateColumns } from '@core/Utils/gridColumns';
import { ref, shallowRef, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import { useGrid } from '@core/Composables/useGrid';
import { useDelayedBusy } from '@core/Composables/useDelayedBusy';
import { useModalStore } from '@core/Stores/modalStore';
import GridColumnSettings from '@core/Components/Common/GridColumnSettings.vue';
import { applyGridSetting, toSetting, isFlex, fitFlex } from '@core/Utils/gridSetting';

const PER_PAGE_OPTIONS = [20, 50, 100, 200];

const props = defineProps({
    data:       { type: Array,   default: () => [] },
    columns:    { type: Array,   required: true },
    options:    { type: Object,  default: () => ({}) },
    pagination: { type: Object,  default: null },    // { page, perPage, total } — 있으면 서버 페이징
    emptyText:  { type: String,  default: '' },
    settingKey: { type: String,  default: '' },      // 있으면 사용자별 열 설정 ( 한 화면에 그리드가 여럿이면 다르게 )
    activeField: { type: String, default: '' },      // 지금 고른 행 표시 : row[activeField] === activeKey 인 행 하나만 색칠 ( row-selected )
    activeKey:   { type: [String, Number], default: null },
    loading:     { type: Boolean, default: false },   // 조회 중 표시
});

const emit = defineEmits(['row-click', 'grid-mounted', 'select', 'page', 'sort']);

const gridContainer = ref(null);
const showLoading   = useDelayedBusy(() => props.loading);
// 첫 조회가 끝났나 ( 12-01 ) — 그 전에는 「결과 없음」 문구 · 조회 중 덮개를 띄우지 않는다
//   끝난 것으로 보는 때 : 데이터가 들어옴 · 조회 중 → 끝 · 처음부터 데이터가 있음 · 조회 없는 그리드( 2.5 초 안에 조회가 안 시작 )
const loadedOnce = ref((props.data ?? []).length > 0);
let firstTimer = setTimeout(() => { if (!props.loading) loadedOnce.value = true; }, 2500);
watch(() => props.loading, (on, was) => { if (on) clearTimeout(firstTimer); if (was && !on) loadedOnce.value = true; });
onBeforeUnmount(() => clearTimeout(firstTimer));
const { gridInstance, setGrid, autoResizeGrid } = useGrid();

// 오른쪽 클릭 메뉴 : 그리드 기본 메뉴에서 내보내기( TXT · CSV · 엑셀 )를 뺀 복사만
//   기본 내보내기는 양식을 모르고, 서버 페이징이면 현재 페이지만 나간다
//   ( tui-grid 가 끌고 오는 xlsx 는 취약점 때문에 빈 패키지로 바꿨다 — src/vendor-stubs/xlsx. 기본 엑셀 내보내기는 켜도 동작하지 않는다 )
const copyOnlyContextMenu = () => [[
    { name: 'copy',        label: '복사',    action: 'copy' },
    { name: 'copyColumns', label: '열 복사', action: 'copyColumns' },
    { name: 'copyRows',    label: '행 복사', action: 'copyRows' },
]];

// ---- 열 설정 ( setting-key ) ----
const page        = usePage();
const modalStore  = useModalStore();
const gridColumns = shallowRef(decorateColumns(props.columns));   // 그리드에 준 열 ( 설정 적용 ) — 엑셀도 이것을 쓴다 ( 열 객체는 반응형으로 감싸지 않는다 — TUI 에 그대로 )
const settable    = () => gridColumns.value.filter(c => c._origHeader !== undefined);
const settingParams = () => ({ page: page.component, key: props.settingKey });
// 설정에 쓰는 화면 열 : 트리 펼침 열은 숨기면 트리가 깨지므로 늘 잠근다
const baseColumns = () => {
    const tree = props.options?.treeColumnOptions?.name;
    const cols = decorateColumns(props.columns);   // 공통 규칙 : 글자 열 … · 규격 / 재질 빈 칸 "-" ( Utils/gridColumns )
    return tree ? cols.map(c => c.name === tree ? { ...c, lockHide: true } : c) : cols;
};

let savedSetting = null;   // 마지막으로 읽거나 저장한 열 설정 — 열( props.columns )이 바뀌어도 다시 입힌다
// 읽은 열 설정은 기억 ( 12-01 · 화면을 다시 열 때 서버를 기다리지 않고 바로 그리드 — 빈 칸으로 기다리다 그려져 깜빡였다 )
const cacheKey = () => `${settingParams().page}|${settingParams().key}`;
async function loadSetting() {
    if (SETTING_CACHE.has(cacheKey())) return savedSetting = SETTING_CACHE.get(cacheKey());
    try {
        // 처음 한 번 내 열 설정 전부를 받아 둔다 ( 12-04 · 전 : 화면 · 그리드마다 한 번씩 요청 ) — 없는 화면 · 키는 「설정 없음」
        const all = await loadAllSettings();
        const v = all[cacheKey()] ?? null;
        SETTING_CACHE.set(cacheKey(), v);
        return savedSetting = v;
    } catch (e) {
        return null;   // 못 읽으면 기본 구성
    }
}
// setColumns 는 TUI 안에서 정렬을 풀며 beforeUnsort 를 낸다 → 그걸 「사용자가 정렬을 풀었다」로 알면 다시 조회했다( 12-01 · 화면이 뜰 때 두 번 조회 )
let applyingColumns = false;
function applyColumns(cols) {
    gridColumns.value = cols;
    applyingColumns = true;
    try { gridInstance.value?.setColumns(cols); } finally { applyingColumns = false; }
}
async function saveSetting(list) {
    await window.axios.post(route('common.gridSetting.save'), { ...settingParams(), columns: list });
    SETTING_CACHE.set(cacheKey(), list);
}

function openSettings() {
    if (!props.settingKey) return;
    modalStore.open(GridColumnSettings, {
        modalTitle: '열 설정',
        columns: settable(),
        onApply: async (list) => {
            await saveSetting(list);
            savedSetting = list;
            applyColumns(applyGridSetting(baseColumns(), list));
        },
        onReset: async () => {
            await window.axios.post(route('common.gridSetting.reset'), settingParams());
            savedSetting = null;
            SETTING_CACHE.set(cacheKey(), null);
            applyColumns(applyGridSetting(baseColumns(), null));
        },
    }, { size: 'lg' });
}

// 끌어서 바꾼 너비 : 잠깐 모았다가 저장
//   남는 폭을 채우는 열( 코드에 width 없음 · minWidth )을 끌면 그 너비로 고정 · 남는 폭은 다른 채우는 열이 나눈다 ( 12-03 · fitFlex )
//   채우는 열이 다 고정되면 하나는 다시 채우게 → 손잡이를 놓은 뒤에 열을 다시 입힌다 ( 오른쪽이 비지 않게 )
//   minWidth 밑으로는 줄지 않는다 ( TUI 가 끄는 동안 막는다 )
//   ( 12-03 고침 : 전에는 끄다가 200ms 멈추면 끄는 도중에 열을 다시 입혀 너비가 줄었다 늘었다 했다 → 놓을 때 한 번만 )
let widthTimer = null;
let resizeDragging = false;
let pendingRelayout = null;   // 놓으면 다시 입힐 끈 열 이름
function onColumnResize(ev) {
    (ev.resizedColumns ?? []).forEach(({ columnName, width }) => {
        const c = gridColumns.value.find(x => x.name === columnName && x._origHeader !== undefined);
        if (!c) return;
        c._savedWidth = Math.round(width);
        c.width = Math.round(width);
        if (isFlex(c)) pendingRelayout = columnName;
    });
    clearTimeout(widthTimer);
    widthTimer = setTimeout(() => saveSetting(toSetting(gridColumns.value)).catch(() => {}), 800);
    if (!resizeDragging) flushRelayout();   // 손잡이 밖에서 바뀐 너비 ( 두 번 눌러 되돌리기 등 )
}
function flushRelayout() {
    if (!pendingRelayout) return;
    const keep = pendingRelayout;
    pendingRelayout = null;
    applyColumns(fitFlex(gridColumns.value, keep));
}
function onResizeHandleDown(ev) {
    if (ev.button !== 0 || !ev.target?.closest?.('.tui-grid-column-resize-handle')) return;
    resizeDragging = true;
    document.addEventListener('mouseup', () => { resizeDragging = false; setTimeout(flushRelayout, 0); }, { once: true, capture: true });
}
onBeforeUnmount(() => { clearTimeout(widthTimer); });

// 칸이 아닌 곳( 그리드 바깥 · 그리드 안 빈 곳 · 머리 )을 누르면 칸 포커스 · 선택 테두리를 뺀다
//   오른쪽 클릭 메뉴( 복사는 포커스 칸을 쓴다 ) · 편집기 · 그리드 달력은 그대로 둔다
const KEEP_FOCUS = 'td.tui-grid-cell, .tui-grid-context-menu, .tui-grid-layer-editing, .tui-datepicker';
function onDocPointerDown(ev) {
    const grid = gridInstance.value;
    if (!grid || !gridContainer.value) return;
    const t = ev.target;
    if (gridContainer.value.contains(t) && t.closest?.(KEEP_FOCUS)) return;
    if (t.closest?.('.tui-grid-context-menu, .tui-datepicker')) return;   // 메뉴 · 달력이 body 로 나가 있을 때
    // TUI 가 빈 곳( cell-dummy )을 눌렀을 때 하는 순서와 같다 — 편집 저장 → 포커스 → 끌어 고른 범위 ( 범위는 공개 API 가 없어 dispatch )
    grid.dispatch?.('saveAndFinishEditing');
    grid.blur();
    grid.dispatch?.('initSelection');
}
onMounted(() => document.addEventListener('pointerdown', onDocPointerDown, true));
onBeforeUnmount(() => document.removeEventListener('pointerdown', onDocPointerDown, true));

const exportColumns = computed(() => gridColumns.value);

defineExpose({ gridInstance, openSettings, exportColumns });

// 빈 _children 은 지운다 ( 아래 단계까지 )
//   TUI 가 행에 덧붙인 내부 값( _attributes · rowKey … )도 걷어 낸 새 행으로 ( 12-02 )
//   — 탭을 오가 그리드를 다시 만들 때 화면이 들고 있던 같은 행을 다시 넘기면, 이전 그리드가 붙인 트리 연결이 남아 있어
//     새 그리드가 트리를 끝없이 다시 만들다 메모리가 바닥났다 ( 입고관리 : 입고 대기 → 입고 목록 )
//   _attributes 는 화면이 넣는 값( 행 색 className · 체크 막기 checkDisabled · disabled · 펼침 expanded )만 남긴다 — 트리 연결 · 행 번호는 TUI 가 붙인 것
const TUI_KEYS   = ['_relationListItemMap', '_disabledPriority', 'rowKey', 'sortKey', 'uniqueKey', 'rowSpanMap'];
const ATTR_KEEP  = ['className', 'checkDisabled', 'disabled', 'expanded'];
function cleanRow(r) {
    if (!r || typeof r !== 'object') return r;
    const out = { ...r };
    TUI_KEYS.forEach(k => delete out[k]);
    if (out._attributes) {
        const a = {};
        ATTR_KEEP.forEach(k => { if (out._attributes[k] !== undefined) a[k] = out._attributes[k]; });
        out._attributes = a;
    }
    return out;
}
function treeRows(rows) {
    return (rows ?? []).map(r => {
        const row = cleanRow(r);
        if (!Array.isArray(row._children)) return row;
        if (!row._children.length) {
            delete row._children;
            return row;
        }
        row._children = treeRows(row._children);
        return row;
    });
}

function emitSelect() {
    emit('select', gridInstance.value?.getCheckedRows() ?? []);
}

onMounted(async () => {
    if (props.settingKey) {
        const saved = await loadSetting();
        if (!gridContainer.value) return;   // 읽는 사이 화면을 떠났다
        gridColumns.value = applyGridSetting(baseColumns(), saved);
    }
    setGrid(gridContainer, {
        // useGrid 기본값은 scroll 이 꺼져 있어( scrollX/Y:false ) 여기서 켠다.
        // bodyHeight:'fitToParent' → 부모(컨테이너) 높이에 맞추고 넘치면 내부 스크롤
        scrollX: true,
        scrollY: true,
        bodyHeight: 'fitToParent',
        columns: gridColumns.value,
        contextMenu: props.settingKey
            ? () => [...copyOnlyContextMenu(), [{ name: 'columnSetting', label: '열 설정…', action: openSettings }]]
            : copyOnlyContextMenu,   // 화면이 options.contextMenu 로 바꿀 수 있다
        // 정렬은 sortable: true 를 준 열만. useGrid 기본값( false )이면 TUI 가 DataSource( 서버 API ) 경로로 가서 오류가 난다
        //   서버 페이징이면 beforeSort 에서 막고 sort 이벤트로 알린다 ( 이 이벤트는 client 경로에서만 나온다 )
        useClientSort: true,
        data: treeRows(props.data),
        ...props.options,
    });
    autoResizeGrid(gridContainer, gridInstance.value);
    applyEmptyText();

    const grid = gridInstance.value;

    const treeColumn = props.options?.treeColumnOptions?.name;
    grid?.on('click', (ev) => {
        if (ev.rowKey == null) return;   // 헤더 · 빈 영역
        // 행 헤더( _checked 체크박스, _number 등 ) 클릭은 무시
        if (ev.columnName?.startsWith('_')) return;
        // 트리 칸 : 하위 행이 있으면 펼침 / 접기 ( 아이콘을 누른 것은 그리드가 이미 처리 )
        if (treeColumn && ev.columnName === treeColumn && grid.getChildRows(ev.rowKey)?.length) {
            if (!ev.nativeEvent?.target?.closest?.('.tui-grid-btn-tree')) {
                // 펼침 상태는 _attributes.tree.expanded ( TUI tree.isExpanded )
                grid.getRow(ev.rowKey)?._attributes?.tree?.expanded ? grid.collapse(ev.rowKey) : grid.expand(ev.rowKey);
            }
            return;
        }
        if (ev.nativeEvent?.target?.closest?.('.tui-grid-btn-tree')) return;
        const row = grid.getRow(ev.rowKey);
        if (row) emit('row-click', row, ev.columnName);   // 두 번째 = 누른 칸 이름 ( 칸마다 다른 동작 — 11-25 )
    });

    // 트리를 펼쳐도 트리 칸 너비는 그대로 ( 12-08 )
    //   TUI 는 펼칠 때 하위 행 글자에 맞춰 트리 칸을 넓힌다 — formatter 의 HTML 태그까지 글자로 재서 훌쩍 넓어지고 접어도 안 줄었다
    //   expand 는 넓히기 전에 온다 → 그때 너비를 기억했다가 화면을 그리기 전에 되돌린다 ( 끌어서 바꾼 너비도 그대로 )
    let treeWidth = null;
    if (treeColumn) grid?.on('expand', () => {
        const col = grid.store?.column?.allColumnMap?.[treeColumn];
        if (!col || treeWidth) return;   // 여러 행을 한꺼번에 펼치면 처음 너비만
        treeWidth = { baseWidth: col.baseWidth, fixedWidth: col.fixedWidth };
        queueMicrotask(() => {
            const now = grid.store?.column?.allColumnMap?.[treeColumn];
            if (now) Object.assign(now, treeWidth);
            treeWidth = null;
        });
    });

    ['check', 'uncheck', 'checkAll', 'uncheckAll'].forEach(ev => grid?.on(ev, emitSelect));
    if (props.settingKey) grid?.on('columnResize', onColumnResize);
    gridContainer.value?.addEventListener('mousedown', onResizeHandleDown, true);

    // 서버 페이징이면 정렬도 서버가 한다 ( 그리드의 자체 정렬을 막고 알리기만 )
    //   막으면 그리드의 정렬 상태가 그대로라 ascending 이 늘 같은 값으로 온다 → 방향은 여기서 기억해 번갈아 보낸다
    grid?.on('beforeSort', (ev) => {
        if (!props.pagination) return;
        ev.stop();
        if (applyingColumns) return;
        const dir = (serverSort.key === ev.columnName && serverSort.dir === 'asc') ? 'desc' : 'asc';
        serverSort.key = ev.columnName;
        serverSort.dir = dir;
        emit('sort', { key: ev.columnName, dir });
    });
    // 같은 열 세 번째 클릭( 내림 → 해제 ) : 그리드만 풀리고 서버는 그대로였다 → 기본 정렬로 다시 조회 ( 11-25 )
    grid?.on('beforeUnsort', (ev) => {
        if (!props.pagination) return;
        ev.stop();
        if (applyingColumns) return;   // 열을 다시 입히며 TUI 가 낸 것 — 사용자 동작 아님 ( 다시 조회하지 않는다 )
        serverSort.key = '';
        serverSort.dir = '';
        emit('sort', { key: '', dir: '' });
    });

    paintActive();
    emit('grid-mounted', grid);
});

// 외부 columns 변경 → 열 다시 그림 ( 저장된 열 설정 그대로 · 코드 검사 B-7 — 전에는 :key 로 다시 만들어야만 바뀌었다 )
watch(() => props.columns, () => {
    if (!gridInstance.value) return;
    applyColumns(applyGridSetting(baseColumns(), savedSetting));
});

// 외부 data 변경 → 그리드 갱신 ( 체크가 풀리므로 선택도 비었다고 알린다 )
watch(() => props.data, (next) => {
    // 서버 정렬 : beforeSort 를 막아 그리드 정렬 상태가 그대로라 화살표 색이 안 바뀌었다 ( 11-25 )
    //   → 새 데이터와 함께 "이 열 · 이 방향" 상태만 넘긴다 ( resetData 는 상태만 바꾸고 다시 정렬하지 않는다 — 서버 순서 그대로 )
    const sortCol = props.pagination && serverSort.key ? gridInstance.value?.getColumn(serverSort.key) : null;
    gridInstance.value?.resetData(treeRows(next), sortCol?.sortable
        ? { sortState: { columnName: serverSort.key, ascending: serverSort.dir === 'asc', multiple: false } }
        : undefined);
    activeRowKey = null;   // resetData 가 행 클래스를 지웠다
    paintActive();
    emit('select', []);
    loadedOnce.value = true;
});

// ---- 지금 고른 행 ( active-field · active-key ) ----
let activeRowKey = null;
function paintActive() {
    const grid = gridInstance.value;
    if (!grid || !props.activeField) return;
    if (activeRowKey !== null) grid.removeRowClassName(activeRowKey, 'row-selected');
    const hit = props.activeKey === null || props.activeKey === ''
        ? null
        : grid.findRows(r => String(r[props.activeField]) === String(props.activeKey))[0];
    activeRowKey = hit ? hit.rowKey : null;
    if (activeRowKey !== null) grid.addRowClassName(activeRowKey, 'row-selected');
}
watch(() => props.activeKey, paintActive);

// ---- 빈 결과 문구 ----
function applyEmptyText() {
    if (!props.emptyText || !gridContainer.value) return;
    gridContainer.value.style.setProperty('--mes-grid-empty', JSON.stringify(props.emptyText));
    gridContainer.value.classList.add('mes-grid-has-empty');
}

// ---- 서버 페이징 ----
const serverSort = { key: '', dir: '' };   // 서버 정렬 마지막 열 · 방향
const current  = computed(() => Number(props.pagination?.page) || 1);
const perPage  = computed(() => Number(props.pagination?.perPage) || 50);
const total    = computed(() => Number(props.pagination?.total) || 0);
const lastPage = computed(() => Math.max(1, Math.ceil(total.value / perPage.value)));
// 현재 페이지 주변 5개
const pageNumbers = computed(() => {
    const start = Math.max(1, Math.min(current.value - 2, lastPage.value - 4));
    return Array.from({ length: Math.min(5, lastPage.value) }, (_, i) => start + i);
});

function go(page) {
    if (page < 1 || page > lastPage.value || page === current.value) return;
    emit('page', { page, perPage: perPage.value });
}
function changePerPage(n) {
    emit('page', { page: 1, perPage: n });
}
</script>

<style scoped>
.pg-btn {
    min-width: 34px;
    height: 32px;
    padding: 0 10px;
    border: 1px solid theme('colors.gray.300');
    border-radius: 4px;
    background: theme('colors.white');
}
.pg-btn:disabled { opacity: .4; cursor: default; }
.pg-btn:not(:disabled):hover { background: theme('colors.blue.50'); }
/* 현재 페이지 ( scoped 배경이 Tailwind 클래스를 이기므로 여기서 칠한다 ) */
.pg-btn.is-current,
.pg-btn.is-current:hover { background: theme('colors.blue.600'); border-color: theme('colors.blue.600'); color: theme('colors.white'); }


/* 첫 조회 전 : TUI 의 「결과 없음」 층을 감춘다 ( 12-01 ) */
.mes-grid-pending :deep(.tui-grid-layer-state) { visibility: hidden; }
/* 빈 결과 문구 ( TUI 기본 문구를 바꾼다 ) */
.mes-grid-has-empty :deep(.tui-grid-layer-state-content p) { font-size: 0; }
.mes-grid-has-empty :deep(.tui-grid-layer-state-content p)::after {
    content: var(--mes-grid-empty);
    font-size: 13px;
}
</style>
