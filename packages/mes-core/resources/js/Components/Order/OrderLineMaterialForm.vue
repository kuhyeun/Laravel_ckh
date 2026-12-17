<!-- 수주 줄 자재( 수주 자재 ) 편집 창 — 수주 등록 / 수정의 줄 [자재] ( docs/대체자재-수주자재-설계.md )
     - 처음 값 = 그 품목의 활성 BOM ( 대체 자재 포함 ) · 고친 내용은 이 수주에 적용
     - 품목 BOM 에 없는 자재를 넣으면 수주 저장 때 품목 BOM 에도 등록 ( BomService::absorbIntoItemBom )
       품목 BOM 없음 → 자재 줄로( BOM 생성 ) / 원래 줄의 자재를 바꿈 → 그 줄의 대체 / 새 줄 → 줄이 하나면 그 줄의 대체 · 둘 이상이면 고른다( 대체 · 새 자재 줄 )
       이미 있는 자재 · 소요 변경 · 지운 자재는 품목 BOM 에 반영하지 않는다
     - 자재 줄 추가 · 삭제 · 소요 · 투입 공정 · 계산식 / 줄마다 대체 자재( 대체 자재 기준 소요 )
     - 투입 공정 선택지 = 이 줄의 수주 공정 ( 공정 창에서 고친 결과 — 저장 전이어도 )
     - 자재 · 대체 자재는 자재만 고른다 ( 품목 BOM 에서 온 반제품 등은 그대로 — 서버도 막는다 )
     - 규격 칸 : 고르기 목록은 그 품번으로 등록된 자재의 규격만 ( 코드관리 규격 전체가 아니라 )
       품번이 같고 규격이 다른 자재로 바꾼다 — 있는 규격이면 바로, 없는 규격이면 [적용] 할 때 새 자재로 등록( _new_spec ) ( 같은 품번 · 규격 자재를 찾고, 없으면 새 자재로 등록 — 품목관리 쓰기 권한 )
     - 재질 칸 ( 12-17 ) : 재질은 품목에 하나라 고치면 [적용] 할 때 확인받고 품목관리의 재질을 바꾼다 ( 품목관리 쓰기 권한 ) · 새 규격 자재는 이 재질로 등록
     - [적용] 은 수주 창에만 담는다 → 수주 [등록 / 수정] 때 저장 · 변경 이력 / 그 줄로 작업지시가 생기면 잠김 -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <p v-if="locked" class="mb-3 px-3 py-2 rounded bg-amber-50 text-xs text-amber-700">작업지시가 생성된 품목이라 자재를 바꿀 수 없습니다.</p>
        <p v-else-if="!ro" class="mb-3 text-xs text-gray-400">
            품목 BOM 을 이 수주에 맞게 고칩니다. 수주를 저장해야 반영됩니다.
            품목 BOM 에 없는 자재를 넣으면 품목 BOM 에도 등록됩니다 ( 소요 변경 · 지운 자재는 품목 BOM 에 반영하지 않음 ).
            대체 자재는 자재 출고 때 주 자재 대신 · 섞어서 낼 수 있습니다.
        </p>

        <div class="flex items-center justify-between mb-2">
            <span class="text-sm font-semibold text-gray-600">자재 <span class="text-xs font-normal text-gray-400">( {{ lines.length }} )</span></span>
            <div class="flex items-center gap-2">
                <BaseButton v-if="!ro && itemIdx" size="sm" variant="secondary" :disabled="busy" @click="reload">기존 BOM 정보 불러오기</BaseButton>
                <BaseButton v-if="!ro" size="sm" variant="secondary" @click="addLine">+ 자재</BaseButton>
                <BaseButton v-if="!ro" size="sm" variant="secondary" title="품목 목록에서 체크해 한 번에 여러 개" @click="openItemsMulti">+ 자재 여러 개</BaseButton>
            </div>
        </div>
        <FieldError :error="errors[errorPrefix]" :mark="false" />

        <LineTable :columns="lineColumns" :empty="!lines.length" empty-text="자재가 없습니다. ( 품목에 활성 BOM 이 없으면 비어 있습니다 )" min-width="min-w-[992px]" size="sm" class="flex-1 min-h-0">
            <template #head-spec>규격 <SymbolInsert :disabled="ro" /></template>
            <template v-for="(l, i) in lines" :key="keyOf(l)">
                <tr>
                    <td class="px-1.5 py-1">
                        <ItemPicker placeholder="자재 선택" v-model="l.child_item_idx" :remote="MATERIAL_ONLY" :exclude="[itemIdx]" :can-create="canCreate" :disabled="ro" :note-of="keptNote"
                            :current="{ item_code: l.child_item_code, item_name: l.child_item_name, material: l.child_item_material, spec: l._item_spec }" @select="it => applyItem(l, it)" />
                        <span v-if="l.child_procure_type === 'SUPPLIED'" class="inline-block mt-0.5 text-[11px] px-1 rounded bg-purple-50 text-purple-700" title="고객이 주는 자재입니다 ( 품목관리의 조달 구분 ) — 발주 대상에서 빠집니다">사급</span>
                        <FieldError :error="err(i, 'child_item_idx')" />
                        <p v-if="!SHOW_SUBS && subHasError(i)" class="mt-0.5 text-[11px] text-red-500">대체 자재에 오류가 있습니다. BOM관리에서 품목 BOM 을 확인하세요.</p>
                        <button v-if="SHOW_SUBS" type="button" class="mt-0.5 text-[11px] hover:underline" :class="subHasError(i) ? 'text-red-500' : (l.substitutes.length ? 'text-blue-700' : 'text-gray-400')" @click="toggle(l)">
                            대체 자재 {{ l.substitutes.length }} {{ open.has(keyOf(l)) ? '▴' : '▾' }}
                        </button>
                        <!-- 품목 BOM 에 어떻게 등록되는지 ( 품목 BOM 에 없는 자재일 때 ) — 품목 BOM 줄이 둘 이상이면 고른다 -->
                        <template v-if="!ro && bomNote(l)">
                            <p v-if="bomNote(l).text" class="mt-0.5 text-[11px] text-blue-600">{{ bomNote(l).text }}</p>
                            <div v-else class="mt-1 flex items-center gap-1.5 text-[11px] text-blue-600">
                                <span class="shrink-0">품목 BOM :</span>
                                <BaseSelect :model-value="l.item_bom_target || String(itemBomLines[0].idx)" :options="bomTargetOptions" size="md" class="flex-1"
                                    @update:model-value="v => l.item_bom_target = v" />
                            </div>
                        </template>
                    </td>
                    <!-- 재질 : 고른 자재의 값 · 고치면 [적용] 할 때 품목관리의 재질이 바뀐다 ( 12-17 ) -->
                    <td class="px-1.5 py-1"><SpecPicker v-model="l.child_item_material" size="md" :options="materialOptions(l)" label="재질" :new-hint="NEW_MATERIAL_HINT" :disabled="!canEditMaterial(l)" placeholder="재질" /></td>
                    <td class="px-1.5 py-1">
                        <SpecPicker data-symbol-input v-model="l.child_item_spec" size="md" :options="specOptions(l)" :new-hint="newSpecHint" :disabled="ro || !l.child_item_idx" placeholder="규격"
                            @open="loadSpecs(l.child_item_code)" @commit="v => onSpecCommit(l, v)" />
                    </td>
                    <td class="px-1.5 py-1">
                        <!-- 소요량 / 생산 가능 수량 ( 11-12 ) -->
                        <QtyModeInput v-model:qty="l.qty" v-model:yield="l.yield_qty" :unit="l.child_item_unit" :disabled="ro" />
                        <FieldError :error="(err(i, 'qty') || err(i, 'yield_qty')) ? (err(i, 'yield_qty') || err(i, 'qty')) : ''" />
                    </td>
                    <td v-if="SHOW_OP" class="px-1.5 py-1">
                        <BaseSelect v-model="l._routing_rk" :options="routingOptions" size="md" class="w-full" :disabled="ro" />
                    </td>
                    <td v-if="SHOW_CALC" class="px-1.5 py-1"><BaseInput v-model="l.calc_code" size="md" class="w-full" placeholder="예: BAR_CUT" :disabled="ro" /></td>
                    <td v-if="SHOW_CALC" class="px-1.5 py-1"><BaseInput v-model="l.ext_n01" type="number" min="0" size="md" class="w-full text-right" :disabled="ro" /></td>
                    <td v-if="!ro" class="px-1.5 text-center py-1 leading-[30px]">
                        <button type="button" class="inline-flex items-center h-[30px] align-top px-1.5 text-gray-400 hover:text-red-500" title="자재 삭제" @click="lines.splice(i, 1)">✕</button>
                    </td>
                </tr>
                <tr v-if="SHOW_SUBS && open.has(keyOf(l))" class="border-t-0 bg-gray-50/70">
                    <td :colspan="(ro ? 5 : 6) + (SHOW_CALC ? 2 : 0) - (SHOW_OP ? 0 : 1)" class="pl-6 pr-1.5 py-1.5">
                        <!-- 바깥 표가 min-w 를 가지므로 안쪽 표는 셀 너비를 그대로 채운다 -->
                        <table class="w-full table-fixed text-xs">
                            <colgroup>
                                <col class="w-6">
                                <col>
                                <col class="w-40">
                                <col class="w-40">
                                <col class="w-52">
                                <col v-if="SHOW_OP" class="w-44">
                                <col v-if="SHOW_CALC" class="w-28">
                                <col v-if="SHOW_CALC" class="w-24">
                                <col v-if="!ro" class="w-10">
                            </colgroup>
                            <tbody>
                                <tr v-if="!l.substitutes.length"><td :colspan="(ro ? 6 : 7) + (SHOW_CALC ? 2 : 0) - (SHOW_OP ? 0 : 1)" class="py-1 text-gray-400">대체 자재가 없습니다.</td></tr>
                                <tr v-for="(sub, j) in l.substitutes" :key="keyOf(sub)" class="align-top">
                                    <td class="text-gray-300 py-1 leading-[30px]">└</td>
                                    <td class="pr-1.5 py-1">
                                        <ItemPicker v-model="sub.child_item_idx" :remote="MATERIAL_ONLY" :exclude="[itemIdx, l.child_item_idx]" placeholder="대체 자재 선택" :can-create="canCreate" :disabled="ro" :note-of="keptNote"
                                            :current="{ item_code: sub.child_item_code, item_name: sub.child_item_name, material: sub.child_item_material, spec: sub._item_spec }" @select="it => applyItem(sub, it)" />
                                        <FieldError :error="subErr(i, j, 'child_item_idx')" />
                                        <p v-if="!ro && itemBomLoaded && sub.child_item_idx && !itemBomIds.has(Number(sub.child_item_idx))" class="text-[11px] text-blue-600">품목 BOM 에도 대체 자재로 추가됩니다.</p>
                                    </td>
                                    <td class="pr-1.5 py-1"><SpecPicker v-model="sub.child_item_material" size="md" :options="materialOptions(sub)" label="재질" :new-hint="NEW_MATERIAL_HINT" :disabled="!canEditMaterial(sub)" placeholder="재질" /></td>
                                    <td class="pr-1.5 py-1">
                                        <SpecPicker data-symbol-input v-model="sub.child_item_spec" size="md" :options="specOptions(sub)" :new-hint="newSpecHint" :disabled="ro || !sub.child_item_idx" placeholder="규격"
                            @open="loadSpecs(sub.child_item_code)" @commit="v => onSpecCommit(sub, v)" />
                                    </td>
                                    <td class="pr-1.5 py-1">
                                        <QtyModeInput v-model:qty="sub.qty" v-model:yield="sub.yield_qty" :unit="sub.child_item_unit" :disabled="ro" />
                                        <FieldError :error="(subErr(i, j, 'qty') || subErr(i, j, 'yield_qty')) ? (subErr(i, j, 'yield_qty') || subErr(i, j, 'qty')) : ''" />
                                    </td>
                                    <td v-if="SHOW_OP" class="pr-1.5 text-gray-400 py-1 leading-[30px]">투입 공정은 주 자재와 같음</td>
                                    <td v-if="SHOW_CALC" class="pr-1.5 py-1"><BaseInput v-model="sub.calc_code" size="md" class="w-full" placeholder="계산식" :disabled="ro" /></td>
                                    <td v-if="SHOW_CALC" class="pr-1.5 py-1"><BaseInput v-model="sub.ext_n01" type="number" min="0" size="md" class="w-full text-right" :disabled="ro" /></td>
                                    <td v-if="!ro" class="text-center py-1 leading-[30px]">
                                        <button type="button" class="inline-flex items-center h-[30px] align-top px-1.5 py-0.5 text-gray-400 hover:text-red-500" title="대체 자재 삭제" @click="l.substitutes.splice(j, 1)">✕</button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <BaseButton v-if="!ro" size="sm" variant="secondary" class="mt-1" @click="addSub(l)">+ 대체 자재</BaseButton>
                    </td>
                </tr>
            </template>
        </LineTable>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">{{ ro ? '닫기' : '취소' }}</BaseButton>
            <BaseButton v-if="!ro" variant="primary" size="sm" :disabled="busy" @click="apply">적용</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { reactive, ref, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import ItemSearchModal from '@core/Components/Common/ItemSearchModal.vue';
import { useModalStore } from '@core/Stores/modalStore';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import SpecPicker from '@core/Components/Config/SpecPicker.vue';
import SymbolInsert from '@core/Components/Common/SymbolInsert.vue';
import { specKey, withSpec, itemLabel } from '@core/Utils/format';
import { showAlert } from '@core/Utils/message';
import { quickMaterial } from '@core/Components/Config/quickMaterial';
import { rkOf, linkRouting } from '@core/Components/Order/orderMaterial';
import QtyModeInput from '@core/Components/Config/QtyModeInput.vue';
import { useCommonCode, clearCommonCodeCache } from '@core/Composables/useCommonCode';
import { ITEM_KINDS, itemKindLabel, itemTypeLabel } from '@core/Components/Config/itemCodes';

const props = defineProps({
    initial:     { type: Array,    default: () => [] },   // 지금 줄 자재 ( 복사해서 고친다 — [취소] 하면 그대로 )
    routingRows: { type: Array,    default: () => [] },   // 이 줄의 수주 공정 ( 화면 상태 ) — 투입 공정 선택지
    processes:   { type: Array,    default: () => [] },
    canCreate:   { type: Boolean,  default: false },          // 자재 고르기의 [+ 새 자재 등록] ( 품목관리 쓰기 권한 )
    itemIdx:     { type: [Number, String], default: null },   // 만드는 제품 ( 자기 자신 제외 · 다시 불러오기 )
    readonly:    { type: Boolean,  default: false },
    locked:      { type: Boolean,  default: false },
    errors:      { type: Object,   default: () => ({}) },
    errorPrefix: { type: String,   default: 'material_lines' },
    onApply:     { type: Function, default: null },
});
const emit = defineEmits(['close']);

// 자재 표의 열 ( LineTable ) — 줄의 <td> 순서 · 조건과 같아야 한다
const lineColumns = computed(() => [
    { key: 'item', label: '자재',             align: 'left', required: true },
    { key: 'material', label: '재질',             width: 'w-40', title: '자재의 재질 — 고치면 품목관리의 재질이 바뀝니다', align: 'left' },
    { key: 'spec', label: '규격',             width: 'w-40', align: 'left' },
    { key: 'qty',  label: '소요 기준', width: 'w-52', required: true, title: '[제품당] 제품 1개에 드는 자재 양 · [자재당] 자재 1개로 만드는 제품 수 ( 필요량 = 수량 ÷ 이 값을 올림 ) — 자재마다 왼쪽 단추로 바꿉니다' },
    { key: 'op',   label: '투입 공정',        width: 'w-44', show: SHOW_OP },
    { key: 'calc', label: '계산식',           width: 'w-28', show: SHOW_CALC },
    { key: 'cut',  label: '절단(CUT)',        width: 'w-24', show: SHOW_CALC },
    { key: 'del',  label: '',                 width: 'w-10', show: !ro.value },
]);

const ro = computed(() => props.readonly || props.locked);
// _item_spec : 지금 고른 품목의 규격 ( 규격 칸을 바꾸면 이것과 견줘 품목을 바꾼다 )
//   _item_material : 지금 고른 품목의 재질 ( 재질 칸이 이것과 다르면 [적용] 할 때 품목의 재질을 바꾼다 )
const withItemSpec = (r) => ({ ...r, _item_spec: r._item_spec ?? r.child_item_spec ?? '', child_item_material: r.child_item_material ?? '', _item_material: r._item_material ?? r.child_item_material ?? '' });
const clone = (rows) => rows.map(l => ({ ...withItemSpec(l), substitutes: (l.substitutes ?? []).map(withItemSpec) }));
// 계산식 · 절단(CUT) 칸 : 지금은 숨김 ( 값은 그대로 오가므로 저장해도 지워지지 않는다 — 출고 계산은 비어 있으면 품목 → 정책 → 개당 × 지시 )
//   다시 쓰려면 true ( 계산식은 자유 입력 대신 등록된 식에서 고르기로 바꿀 것 )
const SHOW_CALC = false;
import { SHOW_INPUT_OP as SHOW_OP } from '@core/Utils/features';
import { toastErrors } from '@core/Composables/useFormErrors';
import FieldError from '@core/Components/Common/FieldError.vue';
import LineTable from '@core/Components/Common/LineTable.vue';
// 대체 자재 칸( ▾ 대체 자재 n ) : 숨김 — 자재를 바꾸면 품목 BOM 에 대체 자재로 등록되므로 같은 일을 두 곳에서 하면 헷갈린다
//   값은 그대로 오간다 ( 품목 BOM 에서 온 대체 자재는 이 수주 자재에 복사되어 자재 출고 때 섞어 낼 수 있다 ) · 다시 쓰려면 true
const SHOW_SUBS = false;
const MATERIAL_ONLY = { types: ['MATERIAL'] };   // 자재 고르기 : 자재만 ( 서버에서 30개씩 )
const lines    = reactive(clone(props.initial));
const busy     = ref(false);
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )

