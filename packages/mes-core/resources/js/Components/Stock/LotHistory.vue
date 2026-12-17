<!-- 입출고 이력 ( INV-01 행 클릭 — INV-02 의 최소형 ) — 원장 행을 그대로, 집계 없음
     - 최근 것부터 페이지로 ( 50줄씩 — 11-12 ) · 누계는 그 행까지의 합
     - 아래 [입고] · [출고] · [창고이동] · [재고조정]이 처리 창을 연다 ( 그 메뉴 쓰기 권한이 있을 때 — 입고 = 입고관리 · 출고 = 출고관리 )
     - 발생 시각( 업무 순서 ) · 등록 시각( 전산 입력 ) 둘 다 보여 준다 ( 재고-수불-설계 §4.3 )
     - 누계는 서버가 행을 따라 더한 값 ( 원장 GROUP BY 아님 )
     - LOT 표시 번호 ( 11-24 ) : 위에 LOT 번호 · [번호 변경] ( LotTitleEditor — 자재 = 재고관리 · 제품 = 제품재고 쓰기 권한 ) → onLotRenamed( lot )
     - lotIdx 가 없으면 품목 전체 이력 ( 11-25 · 품목 LOT 탭의 [전체 이력] ) — 그 품목의 모든 LOT 를 시간순 · LOT 열 · 누계 = 품목 합
     - 정렬 ( 11-30 ) : [발생 시각 최신순 ↓ / 오래된순 ↑] — 제목 · LOT 번호 줄의 오른쪽 끝( 따로 줄을 만들지 않는다 ) · 바꾸면 첫 페이지부터 · 누계는 어느 쪽이든 그 행까지의 합
     - 11-30 : LOT 이력은 기본 = 그 LOT 의 모든 창고 ( 누계 = LOT 전체 ) · [이 창고만] 이면 그 창고만( 이동은 그 창고 쪽 − / + )
       창고로 거르지 않으면 창고이동 한 건 = 한 줄 「제1 창고 → 테스트 창고 · 이동 5」( 누계 그대로 )
       취소 : 기본은 취소된 행과 그 되돌림 행을 숨김( 합 0 ) · [취소 내역 보기] 면 전부 ( 서버 StockController::history ) -->
