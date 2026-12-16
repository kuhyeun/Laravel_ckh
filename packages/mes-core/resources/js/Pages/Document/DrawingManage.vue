<!-- 도면 버전 관리 ( 11001 · 11-27 ) / DATA 관리 > 도면 버전 관리 ( 서버 DrawingController · 파일 = 공용 첨부 ref_type drawing_version )
     - 왼쪽 : 제품 품목( 완제품 · 반제품 ) — 최신 버전( 가장 나중에 등록 ) · 등록일 · 버전 수 · 파일 수 · 찾기( 품번 · 품명 · 규격 ) · [도면 없음만]
     - 오른쪽 : 고른 품목의 버전( 최신순 ) — 최신은 펼쳐 두고 나머지는 눌러 펼친다 · 버전마다 파일( 받기 · 더하기 · 지우기 — AttachFiles )
       [+ 새 버전] · [수정]( 번호 · 비고 ) = DrawingVersionForm · [삭제] = 버전과 파일을 같이 ( 삭제 권한 )
     - 버전 번호 : 비우면 V1 · V2 … · 직접 입력 가능 -->
<template>
    <div class="flex flex-1 min-h-0 gap-3 text-gray-800 antialiased">
        <!-- 품목 -->
        <section class="w-[46%] min-w-[420px] flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center gap-2 px-3 py-2 bg-gray-50/70 border-b border-gray-200 shrink-0">
                <span class="text-sm font-semibold text-gray-600 shrink-0">제품 품목 <span class="text-xs font-normal text-gray-400">{{ rows.length.toLocaleString() }}</span></span>
                <div class="flex-1"></div>
                <!-- 검색 조건 · 검색어 ( 11-30 · 통합검색 = 전부 ) -->
                <BaseSelect v-model="searchField" :options="SEARCH_FIELDS" size="md" class="w-28 shrink-0" />
                <BaseInput v-model="keyword" size="md" class="w-44" placeholder="검색어를 입력하세요" @keyup.enter="load" />
                <label class="inline-flex items-center gap-1 text-xs text-gray-600 cursor-pointer whitespace-nowrap">
                    <input type="checkbox" class="accent-blue-600" true-value="Y" false-value="" v-model="noDrawing" @change="load" /> 도면 없음만
                </label>
                <BaseButton size="sm" variant="secondary" :disabled="loading" @click="load">조회</BaseButton>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <DataGrid ref="grid" :loading="loading" setting-key="items" class="flex-1" :data="rows" :columns="columns"
                    active-field="item_idx" :active-key="item?.item_idx ?? null"
                    empty-text="제품 품목이 없습니다." @row-click="pick" />
            </div>
        </section>

        <!-- 버전 -->
        <section class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <p v-if="!item" class="m-auto text-sm text-gray-400">왼쪽에서 품목을 고르세요.</p>
            <template v-else>
                <div class="flex items-center gap-2 px-3 py-2 bg-gray-50/70 border-b border-gray-200 shrink-0">
                    <span class="text-sm font-semibold text-gray-800 truncate">{{ itemLabel(item) }}</span>
                    <span v-if="item.item_spec" class="text-xs text-gray-400 truncate">{{ item.item_spec }}</span>
                    <span class="text-xs text-gray-400 shrink-0">버전 {{ vLoading ? '…' : versions.length }}</span>
                    <div class="flex-1"></div>
                    <BaseButton v-if="canWrite" size="sm" variant="primary" :disabled="vLoading" @click="openForm(null)">+ 새 버전</BaseButton>
                </div>
                <div class="flex-1 min-h-0 overflow-y-auto p-3 space-y-2">
                    <p v-if="vLoading" class="py-8 text-center text-sm text-gray-400">불러오는 중…</p>
                    <p v-else-if="!versions.length" class="py-8 text-center text-sm text-gray-400 border border-dashed rounded">
                        등록된 도면이 없습니다.<template v-if="canWrite"> [+ 새 버전] 으로 등록하세요. 버전 번호를 비우면 V1 부터 매깁니다.</template>
                    </p>
                    <div v-for="v in versions" :key="v.drawing_version_idx" class="border rounded" :class="v.is_latest ? 'border-blue-200' : 'border-gray-200'">
                        <div class="flex items-center gap-2 px-3 py-2 cursor-pointer select-none" :class="v.is_latest ? 'bg-blue-50/60' : 'bg-gray-50/60 hover:bg-gray-50'" @click="toggle(v)">
                            <span class="text-gray-400 text-xs w-3">{{ open[v.drawing_version_idx] ? '▾' : '▸' }}</span>
                            <b class="text-[15px]" :class="v.is_latest ? 'text-blue-700' : 'text-gray-800'">{{ v.version_no }}</b>
                            <span v-if="v.is_latest" class="text-[11px] px-1.5 py-0.5 rounded bg-blue-600 text-white">최신</span>
                            <span class="text-xs text-gray-500 tabular-nums">{{ v.created_at }} · {{ v.created_by ?? '-' }}</span>
                            <span class="inline-flex items-center gap-0.5 text-xs text-gray-500" title="파일 수"><PaperClipIcon class="w-3.5 h-3.5" />{{ v.file_count }}</span>
                            <span v-if="v.remark" class="text-xs text-gray-600 truncate min-w-0" :title="v.remark">· {{ v.remark }}</span>
                            <div class="flex-1"></div>
                            <template v-if="canWrite || canDelete">
                                <BaseButton v-if="canWrite" size="sm" variant="secondary" @click.stop="openForm(v)">수정</BaseButton>
                                <BaseButton v-if="canDelete" size="sm" variant="danger" @click.stop="remove(v)">삭제</BaseButton>
                            </template>
                        </div>
                        <div v-if="open[v.drawing_version_idx]" class="px-3 py-2.5 border-t border-gray-100">
                            <p v-if="v.updated_at" class="mb-2 text-[11px] text-gray-400">수정 {{ v.updated_at }} · {{ v.updated_by ?? '-' }}</p>
                            <AttachFiles ref-type="drawing_version" :ref-id="v.drawing_version_idx" category="DRAWING" :readonly="!canWrite"
                                @change="n => onFileCount(v, n)" />
                        </div>
                    </div>
                </div>
            </template>
        </section>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import AttachFiles from '@core/Components/Common/AttachFiles.vue';