// 화면 열쇠 · 펼침 ( 대체 자재 오류가 있는 줄은 처음부터 펼친다 )
let seq = 0;
const keys = new WeakMap();
const keyOf = (o) => { if (!keys.has(o)) keys.set(o, `k${++seq}`); return keys.get(o); };
const open = reactive(new Set());
const toggle = (l) => open.has(keyOf(l)) ? open.delete(keyOf(l)) : open.add(keyOf(l));

const err        = (i, f) => props.errors[`${props.errorPrefix}.${i}.${f}`]?.[0] ?? '';
const subErr     = (i, j, f) => props.errors[`${props.errorPrefix}.${i}.substitutes.${j}.${f}`]?.[0] ?? '';
const subHasError = (i) => Object.keys(props.errors).some(k => k.startsWith(`${props.errorPrefix}.${i}.substitutes.`));
lines.forEach((l, i) => { if (subHasError(i)) open.add(keyOf(l)); });

// 선택지
const procName = (idx) => props.processes.find(p => Number(p.process_idx) === Number(idx))?.process_name ?? '';
const routingOptions = computed(() => [
    { value: '', label: '( 없음 · 첫 공정 )' },
    ...props.routingRows.map((r, i) => ({ value: rkOf(r), label: `${i + 1}. ${procName(r.process_idx) || r.process_name || ''}` })),
]);
// ---- 품목 BOM ( 지금 활성 ) — 품목 BOM 에 없는 자재가 어디로 등록되는지 보여 주려고 ----
const itemBomLines  = ref([]);   // [{ idx: 품목 BOM 줄 IDX, child_item_idx, label, subs: [자재 IDX] }]
const itemBomLoaded = ref(false);
const itemBomTried  = ref(!props.itemIdx);   // 불러오기를 마쳤는가 ( 실패 포함 · 품목이 없으면 처음부터 마침 )
const itemBomIds    = computed(() => new Set(itemBomLines.value.flatMap(l => [l.child_item_idx, ...l.subs])));
// 자재가 아닌 값( 반제품 등 )이라도 품목 BOM · 이 수주에 원래 있던 값이면 그대로 쓸 수 있다 ( 서버 materialOnlyErrors 와 같은 규칙 · 11-24 )
//   → "현재 선택 불가" 대신 출처를 보여 준다 ( 새로 고를 때는 여전히 자재만 )
const initialIds = new Set(props.initial.flatMap(l => [l.child_item_idx, ...(l.substitutes ?? []).map(s => s.child_item_idx)]).map(Number));
function keptNote(m) {
    if (m.item_type === 'MATERIAL' || m.is_use !== 'Y') return null;   // 미사용 등은 기본 문구
    if (!itemBomTried.value) return '';   // 품목 BOM 을 불러오는 중 : 출처를 아직 모른다 → 문구 없이 ( 「기존 수주 자재」 로 깜빡이지 않게 )
    const kind = itemKindLabel(m.item_kind) || itemTypeLabel(m.item_type);
    if (itemBomIds.value.has(Number(m.item_idx))) return `${kind} · 품목 BOM`;
    if (initialIds.has(Number(m.item_idx)))       return `${kind} · 기존 수주 자재`;
    return null;
}
async function loadItemBom() {
    if (!props.itemIdx) return;
    try {
        const { data } = await window.axios.get(route('order.sales.itemBom', props.itemIdx));
        itemBomLines.value = (data.lines ?? []).map(l => ({
            idx: l.source_bom_line_idx, child_item_idx: Number(l.child_item_idx),
            label: withSpec(itemLabel({ item_code: l.child_item_code, item_name: l.child_item_name }), l.child_item_spec),
            subs: (l.substitutes ?? []).map(x => Number(x.child_item_idx)),
        }));
        itemBomLoaded.value = true;
    } catch (e) { /* 못 불러오면 안내만 안 보인다 — 서버는 그대로 등록 */ }
    finally { itemBomTried.value = true; }
}
onMounted(loadItemBom);
// 자재 줄 → 품목 BOM 등록 안내 ( null = 품목 BOM 에 이미 있음 · 아직 모름 ) / { text } / { select: true } ( 줄이 둘 이상 — 고른다 )
function bomNote(l) {
    if (!itemBomLoaded.value || !l.child_item_idx || itemBomIds.value.has(Number(l.child_item_idx))) return null;
    const rows = itemBomLines.value;
    if (!rows.length) return { text: '품목 BOM 이 없어 수주를 저장하면 품목 BOM 자재로 등록됩니다.' };
    const src = l.source_bom_line_idx ? rows.find(x => Number(x.idx) === Number(l.source_bom_line_idx)) : null;
    if (src) return { text: `품목 BOM 에 ${src.label} 의 대체 자재로 추가됩니다.` };
    if (rows.length === 1) return { text: `품목 BOM 에 주 자재 ${rows[0].label} 의 대체 자재로 추가됩니다.` };
    return { select: true };
}
const bomTargetOptions = computed(() => [
    ...itemBomLines.value.map(x => ({ value: String(x.idx), label: `${x.label} 의 대체 자재` })),
    { value: 'NEW_LINE', label: '새 자재로 추가 ( BOM 구성 변경 · 승인 풀림 )' },
]);

