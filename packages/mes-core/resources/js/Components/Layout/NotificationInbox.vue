<!-- 내 알림 전체 ( 상단 종 [전체 보기] 창 본체 · 11-23 — 알림관리 화면에서 옮겨 옴 ) — 내 알림만 · 조회 + 읽음 표시
     - 지금 쌓이는 알림 : 출하 결재 요청( 승인할 수 있는 사람에게 ) · 승인 · 반려( 요청한 사람에게 ) — 받을지는 알림관리( 관리자 )에서
     - 행을 누르면 읽음 표시 후 그 화면을 「알림용 탭」 하나에 연다 ( 12-22 ) — 다음 알림도 같은 탭을 다시 쓴다 · 이 창은 닫지 않고 목록만 새로 ( 페이지 · 검색 그대로 )
       ( 검색어 = 문서 번호 · 주소 ?kw= ) · 고른 행 / 모두 읽음 · 종 밑 작은 목록은 지금 탭에서 이동 ( NotificationBell )
     - 상단 종과 같은 알림 ( 'mes:notifications' 로 종 숫자를 맞춘다 ) · 주소의 ?kw= 는 쓰지 않는다( 지금 화면의 검색어 ) -->
<template>
    <div class="mt-2 flex flex-col h-[70vh] min-h-0 text-gray-800 antialiased">
        <SearchBar :model-value="search" :url-keyword="false" :date-bases="[{ value: 'created', label: '알림 일시' }]" :fields="SEARCH_FIELDS" :loading="loading" :blank="blankFilters" @search="loadFirstPage">
            <BaseSelect v-model="search.kind" :options="kindOptions" class="w-36" />
            <BaseSelect v-model="search.read" :options="READ_OPTIONS" class="w-28" />
        </SearchBar>

        <div class="flex-1 min-h-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">알림 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건 · 안 읽음 {{ unread }} · 행을 누르면 알림용 탭에서 그 화면을 엽니다</span></span>
                <div class="flex items-center gap-1.5">
                    <BaseButton variant="secondary" :disabled="!unread" @click="readChecked">고른 행 읽음</BaseButton>
                    <BaseButton variant="secondary" :disabled="!unread" @click="readAll">모두 읽음</BaseButton>
                </div>
            </div>
            <DataGrid :loading="loading" class="flex-1 inbox-grid" :data="rows" :columns="columns" :pagination="paging" :options="{ rowHeaders: 'checkbox' }"
                empty-text="알림이 없습니다." @row-click="go" @select="(r) => checked = r" @page="onPage" @sort="onSort" />
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import { useToast } from '@core/Composables/useToast';
import { COLORS } from '@core/Utils/colors';

const { showFlash } = useToast();
// 알림용 탭 이름 — 같은 이름으로 열면 새 탭을 만들지 않고 그 탭의 화면을 바꾼다
const NOTICE_TAB = 'mes-notice';

const SEARCH_FIELDS = [{ value: 'title', label: '제목 · 내용' }, { value: 'no', label: '문서 번호' }, { value: 'actor', label: '보낸 사람' }];
const READ_OPTIONS  = [{ value: '', label: '읽음 전체' }, { value: 'N', label: '안 읽음' }, { value: 'Y', label: '읽음' }];
const blankFilters = () => ({ kind: '', read: '' });
const search = reactive({ date_basis: 'created', from: '', to: '', keyword: '', ...blankFilters() });

const kinds = ref([]);
const kindOptions = computed(() => [{ value: '', label: '종류 전체' }, ...kinds.value]);

// 종류 색 : 끝말로 ( 출하 결재 · 나중의 다른 결재 같이 )
const KIND_COLOR = { _REQUEST: COLORS.amber700, _APPROVED: COLORS.green600, _REJECTED: COLORS.red600,
    _CREATED: COLORS.blue700, _RECEIVED: COLORS.blue700, _UPDATED: '#6d28d9', _DONE: COLORS.green600, _CANCELED: COLORS.red600 };   // 업무 알림 ( 11-27 )