import DrawingVersionForm from '@core/Components/Document/DrawingVersionForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast, failMsg } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';
import { COLORS } from '@core/Utils/colors';
import { PaperClipIcon } from '@heroicons/vue/24/outline';   // 아이콘은 heroicons 로 ( 12-01 · vite 별칭은 24 세트만 )
import { itemLabel } from '@core/Utils/format';

defineOptions({ layout: AppLayout });

const page = usePage();
const myPerm    = computed(() => page.props.permissions?.[page.props.menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write === true);
const canDelete = computed(() => myPerm.value.can_delete === true);
const modalStore = useModalStore();
const { showFlash } = useToast();

const esc = (s) => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const columns = [
    { header: '품번', name: 'item_code', width: 120, sortable: true, escapeHTML: true },
    { header: '품명', name: 'item_name', minWidth: 140, sortable: true, escapeHTML: true },
    { header: '규격', name: 'item_spec', width: 150, escapeHTML: true },
    { header: '소분류', name: 'item_kind', width: 70, align: 'center', escapeHTML: true },
    { header: '최신 버전', name: 'latest_no', width: 85, align: 'center', sortable: true,
      formatter: ({ value }) => value ? `<b style="color:${COLORS.blue700}">${esc(value)}</b>` : `<span style="color:${COLORS.gray400}">-</span>` },
    { header: '등록일', name: 'latest_at', width: 95, align: 'center', sortable: true, formatter: ({ value }) => value ?? '' },
].map(c => ({ ...c, className: 'cursor-pointer' }));   // 행을 누르면 오른쪽에 버전 ( 11-27 )

const grid      = ref(null);
const rows      = ref([]);
const loading   = ref(false);
const keyword   = ref('');
const searchField = ref('');
const SEARCH_FIELDS = [{ value: '', label: '통합검색' }, { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }, { value: 'spec', label: '규격' }];   // 검색 조건 ( 11-30 )
const noDrawing = ref('');

async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('document.drawing.items'), { params: { keyword: keyword.value || undefined, search_field: (keyword.value && searchField.value) || undefined, no_drawing: noDrawing.value || undefined, _t: Date.now() } });
        rows.value = data.rows ?? [];
    } catch (e) {
        showFlash(failMsg(e), true);
    } finally {
        loading.value = false;
    }
}