// 규격 칸 고르기 목록 : 품번 → 그 품번으로 등록된 자재의 규격들 ( 목록을 열 때 한 번 불러온다 )
const specsByCode = reactive({});
const newSpecHint = computed(() => props.canCreate ? '이 품번에 없는 규격입니다. [적용]하면 새 자재로 등록합니다.' : '이 품번에 없는 규격입니다.');
async function loadSpecs(code) {
    if (!code || specsByCode[code]) return;
    specsByCode[code] = [];
    try {
        const { data } = await window.axios.get(route('common.items.search'), { params: { code, types: ['MATERIAL'], limit: 50 } });
        specsByCode[code] = [...new Set((data.rows ?? []).map(r => r.spec).filter(Boolean))];
    } catch (e) {
        delete specsByCode[code];   // 다음에 다시
    }
}
// 그 줄의 규격 목록 = 불러온 그 품번의 규격 + 지금 고른 자재의 규격 ( 아직 안 불러왔어도 지금 값은 "있는 규격" )
function specOptions(row) {
    const list = specsByCode[row.child_item_code] ?? [];
    const cur  = row._item_spec;
    return cur && !list.some(x => specKey(x) === specKey(cur)) ? [cur, ...list] : list;
}
// 재질 칸 ( 12-17 ) : 목록 = 코드관리 재질 + 지금 자재의 재질 · 자재( 대분류 )만 · 품목관리 쓰기 권한이 있을 때만 고친다
const NEW_MATERIAL_HINT = '재질 목록에 없는 새 재질입니다. [적용]하면 재질 목록에 추가합니다.';
const { codes } = useCommonCode(['MATERIAL']);
const materialKinds = new Set(ITEM_KINDS.MATERIAL.map(k => k.value));
const canEditMaterial = (row) => !ro.value && props.canCreate && !!row.child_item_idx && materialKinds.has(row.child_item_kind);
function materialOptions(row) {
    const list = (codes.MATERIAL ?? []).map(c => c.name);
    const cur  = row._item_material;
    return cur && !list.some(x => specKey(x) === specKey(cur)) ? [cur, ...list] : list;
}
const allRows = () => lines.flatMap(l => [l, ...l.substitutes]);
const materialOf = (row) => String(row.child_item_material ?? '').trim();
const materialChanged = (row) => !!row.child_item_idx && canEditMaterial(row) && materialOf(row) !== (row._item_material ?? '');
// 창을 열 때 자재의 지금 재질을 다시 읽는다 ( 수주 창을 연 뒤 품목관리 · 다른 줄에서 재질을 고쳤을 수 있다 )
onMounted(async () => {
    const ids = [...new Set(allRows().map(r => Number(r.child_item_idx)).filter(Boolean))];
    try {
        for (let i = 0; i < ids.length; i += 50) {
            const { data } = await window.axios.get(route('common.items.search'), { params: { ids: ids.slice(i, i + 50) } });
            const byIdx = new Map((data.rows ?? []).map(x => [Number(x.item_idx), x.material ?? '']));
            allRows().forEach(r => {
                const m = byIdx.get(Number(r.child_item_idx));
                if (m === undefined || materialChanged(r)) return;   // 그새 고친 칸은 그대로
                r.child_item_material = r._item_material = m;
            });
        }
    } catch (e) { /* 못 읽으면 받은 값 그대로 */ }
});

