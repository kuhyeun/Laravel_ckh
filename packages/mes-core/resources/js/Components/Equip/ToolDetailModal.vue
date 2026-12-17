<!-- 공구 상세 ( 12-01 · 공구 관리 — 목록 행을 누르면 ) — 모달 본체 · 계측기 · 설비보전 이력 창과 같은 모양
     - 위 : 공구 정보( 보기 ) — 오른쪽 위 [정보 수정] 으로 ToolForm ( 쓰기 권한 )
     - 아래 : 창고별 재고 + 최근 입출고 20건 ( 전체는 「입출고 이력」 탭 ) — 영역 오른쪽 위 [입고] · [출고] 로 ToolStockForm ( 이 공구로 ) -->
<template>
    <div class="mt-3 text-sm">

        <div class="relative grid grid-cols-4 gap-x-4 gap-y-2 pl-3 pr-28 py-2.5 rounded border border-gray-200 bg-gray-50/60">
            <div v-for="f in INFO" :key="f.key" class="min-w-0">
                <p class="text-xs text-gray-500">{{ f.label }}</p>
                <p class="h-6 flex items-center truncate" :class="f.key === 'stock_qty' && t.short ? 'text-red-600 font-semibold' : 'text-gray-800'" :title="f.fmt ? f.fmt(t) : t[f.key]">{{ f.fmt ? f.fmt(t) : (t[f.key] || '—') }}</p>
            </div>
            <BaseButton v-if="canWrite" size="sm" variant="secondary" class="absolute top-2 right-2" @click="openEdit">정보 수정</BaseButton>
        </div>

        <section class="mt-4">
            <div class="flex items-center gap-2 mb-1.5">
                <span class="text-xs font-semibold text-gray-500">입출고</span>
                <span class="text-xs text-gray-400">( 최근 20건 · 전체는 「입출고 이력」 탭 )</span>
                <div class="flex-1"></div>
                <template v-if="canWrite">
                    <BaseButton size="sm" variant="primary" @click="openStock('IN')">입고</BaseButton>
                    <BaseButton size="sm" variant="secondary" :disabled="!(t.stock_qty > 0)" @click="openStock('OUT')">출고</BaseButton>
                </template>
            </div>
            <div class="grid grid-cols-[200px_1fr] gap-3">
                <div class="border border-gray-200 rounded self-start">
                    <div class="px-2 py-1.5 bg-gray-50 text-xs font-semibold text-gray-600 border-b">창고별 재고</div>
                    <p v-if="!balances.length" class="px-2 py-3 text-xs text-gray-400 text-center">재고 없음</p>
                    <div v-for="b in balances" :key="b.warehouse_idx" class="px-2 py-1 flex justify-between text-xs">
                        <span class="truncate">{{ b.warehouse_name }}</span><span class="tabular-nums">{{ fmtNum(b.qty) }} {{ t.spec_unit }}</span>
                    </div>
                </div>
                <div class="border rounded overflow-auto max-h-[40vh] min-w-0">
                    <table class="line-table-cols w-full table-fixed text-xs">
                        <colgroup><col class="w-32" /><col class="w-28" /><col class="w-24" /><col class="w-28" /><col /><col class="w-20" /></colgroup>
                        <thead class="bg-gray-50 text-gray-500 sticky top-0 z-[1]">
                            <tr>
                                <th class="px-2 py-1.5 text-left">일시</th>
                                <th class="px-2 py-1.5 text-left">구분</th>
                                <th class="px-2 py-1.5 text-right">수량</th>
                                <th class="px-2 py-1.5 text-left">창고</th>
                                <th class="px-2 py-1.5 text-left">설비 · 작업자 · 구매처 · 비고</th>
                                <th class="px-2 py-1.5">처리자</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!recent.length"><td colspan="6" class="px-2 py-4 text-center text-gray-400">입출고가 없습니다.</td></tr>
                            <tr v-for="h in recent" :key="h.stock_txn_line_idx" class="border-t" :class="h.canceled ? 'text-gray-400 line-through' : ''">
                                <td class="px-2 py-1.5 tabular-nums whitespace-nowrap">{{ h.occurred_at }}</td>
                                <td class="px-2 py-1.5 whitespace-nowrap"><span :class="h.canceled ? '' : KIND_CLASS[h.kind]">{{ h.kind_label }}</span><span v-if="h.reason_label" class="text-gray-400"> · {{ h.reason_label }}</span></td>
                                <td class="px-2 py-1.5 text-right tabular-nums" :class="h.canceled ? '' : (h.signed_qty < 0 ? 'text-red-600' : 'text-blue-700')">{{ h.signed_qty > 0 ? '+' : '' }}{{ fmtNum(h.signed_qty) }} {{ h.spec_unit }}</td>
                                <td class="px-2 py-1.5 truncate">{{ h.warehouse_name }}</td>
                                <td class="px-2 py-1.5 truncate text-gray-500" :title="detail(h)">{{ detail(h) }}</td>
                                <td class="px-2 py-1.5 text-center text-gray-400 truncate">{{ h.created_by }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">닫기</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import ToolForm from '@core/Components/Equip/ToolForm.vue';
import ToolStockForm from '@core/Components/Equip/ToolStockForm.vue';
import { KIND_CLASS } from '@core/Components/Equip/toolCodes';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { fmtNum, itemLabel } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    tool:     { type: Object,   required: true },   // 목록 행
    opts:     { type: Object,   default: () => ({}) },   // 공구 관리 formData ( equipments · partners · warehouses · users · 사유 · me )
    canWrite: { type: Boolean,  default: false },
    onChange: { type: Function, default: null },   // 정보 · 재고 바뀜 → 목록 다시 읽기
});
defineEmits(['close']);
const modalStore = useModalStore();
const { showFlash } = useToast();