// ---- 고른 품목의 버전 ----
const item     = ref(null);
const versions = ref([]);
const nextNo   = ref('V1');
const vLoading = ref(false);
const open     = reactive({});   // 펼친 버전 ( 최신은 처음에 펼침 )

function pick(row) {
    if (!row?.item_idx) return;
    item.value = { item_idx: row.item_idx, item_code: row.item_code, item_name: row.item_name, item_spec: row.item_spec };
    loadVersions(true);
}
let vSeq = 0;   // 빠르게 바꿔 고르면 늦게 온 앞 품목 응답은 버린다 ( 12-07 )
async function loadVersions(reset = false) {
    if (!item.value) return;
    const seq = ++vSeq;
    vLoading.value = reset;
    if (reset) versions.value = [];   // 앞 품목 도면은 바로 숨기고 불러오는 중만 ( 12-07 )
    try {
        const { data } = await window.axios.get(route('document.drawing.versions', item.value.item_idx), { params: { _t: Date.now() } });
        if (seq !== vSeq) return;
        versions.value = data.versions ?? [];
        nextNo.value   = data.next_no ?? 'V1';
        if (reset) Object.keys(open).forEach(k => delete open[k]);
        const latest = versions.value.find(v => v.is_latest);
        if (latest && (reset || open[latest.drawing_version_idx] === undefined)) open[latest.drawing_version_idx] = true;
    } catch (e) {
        if (seq === vSeq) showFlash(failMsg(e), true);
    } finally {
        if (seq === vSeq) vLoading.value = false;
    }
}
function toggle(v) { open[v.drawing_version_idx] = !open[v.drawing_version_idx]; }

// 파일을 더하거나 지우면 숫자만 맞춘다 ( 목록의 파일 수도 )
function onFileCount(v, n) {
    if (v.file_count === n) return;
    const diff = n - v.file_count;
    v.file_count = n;
    const r = rows.value.find(x => x.item_idx === item.value?.item_idx);
    if (r) r.file_count = Math.max(0, r.file_count + diff);
}

function openForm(version) {
    modalStore.open(DrawingVersionForm, {
        modalTitle: version ? `도면 버전 수정 [ ${version.version_no} ]` : '도면 새 버전',
        item: item.value,
        version: version ? { drawing_version_idx: version.drawing_version_idx, version_no: version.version_no, remark: version.remark } : null,
        nextNo: nextNo.value,
        onSaved: (no) => { showFlash(`${no} ${version ? '수정' : '등록'}했습니다.`); loadVersions(!version); load(); },
    }, { size: 'md', width: 800, closeOnClickOutside: false });   // md( 700 ) + 100 ( 11-27 )
}

async function remove(v) {
    const r = await showAlert('도면 버전 삭제', `${v.version_no} 와( 과 ) 그 파일 ${v.file_count}개를 지웁니다. 되돌릴 수 없습니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    try {
        const { data } = await window.axios.post(route('document.drawing.delete'), { drawing_version_idx: v.drawing_version_idx });
        showFlash(`${data.version_no} 을( 를 ) 지웠습니다. ( 파일 ${data.files}개 )`);
        loadVersions(true);
        load();
    } catch (e) {
        showFlash(failMsg(e), true);
    }
}

onMounted(load);
</script>