function rememberSpec(it) {
    if (it?.spec && specsByCode[it.item_code] && !specsByCode[it.item_code].some(x => specKey(x) === specKey(it.spec))) {
        specsByCode[it.item_code] = [...specsByCode[it.item_code], it.spec];
    }
}

// 품목을 고르면( 고른 줄 ) 품번 · 품명 · 규격 · 소분류 · 단위를 줄에 ( 규격 칸이 쓴다 )
function applyItem(row, it) {
    if (!it) return;
    Object.assign(row, {
        child_item_idx: it.item_idx, child_item_code: it.item_code, child_item_name: it.item_name,
        child_item_material: it.material ?? '', _item_material: it.material ?? '', child_item_spec: it.spec ?? '', _item_spec: it.spec ?? '', _new_spec: null, child_item_kind: it.item_kind, child_item_unit: it.spec_unit,
        child_procure_type: it.procure_type ?? null,
    });
}

// 규격을 정하면 : 같은 품번 · 그 규격의 자재로 바꾼다
//   있으면 바로 그 자재로 / 없으면 _new_spec 에 적어 두고 [적용] 할 때 새 자재로 등록 ( 품목관리 쓰기 권한 — 취소하면 아무것도 안 생긴다 )
async function onSpecCommit(row, spec) {
    if (busy.value || !row.child_item_idx || !row.child_item_code) return;   // Enter 뒤 blur 등 겹친 확정은 한 번만
    if (specKey(spec) === specKey(row._item_spec)) { row._new_spec = null; return; }
    errorMsg.value = '';
    busy.value = true;
    try {
        const { data } = await window.axios.get(route('common.items.search'), { params: { code: row.child_item_code, types: ['MATERIAL'], limit: 50 } });
        const it = (data.rows ?? []).find(r => specKey(r.spec) === specKey(spec));
        if (it) {
            applyItem(row, it);
            return;
        }
        if (!props.canCreate) throw { message: `${row.child_item_code} · 규격 ${spec || '( 없음 )'} 자재가 없습니다. 품목관리에서 먼저 등록하세요.` };
        row._new_spec = String(spec ?? '').trim();   // [적용] 할 때 등록
    } catch (e) {
        row.child_item_spec = row._item_spec;   // 되돌림
        const s = e.response?.status;
        errorMsg.value = e.message && !e.response ? e.message
            : s === 422 ? Object.values(e.response.data.errors ?? {}).flat().join(' / ')
            : s === 403 ? '규격이 다른 자재를 등록할 권한이 없습니다. ( 품목관리 쓰기 )' : '규격을 바꾸지 못했습니다.';
    } finally {
        busy.value = false;
    }
}