const kindColor  = (kind) => Object.entries(KIND_COLOR).find(([end]) => kind?.endsWith(end))?.[1] ?? COLORS.gray800;
const esc = (s) => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const columns = [
    { header: '알림 일시', name: 'created_at', width: 150, align: 'center', sortable: true },
    { header: '종류', name: 'kind', width: 150, align: 'center', sortable: true,
      formatter: ({ row }) => `<span style="color:${kindColor(row.kind)};font-weight:600">${esc(row.kind_name)}</span>` },
    { header: '제목', name: 'title', minWidth: 240, sortable: true,
      formatter: ({ row }) => `<span style="${row.read_at ? '' : 'font-weight:700'}">${esc(row.title)}</span>` },
    { header: '내용', name: 'body', minWidth: 260, escapeHTML: true },
    { header: '보낸 사람', name: 'actor_name', width: 110, align: 'center', sortable: true, escapeHTML: true },
    { header: '읽음', name: 'read_at', width: 150, align: 'center', sortable: true,
      formatter: ({ value }) => value ? esc(value) : `<span style="color:${COLORS.blue600};font-weight:600">안 읽음</span>` },
];

const rows    = ref([]);
const checked = ref([]);
const unread  = ref(0);
const loading = ref(false);
const paging  = reactive({ page: 1, perPage: 50, total: 0 });
const sort    = reactive({ key: '', dir: '' });

function params(extra = {}) {
    const { date_basis, ...rest } = search;
    const p = { ...rest, ...extra };
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}
async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('common.notifications.list'), { params: params({ page: paging.page, perPage: paging.perPage }) });
        rows.value   = data.rows ?? [];
        paging.total = data.total ?? 0;
        paging.page  = data.page ?? 1;
        setUnread(data.unread ?? 0);
    } catch (e) {
        showFlash('알림을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
function loadFirstPage() { paging.page = 1; load(); }
function onPage({ page: p, perPage }) { paging.page = p; paging.perPage = perPage; load(); }
function onSort({ key, dir }) { sort.key = key; sort.dir = dir; loadFirstPage(); }

// 종 숫자도 맞춘다
function setUnread(n) {
    unread.value = n;
    window.dispatchEvent(new CustomEvent('mes:notifications', { detail: { unread: n, from: 'manage' } }));
}

async function go(row) {
    if (!row?.notification_idx) return;
    if (!row.read_at) {
        try { setUnread((await window.axios.post(route('common.notifications.read', row.notification_idx))).data.unread ?? unread.value); } catch (e) { /* 이동은 */ }
    }
    if (row.url) window.open(row.url, NOTICE_TAB)?.focus();
    else showFlash('이동할 화면이 없거나 그 화면의 권한이 없습니다.', true);
    load();   // 읽음 표시를 목록에 ( 이 창은 그대로 )
}

async function markRead(idxs) {
    try {
        const { data } = await window.axios.post(route('common.notifications.readAll'), idxs ? { idxs } : {});
        setUnread(data.unread ?? 0);
        load();
    } catch (e) {
        showFlash('읽음 표시를 하지 못했습니다.', true);
    }
}
function readChecked() {
    const idxs = checked.value.map(r => r.notification_idx).filter(Boolean);
    if (!idxs.length) { showFlash('읽음으로 할 행을 고르세요.', true); return; }
    markRead(idxs);
}
function readAll() { markRead(null); }

onMounted(async () => {
    try {
        kinds.value = (await window.axios.get(route('common.notifications.formData'))).data.kinds ?? [];
    } catch (e) { /* 거르기 없이도 조회된다 */ }
});
</script>

<style scoped>
/* 행을 누르면 그 화면으로 — 손가락 커서 ( 12-22 ) · 체크박스 칸은 그대로 */
.inbox-grid :deep(.tui-grid-body-area .tui-grid-cell:not(.tui-grid-cell-row-header)) { cursor: pointer; }
</style>
