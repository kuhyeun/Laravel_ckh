<!-- 실적 유휴 시간 ( 12-01 · 공정 실적 창의 실적 이력 [유휴] ) — 모달 본체
     - 위 : 작업 시간 · 총 시간 · 유휴 합 · 소요( = 총 − 유휴 )
     - 아래 : 유휴 목록 — 오른쪽 위 [+ 추가] 를 누르면 맨 위에 입력 줄( 시작 · 끝 · 사유 · 비고 ) → [저장] · [취소] / 줄마다 [수정]( 그 줄이 입력 줄로 ) · ✕ 지우기
     - 유휴는 작업 시간 안 · 서로 겹치지 않게 ( 서버가 막는다 ) -->
<template>
    <div class="mt-3 text-sm">
        <div class="grid grid-cols-4 gap-3 px-3 py-2.5 rounded border border-gray-200 bg-gray-50/60">
            <div class="col-span-2"><p class="text-xs text-gray-500">작업 시간</p><p class="h-6 flex items-center tabular-nums">{{ run.started_at }} ~ {{ run.worked_at }}</p></div>
            <div><p class="text-xs text-gray-500">총 시간 · 유휴</p><p class="h-6 flex items-center tabular-nums">{{ minText(totalMin) }} <span class="ml-1 text-amber-700">· 유휴 {{ minText(idleMin) }}</span></p></div>
            <div><p class="text-xs text-gray-500">소요 ( 총 − 유휴 )</p><p class="h-6 flex items-center font-semibold text-blue-700 tabular-nums">{{ minText(Math.max(0, totalMin - idleMin)) }}</p></div>
        </div>

        <div class="mt-4 flex items-center gap-2 mb-1.5">
            <span class="text-xs font-semibold text-gray-500">유휴</span>
            <span class="text-xs text-gray-400">( {{ idles.length }} )</span>
            <div class="flex-1"></div>
            <BaseButton v-if="canWrite && !editing" size="sm" variant="primary" @click="startAdd">+ 추가</BaseButton>
        </div>
        <div class="border rounded overflow-auto max-h-[45vh]">
            <table class="w-full table-fixed text-xs">
                <colgroup><col class="w-60" /><col class="w-60" /><col class="w-20" /><col class="w-32" /><col /><col class="w-32" /><col class="w-32" /></colgroup>
                <thead class="bg-gray-50 text-gray-500 sticky top-0 z-[1]">
                    <tr>
                        <th class="px-2 py-1.5 text-left">유휴 시작 *</th>
                        <th class="px-2 py-1.5 text-left">유휴 끝 *</th>
                        <th class="px-2 py-1.5 text-right">시간</th>
                        <th class="px-2 py-1.5 text-left">사유 *</th>
                        <th class="px-2 py-1.5 text-left">비고</th>
                        <th class="px-2 py-1.5">입력자</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="!listRows.length"><td colspan="7" class="px-2 py-4 text-center text-gray-400">{{ loading ? '불러오는 중…' : '유휴가 없습니다.' }}</td></tr>
                    <tr v-for="i in listRows" :key="i.idle_idx ?? 'new'" class="border-t" :class="isEditRow(i) ? 'bg-blue-50/40 align-top' : ''">
                        <!-- 입력 줄 ( [+ 추가] = 맨 위 새 줄 · [수정] = 그 줄 자리 ) -->
                        <template v-if="isEditRow(i)">
                            <td class="px-1.5 py-1"><BaseDatePicker v-model="row.idle_from" mode="datetime" class="w-full" /></td>
                            <td class="px-1.5 py-1"><BaseDatePicker v-model="row.idle_to" mode="datetime" class="w-full" /></td>
                            <td class="px-2 py-1 text-right tabular-nums text-gray-500 leading-[30px]">{{ rowMin > 0 ? minText(rowMin) : '' }}</td>
                            <td class="px-1.5 py-1"><BaseSelect v-model="row.reason_code" :options="reasonOptions" class="w-full" /></td>
                            <td class="px-1.5 py-1"><BaseInput v-model="row.remark" class="w-full" maxlength="200" @keyup.enter="save" /></td>
                            <td class="px-1.5 py-1"><UserSelect v-model="row.entered_by" :users="users" placeholder="입력자" class="w-full" /></td>
                            <td class="px-1.5 py-1 text-right whitespace-nowrap">
                                <BaseButton size="sm" variant="primary" :disabled="saving" @click="save">저장</BaseButton>
                                <BaseButton size="sm" variant="secondary" class="ml-1" :disabled="saving" @click="cancelEdit">취소</BaseButton>
                            </td>
                        </template>
                        <template v-else>
                            <td class="px-2 py-1.5 tabular-nums">{{ i.idle_from }}</td>
                            <td class="px-2 py-1.5 tabular-nums">{{ i.idle_to }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums text-amber-700">{{ minText(i.minutes) }}</td>
                            <td class="px-2 py-1.5">{{ i.reason }}</td>
                            <td class="px-2 py-1.5 truncate text-gray-600" :title="i.remark">{{ i.remark }}</td>
                            <td class="px-2 py-1.5 text-center text-gray-400 truncate">{{ i.created_by }}</td>
                            <td class="px-1 text-right whitespace-nowrap">
                                <template v-if="canWrite && !editing">
                                    <button type="button" class="px-1.5 text-gray-500 hover:text-blue-600" title="이 유휴 고치기" @click="startEdit(i)">수정</button>
                                    <button type="button" class="px-1.5 text-gray-400 hover:text-red-500" title="이 유휴 지우기" @click="remove(i)">✕</button>
                                </template>
                            </td>
                        </template>
                    </tr>
                </tbody>
            </table>
        </div>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">닫기</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import UserSelect from '@core/Components/Common/UserSelect.vue';
import { showAlert } from '@core/Utils/message';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    run:      { type: Object,   required: true },   // { run_idx, started_at, worked_at }
    reasons:  { type: Array,    default: () => [] },   // [{ system_code_key, system_code_name }]
    canWrite: { type: Boolean,  default: false },
    users:    { type: Array,    default: () => [] },   // 입력자 고르기 ( formData users )
    me:       { type: [Number, String], default: null },   // 로그인 계정 idx — 입력자 기본값
    onChange: { type: Function, default: null },
});
defineEmits(['close']);