function addLine() {
    lines.push({ bom_line_idx: null, source_bom_line_idx: null, child_item_idx: '', child_item_material: '', _item_material: '', child_item_spec: '', _item_spec: '', qty: 1, _routing_rk: '', calc_code: '', ext_n01: '', remark: '', substitutes: [] });
}
// 자재 여러 개 ( 11-27 ) — 자재 칸과 같은 조건( 자재만 · 이 품목 · 이미 있는 자재 제외 ) · 빈 줄부터 채우고 모자라면 줄 추가 · 소요 1
const modalStore = useModalStore();
function openItemsMulti() {
    modalStore.open(ItemSearchModal, {
        modalTitle: '자재 여러 개 추가',
        remote: MATERIAL_ONLY, showType: true, multiple: true,
        exclude: [props.itemIdx, ...lines.map(l => l.child_item_idx)].filter(x => x !== '' && x !== null && x !== undefined),
        onPickMany: (items) => items.forEach(it => {
            let l = lines.find(x => x.child_item_idx === '' || x.child_item_idx === null);
            if (!l) { addLine(); l = lines[lines.length - 1]; }
            applyItem(l, it);
        }),
    }, { size: 'xl' });
}
function addSub(l) {
    l.substitutes.push({ child_item_idx: '', child_item_material: '', _item_material: '', child_item_spec: '', _item_spec: '', qty: l.qty || 1, calc_code: '', ext_n01: '', remark: '' });
    open.add(keyOf(l));
}