const qty = (v, t) => `${fmtNum(v ?? 0)} ${t.spec_unit ?? ''}`.trim();
const INFO = [
    { key: 'item_code', label: '공구코드' },
    { key: 'item_name', label: '공구명' },
    { key: 'spec', label: '규격 · 분류', fmt: (t) => [t.spec, t.tool_group_name].filter(Boolean).join(' · ') || '—' },
    { key: 'stock_qty', label: '현재고 / 적정 재고', fmt: (t) => `${qty(t.stock_qty, t)}${t.safety_stock ? ` / ${qty(t.safety_stock, t)}` : ''}` },
    { key: 'partner_name', label: '주 구매처' },
    { key: 'equipment_name', label: '주 사용 설비' },
    { key: 'location', label: '보관 위치' },
    { key: 'std_buy_price', label: '구매 단가', fmt: (t) => t.std_buy_price ? `${fmtNum(t.std_buy_price)}원` : '—' },
];
const detail = (h) => [h.equipment_name, h.worker_name, h.partner_name, h.remark].filter(Boolean).join(' · ');

const t        = ref({ ...props.tool });
const balances = ref([]);
const recent   = ref([]);
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )

async function reload() {
    const { data } = await window.axios.get(route('equip.tool.show', t.value.item_idx));
    t.value = data.tool;
    balances.value = data.balances ?? [];
    recent.value = data.recent ?? [];
}

function openEdit() {
    modalStore.open(ToolForm, {
        tool: t.value, equipments: props.opts.equipments ?? [], partners: props.opts.partners ?? [], canWrite: props.canWrite,
        onSaved: async (s) => { showFlash(`${s.item_code} 저장했습니다.`); await reload(); props.onChange?.(); },
        modalTitle: `공구 수정 [ ${itemLabel(t.value)} ]`,
    }, { size: 'lg', closeOnClickOutside: false });
}

function openStock(mode) {
    modalStore.open(ToolStockForm, {
        mode, tool: t.value, opts: props.opts,
        onSaved: async (d) => {
            showFlash(`${d.txn_no} ${mode === 'OUT' ? '출고' : '입고'}되었습니다.${d.warnings?.length ? ' ⚠ ' + d.warnings.join(' / ') : ''}`);
            await reload();
            props.onChange?.();
        },
        modalTitle: mode === 'OUT' ? `공구 출고 [ ${itemLabel(t.value)} ]` : `공구 입고 ( 구매 외 ) [ ${itemLabel(t.value)} ]`,
    }, { size: 'md', closeOnClickOutside: false });
}

onMounted(async () => {
    try { await reload(); } catch (e) { errorMsg.value = e.response?.status === 404 ? '공구를 찾을 수 없습니다. 목록을 새로고침하세요.' : '공구 정보를 불러오지 못했습니다.'; }
});
</script>