<template>
    <div class="mt-3 text-sm">
        <!-- 제목 · LOT 번호 + 정렬 토글( 오른쪽 끝 — 마지막 줄 높이에 · 11-30 ) -->
        <div class="flex items-end gap-3 mb-2">
            <div class="flex-1 min-w-0">
                <p class="text-gray-600" :class="lotIdx ? 'mb-1' : ''">{{ title }}<template v-if="lotIdx && warehouseOnly && warehouseName"> · <b class="text-gray-700">{{ warehouseName }}</b> 만</template><template v-else-if="lotIdx"> · 모든 창고</template></p>
                <LotTitleEditor v-if="lotIdx" :lot-idx="lotIdx" @saved="lot => onLotRenamed?.(lot)" />
            </div>
            <label v-if="lotIdx && warehouseIdx" class="shrink-0 inline-flex items-center gap-1 h-[26px] text-xs text-gray-600 cursor-pointer select-none" title="이 창고의 입출고만 ( 이동은 그 창고 쪽 − / + )">
                <input type="checkbox" class="accent-blue-600" v-model="warehouseOnly" @change="go(1)" /> 이 창고만
            </label>
            <label class="shrink-0 inline-flex items-center gap-1 h-[26px] text-xs text-gray-600 cursor-pointer select-none" title="취소된 입출고와 그 되돌림 행까지">
                <input type="checkbox" class="accent-blue-600" v-model="showCanceled" @change="go(1)" /> 취소 내역 보기
            </label>
            <button v-if="!error" type="button" class="shrink-0 inline-flex items-center gap-1 h-[26px] px-2 rounded border border-gray-300 bg-white text-xs text-gray-600 hover:border-blue-400 hover:text-blue-700 disabled:opacity-50"
                :disabled="loading" :title="dir === 'desc' ? '누르면 오래된 것부터' : '누르면 최신 것부터'" @click="toggleDir">
                발생 시각 <b class="text-gray-800">{{ dir === 'desc' ? '최신순 ↓' : '오래된순 ↑' }}</b>
            </button>
        </div>
        <p v-if="loading" class="py-6 text-center text-gray-400">불러오는 중...</p>
        <p v-else-if="error" class="py-6 text-center text-red-500">{{ error }}</p>
        <div v-if="!loading && !error" class="border rounded max-h-[60vh] overflow-y-auto">
            <table class="line-table-cols w-full text-xs">
                <thead class="bg-gray-50 text-gray-500 sticky top-0">
                    <tr>
                        <th class="px-2 py-1.5 text-left">발생</th>
                        <th class="px-2 py-1.5 text-left">등록</th>
                        <th class="px-2 py-1.5 text-left">구분</th>
                        <th class="px-2 py-1.5 text-left">전표</th>
                        <th v-if="allLots" class="px-2 py-1.5 text-left">LOT</th>
                        <th class="px-2 py-1.5 text-left">창고</th>
                        <th class="px-2 py-1.5 text-right">증감</th>
                        <th class="px-2 py-1.5 text-right">누계</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!rows.length"><td :colspan="allLots ? 8 : 7" class="px-2 py-4 text-center text-gray-400">이력이 없습니다.</td></tr>
                    <tr v-for="r in rows" :key="r.stock_ledger_idx" class="border-t" :class="r.reversed ? 'text-gray-400 line-through' : ''">
                        <td class="px-2 py-1.5 whitespace-nowrap">{{ r.occurred_at }}</td>
                        <td class="px-2 py-1.5 whitespace-nowrap text-gray-400">{{ r.recorded_at }}</td>
                        <td class="px-2 py-1.5">{{ r.txn_type_label }}</td>
                        <td class="px-2 py-1.5">{{ r.txn_no }}</td>
                        <td v-if="allLots" class="px-2 py-1.5 whitespace-nowrap">{{ r.lot_no || '-' }}</td>
                        <td class="px-2 py-1.5">{{ r.warehouse_name }}</td>
                        <td v-if="r.move_qty !== null && r.move_qty !== undefined" class="px-2 py-1.5 text-right text-gray-500 whitespace-nowrap" title="창고 사이 이동 — 재고 합은 그대로">이동 {{ fmtNum(r.move_qty) }}</td>
                        <td v-else class="px-2 py-1.5 text-right" :class="r.qty_delta < 0 ? 'text-red-600' : 'text-blue-700'">{{ r.qty_delta > 0 ? '+' : '' }}{{ fmtNum(r.qty_delta) }}</td>
                        <td class="px-2 py-1.5 text-right font-semibold">{{ fmtNum(r.running) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div v-if="!loading && !error" class="flex items-center gap-2 mt-1.5 text-xs text-gray-500">
            <span>{{ dir === 'desc' ? '최근 것부터' : '오래된 것부터' }} · 총 <b class="text-gray-700">{{ fmtNum(paging.total) }}</b> 건</span>
            <div class="flex-1"></div>
            <template v-if="lastPage > 1">
                <button type="button" class="px-2 py-0.5 rounded border hover:bg-gray-50 disabled:opacity-40 disabled:hover:bg-transparent" :disabled="paging.page <= 1" @click="go(paging.page - 1)">‹ 이전</button>
                <span class="whitespace-nowrap">{{ paging.page }} / {{ lastPage }}</span>
                <button type="button" class="px-2 py-0.5 rounded border hover:bg-gray-50 disabled:opacity-40 disabled:hover:bg-transparent" :disabled="paging.page >= lastPage" @click="go(paging.page + 1)">다음 ›</button>
            </template>
        </div>
        <p class="text-xs text-gray-400 mt-1">{{ showCanceled ? '취소된 입출고는 줄을 그어 보이고, 되돌린 행( 취소 )이 따로 있습니다.' : '취소된 입출고는 숨겼습니다 ( [취소 내역 보기] ).' }}<template v-if="!(lotIdx && warehouseOnly)"> 창고이동은 한 줄( 보낸 창고 → 받은 창고 )로 보이고 재고 합은 바뀌지 않습니다.</template></p>
        <ModalFooter>
            <!-- 진입점 ( 화면목록 §5-2 ) — 처리는 각 화면의 창이 한다 -->
            <BaseButton v-if="canReceipt" size="sm" variant="secondary" @click="act('receipt')">입고</BaseButton>
            <BaseButton v-if="canIssue && balanceIdx" size="sm" variant="secondary" @click="act('issue')">출고</BaseButton>
            <BaseButton v-if="canMove && balanceIdx" size="sm" variant="secondary" @click="act('move')">창고이동</BaseButton>
            <BaseButton v-if="canAdjust && balanceIdx" size="sm" variant="secondary" @click="act('adjust')">재고조정</BaseButton>
            <BaseButton v-if="canLabel" size="sm" variant="secondary" @click="act('label')">라벨 발행</BaseButton>
            <BaseButton size="sm" variant="secondary" @click="$emit('close')">닫기</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import LotTitleEditor from '@core/Components/Stock/LotTitleEditor.vue';
import { STOCK_ROUTES } from '@core/Components/Stock/stockCodes';
import { fmtNum } from '@core/Utils/format';

const props = defineProps({
    itemIdx:      { type: Number, required: true },
    lotIdx:       { type: Number, default: null },   // 없으면 품목 전체 이력 ( 11-25 )
    warehouseIdx: { type: Number, default: null },
    warehouseName: { type: String, default: '' },     // [이 창고만] 일 때 제목에 ( 11-30 )
    title:        { type: String, default: '' },
    balanceIdx:   { type: Number, default: null },     // 있으면 이동 · 조정 버튼 ( 권한이 있을 때 )
    canMove:      { type: Boolean, default: false },
    canAdjust:    { type: Boolean, default: false },
    canIssue:     { type: Boolean, default: false },
    canReceipt:   { type: Boolean, default: false },
    canLabel:     { type: Boolean, default: false },   // 라벨 발행 ( feature.barcode · 발행 권한 )
    onAction:     { type: Function, default: null },   // ( type, reload ) — 처리 창을 연다. 처리 후 reload() 로 이 이력을 다시 읽는다
    scope:        { type: String, default: 'material' },   // material | product — API 범위
    onLotRenamed: { type: Function, default: null },   // LOT 표시 번호를 바꾼 뒤 ( 목록 새로 · 11-24 )
});
const emit = defineEmits(['close']);

// 입고 · 출고는 이 창을 열어 둔 채 위에 처리 창을 띄운다 / 창고이동 · 재고조정은 이 창을 닫고 연다
const KEEP_OPEN = ['receipt', 'issue', 'label'];
function act(type) {
    if (!KEEP_OPEN.includes(type)) emit('close');
    props.onAction?.(type, () => go(1));   // 처리한 행은 맨 앞 페이지에
}

const allLots   = computed(() => props.lotIdx === null || props.lotIdx === undefined);
const loading   = ref(true);
const error     = ref('');
const rows      = ref([]);
const paging    = reactive({ page: 1, perPage: 50, total: 0 });
const dir       = ref('desc');   // 발생 시각 정렬 ( desc = 최신 위 · 11-30 )
const warehouseOnly = ref(false);   // LOT 이력 : 그 창고만 ( 기본 = LOT 전체 · 11-30 )
const showCanceled  = ref(false);   // 취소 내역 보기 ( 기본 숨김 · 11-30 )
function toggleDir() {
    dir.value = dir.value === 'desc' ? 'asc' : 'desc';
    go(1);
}
const lastPage  = computed(() => Math.max(1, Math.ceil(paging.total / paging.perPage)));

onMounted(load);

function go(p) {
    paging.page = p;
    load();
}

async function load() {
    loading.value = true;
    error.value   = '';
    try {
        const params = { item_idx: props.itemIdx, page: paging.page, per_page: paging.perPage, dir: dir.value,
                         show_canceled: showCanceled.value ? 1 : undefined, warehouse_only: warehouseOnly.value ? 1 : undefined };
        if (!allLots.value) params.lot_idx = props.lotIdx;
        if (props.warehouseIdx) params.warehouse_idx = props.warehouseIdx;
        const { data } = await window.axios.get(route(STOCK_ROUTES[props.scope].history), { params });
        rows.value   = data.rows ?? [];
        paging.page  = data.pagination?.page ?? 1;
        paging.total = data.pagination?.total ?? rows.value.length;
    } catch (e) {
        error.value = '이력을 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
}
</script>