// 재질을 고친 자재 → 품목의 재질 바꾸기 ( true = 계속 · 새 규격 줄은 새 자재로 등록될 때 그 재질로 들어가므로 뺀다 )
async function saveMaterials() {
    const changed = new Map();   // 품목 IDX → 줄 ( 같은 자재가 여러 줄이면 하나로 )
    for (const row of allRows().filter(r => materialChanged(r) && (r._new_spec === null || r._new_spec === undefined))) {
        const same = changed.get(Number(row.child_item_idx));
        if (same && materialOf(same) !== materialOf(row)) {
            errorMsg.value = '';
            errorMsg.value = `${row.child_item_code} 자재가 두 줄에 있는데 재질이 서로 다릅니다. 같게 맞춰 주세요.`;
            return false;
        }
        changed.set(Number(row.child_item_idx), row);
    }
    if (!changed.size) return true;

    const text = [...changed.values()].map(r => `${withSpec(itemLabel({ item_code: r.child_item_code, item_name: r.child_item_name }), r.child_item_spec)} : ${r._item_material || '( 없음 )'} → ${materialOf(r) || '( 없음 )'}`).join('\n');
    const ok = await showAlert('자재 재질 변경', `품목관리의 재질이 바뀌어 이 자재를 쓰는 모든 곳에 적용됩니다.\n\n${text}\n\n바꿀까요?`, 'warning', 'confirm');
    if (!ok.isConfirmed) return false;

    busy.value = true;
    errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('config.item.quickItemMaterial'), { items: [...changed.entries()].map(([item_idx, r]) => ({ item_idx, material: materialOf(r) || null })) });
        const byIdx = new Map((data.items ?? []).map(x => [Number(x.item_idx), x.material ?? '']));
        allRows().forEach(r => { if (byIdx.has(Number(r.child_item_idx)) && (r._new_spec === null || r._new_spec === undefined)) r.child_item_material = r._item_material = byIdx.get(Number(r.child_item_idx)); });
        clearCommonCodeCache(['MATERIAL']);   // 새 재질이 코드에 더해졌을 수 있다
        return true;
    } catch (e) {
        const s = e.response?.status;
        errorMsg.value = s === 422 ? Object.values(e.response.data.errors ?? {}).flat().join(' / ')
            : s === 403 ? '자재의 재질을 바꿀 권한이 없습니다. ( 품목관리 쓰기 )' : '자재의 재질을 바꾸지 못했습니다.';
        return false;
    } finally {
        busy.value = false;
    }
}

