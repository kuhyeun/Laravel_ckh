<!-- 공구 구매요청 ( 11-30 · 공구 관리 [구매요청] ) — 모달 본체
     - 요청 1건 = 공구 여러 개 → 구매관리 「공구 요청」 탭에 올라가 발주된다 · 구매 담당에게 알림
     - tools : 목록에서 체크한 공구 — 수량 기본값 = 모자란 수량 − 요청 중 − 입고 예정 ( 0 이하면 1 )
     - [+ 공구] 로 더 넣는다 · 같은 공구는 한 번만 -->
<template>
    <div class="mt-3 text-sm">
        <div v-if="errorMsg" class="mb-3 text-xs text-red-500 whitespace-pre-line">{{ errorMsg }}</div>

        <div class="grid grid-cols-3 gap-x-4 gap-y-3">
            <FormField label="필요일" :error="errors.need_date">
                <BaseDatePicker v-model="form.need_date" class="w-full" />
            </FormField>
            <FormField label="요청 사유" class="col-span-2" :error="errors.reason">
                <BaseInput v-model="form.reason" class="w-full" maxlength="200" placeholder="예: 적정 재고 부족 · 설비-1 교체용" />
            </FormField>
        </div>

        <div class="mt-4 flex items-center gap-2 mb-1.5">
            <span class="text-xs font-semibold text-gray-500">공구 <span class="text-red-500">*</span></span>
            <span class="text-xs text-gray-400">( {{ form.lines.length }} )</span>
            <div class="flex-1"></div>
            <BaseButton size="sm" variant="secondary" @click="addLine">+ 공구</BaseButton>
        </div>
        <p v-if="errors.lines" class="text-xs text-red-500 mb-1">{{ errors.lines[0] }}</p>
        <div class="border rounded overflow-auto max-h-[50vh]">
            <table class="w-full table-fixed text-xs">
                <colgroup><col class="w-8" /><col /><col class="w-28" /><col class="w-24" /><col class="w-32" /><col class="w-48" /><col class="w-10" /></colgroup>
                <thead class="bg-gray-50 text-gray-500 sticky top-0 z-[1]">
                    <tr>
                        <th class="px-2 py-1.5">#</th>
                        <th class="px-2 py-1.5 text-left">공구 *</th>
                        <th class="px-2 py-1.5 text-right">현재고</th>
                        <th class="px-2 py-1.5 text-right">적정 재고</th>
                        <th class="px-2 py-1.5 text-right">요청 수량 *</th>
                        <th class="px-2 py-1.5 text-left">비고</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!form.lines.length"><td colspan="7" class="px-2 py-4 text-center text-gray-400">[+ 공구]로 넣으세요.</td></tr>
                    <tr v-for="(l, i) in form.lines" :key="l._key" class="border-t align-top">
                        <td class="px-2 text-center text-gray-400 leading-[30px] py-1">{{ i + 1 }}</td>
                        <td class="px-1.5 py-1">
                            <ItemPicker v-model="l.item_idx" :remote="TOOL_REMOTE" placeholder="공구 선택" :exclude="form.lines.filter(x => x !== l && x.item_idx).map(x => x.item_idx)"
                                :current="l.item_code ? { item_code: l.item_code, item_name: l.item_name, spec: l.spec } : null" @select="row => onPick(l, row)" />
                            <p v-if="lineError(i, 'item_idx')" class="text-[11px] text-red-500">{{ lineError(i, 'item_idx') }}</p>
                            <p v-else-if="l.pending_qty || l.incoming_qty" class="text-[11px] text-amber-700">
                                {{ [l.pending_qty ? `요청 중 ${fmtNum(l.pending_qty)}` : '', l.incoming_qty ? `입고 예정 ${fmtNum(l.incoming_qty)}` : ''].filter(Boolean).join(' · ') }}
                            </p>
                        </td>
                        <td class="px-2 text-right leading-[30px] py-1" :class="l.short ? 'text-red-600 font-semibold' : 'text-gray-600'">{{ l.item_idx ? `${fmtNum(l.stock_qty ?? 0)} ${l.spec_unit ?? ''}` : '' }}</td>
                        <td class="px-2 text-right text-gray-500 leading-[30px] py-1">{{ l.safety_stock ? fmtNum(l.safety_stock) : '' }}</td>
                        <td class="px-1.5 py-1">
                            <div class="flex items-center gap-1">
                                <BaseInput v-model="l.qty" type="number" min="0" class="w-full text-right" />
                                <span class="shrink-0 text-gray-500">{{ l.spec_unit }}</span>
                            </div>
                            <p v-if="lineError(i, 'qty')" class="text-[11px] text-red-500">{{ lineError(i, 'qty') }}</p>
                        </td>
                        <td class="px-1.5 py-1"><BaseInput v-model="l.remark" class="w-full" maxlength="200" /></td>
                        <td class="px-1 text-center leading-[30px] py-1">
                            <button type="button" class="px-1.5 text-gray-400 hover:text-red-500" title="공구 빼기" @click="form.lines.splice(i, 1); errors = {}">✕</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="mt-1 text-xs text-gray-400">요청하면 구매관리의 「공구 요청」에 올라가고 구매 담당에게 알림이 갑니다. 발주 전에는 「구매요청 내역」에서 취소할 수 있습니다.</p>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">취소</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="saving" @click="save">구매요청</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import { fmtNum } from '@core/Utils/format';
