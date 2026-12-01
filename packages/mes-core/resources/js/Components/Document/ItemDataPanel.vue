<!-- 품목별 DATA 파일 ( 12-01 · CAD DATA 관리 11002 · NC DATA 관리 11003 이 같이 쓴다 — 제목 · 데이터만 다르다 )
     - 왼쪽 : 제품 품목( 완제품 · 반제품 ) 목록 + 파일 수 · 마지막 올린 때 — 검색 · 구분 · [파일 있는 것만]
     - 오른쪽 : 고른 품목의 파일 ( AttachFiles — 끌어다 놓기 · [파일 선택] · 받기 · 삭제 ) — 공용 첨부 API ( ref_type item_cad · item_nc )
     - 권한 : 보기 · 받기 = 읽기 / 올리기 = 쓰기 / 삭제 = 삭제 ( 서버가 막는다 · 화면은 쓰기 권한이 없으면 버튼을 숨김 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <div class="flex flex-wrap items-center gap-2 px-3 py-2 mb-3 border border-gray-200 bg-gray-50/70 shrink-0">
            <BaseSelect v-model="search.item_kind" :options="KIND_OPTIONS" class="w-28" />
            <label class="inline-flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer select-none whitespace-nowrap">
                <input type="checkbox" class="accent-blue-600" v-model="search.files_only" true-value="1" false-value="" @change="load" /> 파일 있는 것만
            </label>
            <BaseSelect v-model="search.search_field" :options="FIELDS" class="w-32" />
            <BaseInput v-model="search.keyword" class="w-60" placeholder="검색어를 입력하세요" @keyup.enter="load" />
            <BaseButton variant="primary" :disabled="loading" @click="load">조회</BaseButton>
            <BaseButton variant="secondary" @click="reset">초기화</BaseButton>
        </div>

        <div class="flex-1 min-h-0 flex gap-3">
            <!-- 왼쪽 : 품목 -->
            <div class="w-[46%] min-w-[420px] shrink-0 flex flex-col border border-gray-200 overflow-hidden">   <!-- 도면 버전 관리와 같은 비율 ( 12-01 ) -->
                <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                    <span class="text-sm font-semibold text-gray-600">품목 · <span class="text-xs text-gray-400">{{ rows.length }} 건</span></span>
                    <GridSettingButton :grid="grid" />
                </div>
                <div class="flex-1 min-h-0">
                    <DataGrid ref="grid" :loading="loading" setting-key="items" class="h-full" :data="rows" :columns="columns" :options="{}"
                        active-field="item_idx" :active-key="picked?.item_idx ?? null"
                        empty-text="조건에 맞는 품목이 없습니다." @row-click="pick" />
                </div>
            </div>

            <!-- 오른쪽 : 파일 -->
            <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <div v-if="!picked" class="flex-1 flex items-center justify-center text-sm text-gray-400">왼쪽에서 품목을 고르세요.</div>
                <template v-else>
                    <div class="shrink-0 px-3 py-2 border-b bg-gray-50/70">
                        <p class="text-sm font-semibold text-gray-700">{{ picked.item_name }} <span class="font-normal text-gray-400">[{{ picked.item_code }}]</span></p>
                        <p class="text-xs text-gray-500">{{ [picked.item_spec, KIND_LABEL[picked.item_kind]].filter(Boolean).join(' · ') }}</p>
                    </div>
                    <div class="flex-1 min-h-0 overflow-y-auto p-3">
                        <AttachFiles :key="picked.item_idx" :ref-type="refType" :ref-id="picked.item_idx" :category="kind" fixed-category :readonly="!canWrite" @change="onFiles" />
                        <p class="mt-2 text-xs text-gray-400">{{ hint }}</p>
                    </div>
                </template>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import AttachFiles from '@core/Components/Common/AttachFiles.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import { useToast } from '@core/Composables/useToast';
import { COLORS } from '@core/Utils/colors';

const props = defineProps({
    kind: { type: String, required: true },   // CAD | NC
});
const { showFlash } = useToast();

const page     = usePage();
const myPerm   = computed(() => page.props.permissions?.[page.props.menuCode] ?? {});
const canWrite = computed(() => myPerm.value.can_write === true);

const refType   = computed(() => ({ CAD: 'item_cad', NC: 'item_nc' })[props.kind]);
const listRoute = computed(() => ({ CAD: 'document.cad.items', NC: 'document.nc.items' })[props.kind]);
const hint = computed(() => props.kind === 'CAD'
    ? 'CAD 파일( STEP · IGES · DWG · DXF · SolidWorks · Inventor · CATIA · STL · ZIP 등 )을 올립니다. 파일당 50MB · 한 번에 10개.'
    : 'NC 프로그램( NC · TAP · NGC · G-code · MPF · EIA · TXT · ZIP 등 )을 올립니다. 파일당 50MB · 한 번에 10개.');

const KIND_OPTIONS = [{ value: '', label: '구분 전체' }, { value: 'FINISHED', label: '완제품' }, { value: 'SEMI', label: '반제품' }];
const KIND_LABEL   = { FINISHED: '완제품', SEMI: '반제품' };
const FIELDS = [{ value: '', label: '통합검색' }, { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }, { value: 'spec', label: '규격' }];
const blank  = () => ({ item_kind: '', files_only: '', search_field: '', keyword: '' });
const search = reactive(blank());

const grid    = ref(null);
const rows    = ref([]);
const loading = ref(false);
const picked  = ref(null);

const columns = [
    { header: '품번', name: 'item_code', width: 110, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '품명', name: 'item_name', minWidth: 120, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '규격', name: 'item_spec', width: 100, className: 'cursor-pointer', escapeHTML: true },
    { header: '구분', name: 'item_kind', width: 64, align: 'center', className: 'cursor-pointer', formatter: ({ value }) => KIND_LABEL[value] ?? '' },
    { header: '파일', name: 'file_count', width: 56, align: 'right', sortable: true, className: 'cursor-pointer',
      formatter: ({ value }) => value ? `<b style="color:${COLORS.blue700}">${value}</b>` : `<span style="color:${COLORS.gray400}">0</span>` },
    { header: '마지막 올림', name: 'last_at', width: 96, align: 'center', sortable: true, className: 'cursor-pointer', formatter: ({ value }) => value ? value.slice(0, 10) : '' },   // 날짜만 ( 시각은 오른쪽 파일 목록 )
];

async function load() {
    loading.value = true;
    try {
        const params = Object.fromEntries(Object.entries(search).filter(([, v]) => v !== ''));
        rows.value = (await window.axios.get(route(listRoute.value), { params })).data.rows ?? [];
        if (picked.value) picked.value = rows.value.find(r => r.item_idx === picked.value.item_idx) ?? null;
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : '품목을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
function reset() { Object.assign(search, blank()); load(); }
function pick(row) { picked.value = row; }

// 파일을 올리거나 지우면 목록의 파일 수만 바로 ( 마지막 올린 때는 다음 조회에 )
function onFiles(n) {
    if (!picked.value) return;
    const r = rows.value.find(x => x.item_idx === picked.value.item_idx);
    if (r && r.file_count !== n) {
        r.file_count = n;
        rows.value = [...rows.value];
    }
}

onMounted(load);
</script>