async function reload() {
    const r = await showAlert('기존 BOM 정보 불러오기', '지금 자재를 지우고 품목의 활성 BOM 을 다시 불러옵니다. 계속할까요?', 'warning', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true;
    errorMsg.value = '';
    try {
        const { data } = await window.axios.get(route('order.sales.itemBom', props.itemIdx));
        // clone : 원래 규격( _item_spec )도 같이 — 없으면 규격 칸이 모두 「새 규격」 으로 나온다 ( 12-17 )
        lines.splice(0, lines.length, ...clone(linkRouting(data.lines ?? [], props.routingRows)));
        loadItemBom();
    } catch (e) {
        errorMsg.value = '품목 BOM 을 불러오지 못했습니다.';
    } finally {
        busy.value = false;
    }
}

// [적용] : 재질을 고친 자재는 확인받고 품목의 재질을 바꾸고, 새 규격 줄( _new_spec )은 새 자재로 등록하고 담는다 — 하나라도 못 하면 창을 닫지 않는다
async function apply() {
    if (!(await saveMaterials())) return;
    const pending = lines.flatMap(l => [l, ...l.substitutes]).filter(r => r._new_spec !== null && r._new_spec !== undefined);
    if (pending.length) {
        busy.value = true;
        errorMsg.value = '';
        try {
            for (const row of pending) {
                // 같은 품번 · 규격의 미사용 자재가 있으면 다시 사용으로 바꿔 쓸지 묻는다 ( 취소하면 멈춤 )
                const data = await quickMaterial({
                    item_code: row.child_item_code, item_name: row.child_item_name, spec: row._new_spec || null, material: materialOf(row) || null,
                    item_kind: row.child_item_kind || 'RAW', spec_unit: row.child_item_unit || 'EA',
                });
                if (data.cancelled) {
                    throw { message: `${row.child_item_code} · 규격 ${row._new_spec} 은 미사용 자재로 있습니다. 다시 사용으로 바꾸거나 다른 규격을 쓰세요.` };
                }
                applyItem(row, data.item);
                rememberSpec(data.item);
                clearCommonCodeCache(['MATERIAL']);
            }
        } catch (e) {
            const s = e.response?.status;
            errorMsg.value = e.message && !e.response ? e.message
                : s === 422 ? Object.values(e.response.data.errors ?? {}).flat().join(' / ')
                : s === 403 ? '새 자재를 등록할 권한이 없습니다. ( 품목관리 쓰기 )' : '새 자재를 등록하지 못했습니다.';
            return;
        } finally {
            busy.value = false;
        }
    }
    props.onApply?.(clone(lines));
    emit('close');
}
</script>