import { qtyErrors } from '@core/Utils/lineQty';

const props = defineProps({
    tools:   { type: Array,    default: () => [] },   // 목록에서 체크한 공구 ( 목록 행 — 재고 · 적정 재고 · 요청 중 · 입고 예정 )
    known:   { type: Array,    default: () => [] },   // 지금 목록 전체 ( [+ 공구]로 고른 공구의 재고 표시 )
    onSaved: { type: Function, default: null },
});
const emit = defineEmits(['close']);

const TOOL_REMOTE = { types: ['TOOL'] };
let keySeq = 0;
// 기본 수량 = 모자란 수량 − 요청 중 − 입고 예정 ( 0 이하면 1 )
const suggest = (t) => Math.max(1, Math.round(((t.lack_qty ?? 0) - (t.pending_qty ?? 0) - (t.incoming_qty ?? 0)) * 1e6) / 1e6);
const lineOf = (t) => ({
    _key: ++keySeq, item_idx: t?.item_idx ?? '', item_code: t?.item_code ?? '', item_name: t?.item_name ?? '', spec: t?.spec ?? '', spec_unit: t?.spec_unit ?? '',
    stock_qty: t?.stock_qty, safety_stock: t?.safety_stock, short: t?.short, pending_qty: t?.pending_qty, incoming_qty: t?.incoming_qty,
    qty: t ? String(suggest(t)) : '', remark: '',
});
const form = reactive({ need_date: '', reason: '', lines: props.tools.length ? props.tools.map(lineOf) : [lineOf(null)] });

function addLine() { form.lines.push(lineOf(null)); }
function onPick(l, row) {
    if (!row) return;
    const t = props.known.find(k => Number(k.item_idx) === Number(row.item_idx));
    Object.assign(l, lineOf(t ?? { item_idx: row.item_idx, item_code: row.item_code, item_name: row.item_name, spec: row.spec, spec_unit: row.spec_unit }), { _key: l._key });
}

const errors   = ref({});
const errorMsg = ref('');
const saving   = ref(false);
const lineError = (i, f) => errors.value[`lines.${i}.${f}`]?.[0] ?? '';

async function save() {
    const qErr = qtyErrors(form.lines);
    if (Object.keys(qErr).length) { errors.value = qErr; errorMsg.value = ''; return; }
    saving.value = true;
    errors.value = {};
    errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('equip.tool.request'), {
            need_date: form.need_date || null,
            reason:    form.reason || null,
            lines:     form.lines.map(l => ({ item_idx: l.item_idx === '' ? null : Number(l.item_idx), qty: l.qty, remark: l.remark || null })),
        });
        props.onSaved?.(data);
        emit('close');
    } catch (e) {
        const status = e.response?.status;
        if (status === 422) {
            errors.value = e.response.data.errors || {};
            const shown = /^(need_date|reason|lines(\.\d+\.(item_idx|qty))?)$/;
            const other = Object.entries(errors.value).filter(([k]) => !shown.test(k)).flatMap(([, v]) => v);
            if (other.length) errorMsg.value = other.join('\n');
        } else {
            errorMsg.value = status === 403 ? '권한이 없습니다.' : '구매요청을 올리지 못했습니다.';
        }
    } finally {
        saving.value = false;
    }
}
</script>