const parse = (s) => s ? new Date(String(s).replace(' ', 'T')) : null;
const diffMin = (a, b) => { const x = parse(a), y = parse(b); return x && y ? Math.round((y - x) / 60000) : 0; };
const minText = (m) => { m = Math.max(0, Math.round(m || 0)); const h = Math.floor(m / 60), mm = m % 60; return h ? (mm ? `${h}시간 ${mm}분` : `${h}시간`) : `${mm}분`; };

const idles    = ref([]);
const loading  = ref(true);
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const totalMin = computed(() => diffMin(props.run.started_at, props.run.worked_at));
const idleMin  = computed(() => idles.value.reduce((s, i) => s + i.minutes, 0));
const reasonOptions = computed(() => props.reasons.map(r => ({ value: r.system_code_key, label: r.system_code_name })));

const editing = ref(false);
const editIdx = ref(null);   // 고치는 유휴 idle_idx ( null = 새로 넣기 )
const saving  = ref(false);
// 목록 + 새 입력 줄( 맨 위 )
const listRows  = computed(() => editing.value && editIdx.value === null ? [{ idle_idx: null }, ...idles.value] : idles.value);
const isEditRow = (i) => editing.value && i.idle_idx === editIdx.value;
const row = reactive({ idle_from: '', idle_to: '', reason_code: '', remark: '', entered_by: props.me ?? '' });
const rowMin = computed(() => diffMin(row.idle_from, row.idle_to));
const toInput = (s) => s ? String(s).replace(' ', 'T').slice(0, 16) : '';
function startAdd() {
    // 기본값 : 마지막 유휴 끝( 없으면 작업 시작 ) ~ 30분 뒤 ( 작업 종료를 넘지 않게 )
    const last = idles.value[idles.value.length - 1];
    const from = parse(last?.idle_to ?? props.run.started_at);
    const end  = parse(props.run.worked_at);
    const to   = new Date(Math.min(from.getTime() + 30 * 60000, end.getTime()));
    const fmt  = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}T${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
    Object.assign(row, { idle_from: fmt(from), idle_to: fmt(to), reason_code: row.reason_code || (reasonOptions.value[0]?.value ?? ''), remark: '', entered_by: props.me ?? '' });
    errorMsg.value = '';
    editIdx.value = null;
    editing.value = true;
}
// [수정] : 그 줄이 입력 줄로 바뀜 — 지금 값이 채워짐
function startEdit(i) {
    Object.assign(row, { idle_from: toInput(i.idle_from), idle_to: toInput(i.idle_to), reason_code: i.reason_code, remark: i.remark ?? '', entered_by: i.entered_by ?? (props.me ?? '') });
    errorMsg.value = '';
    editIdx.value = i.idle_idx;
    editing.value = true;
}
function cancelEdit() {
    editing.value = false;
    editIdx.value = null;
    errorMsg.value = '';
}

async function load() {
    loading.value = true;
    try { idles.value = (await window.axios.get(route('production.opResult.run.idles', props.run.run_idx))).data.idles ?? []; }
    catch (e) { errorMsg.value = '유휴를 불러오지 못했습니다.'; }
    finally { loading.value = false; }
}
const failText = (e, fallback) => e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat().join('\n') : (e.response?.status === 403 ? '권한이 없습니다.' : fallback);

async function save() {
    saving.value = true; errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('production.opResult.run.idleAdd'), { run_idx: props.run.run_idx, idle_idx: editIdx.value, ...row, remark: row.remark || null, entered_by: row.entered_by === '' || row.entered_by === null ? null : Number(row.entered_by) });
        idles.value = data.idles ?? [];
        editing.value = false;
        editIdx.value = null;
        props.onChange?.();
    } catch (e) {
        errorMsg.value = failText(e, editIdx.value ? '유휴를 고치지 못했습니다.' : '유휴를 넣지 못했습니다.');
    } finally {
        saving.value = false;
    }
}

async function remove(i) {
    const r = await showAlert('유휴 지우기', `${i.idle_from} ~ ${i.idle_to} · ${i.reason} 을 지웁니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    try {
        const { data } = await window.axios.post(route('production.opResult.run.idleDelete'), { idle_idx: i.idle_idx });
        idles.value = data.idles ?? [];
        props.onChange?.();
    } catch (e) {
        errorMsg.value = failText(e, '지우지 못했습니다.');
    }
}

onMounted(load);
</script>
