<!-- 공정 등록/수정 폼 ( BAS-04 ) — 모달 본체
     - process prop( 목록 행 ) 있으면 수정 : 열릴 때 사용 가능 설비까지 다시 조회
     - 기본정보 + 사용 가능 설비 N ( 기본 설비 하나 · 물림·세팅 손실 ) → 한 번에 저장
     - 시스템 기본 공정( is_system = Y )은 안내만 표시, 일반 공정과 같이 수정 가능
     - 삭제 없음 : 사용 여부로 내림 -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <div v-if="errorMsg" class="mb-3 text-xs text-red-500">{{ errorMsg }}</div>
        <div v-if="isSystem" class="mb-3 px-3 py-2 rounded bg-gray-50 text-xs text-gray-500">
            시스템 기본 공정입니다. 생산 기능( 작업지시·실적 )이 추가되면 시작·종료 시각 없이 완료만 처리하는 공정으로 쓰입니다.
        </div>

        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중...</p>

        <template v-else>
            <!-- 기본 -->
            <div class="grid grid-cols-2 gap-x-4 gap-y-3">
                <!-- 새 공정은 비우면 자동( PR-01 … · 12-02 ) · 수정은 필수 -->
                <FormField label="공정코드" :required="isEdit" :hint="isEdit ? '' : '비우면 자동'" :error="errors.process_code">
                    <BaseInput v-model="form.process_code" class="w-full" :placeholder="isEdit ? '예: OP-020' : '비우면 자동 ( 예: PR-01 )'" :disabled="readonly" />
                </FormField>
                <FormField label="공정명" required :error="errors.process_name">
                    <BaseInput v-model="form.process_name" class="w-full" :disabled="readonly" />
                </FormField>
                <FormField label="공정 구분" required :error="errors.process_type" class="col-span-2">
                    <div class="flex items-center gap-5 h-[30px]">
                        <label v-for="t in PROCESS_TYPES" :key="t.value" class="inline-flex items-center gap-1.5" :class="readonly ? 'cursor-not-allowed opacity-60' : 'cursor-pointer'">
                            <input type="radio" class="accent-blue-600" :value="t.value" v-model="form.process_type" :disabled="readonly" />
                            <span>{{ t.label }}</span>
                        </label>
                    </div>
                </FormField>
                <!-- 기본 외주처 ( 외주 공정만 · 11-25 ) — 외주 출고 · 외주 발주에서 외주처가 비어 있으면 이 값으로 채운다 -->
                <FormField v-if="form.process_type === 'SUBCON'" label="기본 외주처" hint="외주 출고 · 발주 때 먼저 채워집니다" :error="errors.default_partner_idx" class="col-span-2">
                    <PartnerSelect v-model="form.default_partner_idx" :options="partnerOptions" all-label="( 없음 )"
                        :current="form.default_partner_name ? { partner_name: form.default_partner_name } : null" current-note="외주처 아님 · 미사용" class="w-full" :disabled="readonly" />
                </FormField>
                <div>
                    <label class="block text-gray-500 font-medium mb-1">
                        구분 코드 <span class="text-xs text-gray-400">( 라우트시트 인쇄 · 영문 대문자 1~3자 )</span>
                    </label>
                    <BaseInput
                        :model-value="form.class_code"
                        class="w-full" placeholder="예: F" :disabled="readonly"
                        @update:model-value="v => form.class_code = String(v).toUpperCase().replace(/[^A-Z]/g, '').slice(0, 3)"
                    />
                    <p v-if="errors.class_code" class="text-xs text-red-500 mt-0.5">{{ errors.class_code[0] }}</p>
                </div>
                <!-- 초 · 중 · 종 검사 기본값 ( 11-18 ) : 생산 · 설비생산 공정의 옵션 — 라우팅 · 작업지시에 이 공정을 넣을 때 받아 간다 ( 줄마다 고칠 수 있다 )
                     검사 공정은 일반 검사 하나뿐이라 검사 종류 칸은 없앴다 -->
                <div>
                    <label class="block text-gray-500 font-medium mb-1">초 · 중 · 종 검사 <span class="text-xs text-gray-400">( 생산 공정만 · 기본값 )</span></label>
                    <div class="flex items-center gap-4 h-[30px]" :class="iflOk ? '' : 'opacity-40'">
                        <label v-for="k in IFL_KEYS" :key="k.key" class="inline-flex items-center gap-1.5 cursor-pointer">
                            <input type="checkbox" class="base-checkbox w-4 h-4" :checked="form[k.key] === 'Y'" :disabled="readonly || !iflOk" @change="e => form[k.key] = e.target.checked ? 'Y' : 'N'" />
                            {{ k.label }}
                        </label>
                    </div>
                    <p class="text-[11px] text-gray-400 mt-0.5">이 공정의 시작 · 도중 · 끝에 하는 검사입니다. 판정은 품질관리 &gt; 공정검사에서 넣고, 생산 입력은 막지 않습니다.</p>
                </div>
                <div class="col-span-2 pt-1">
                    <BaseCheckbox variant="switch" v-model="form.is_use" true-value="Y" false-value="N" :disabled="readonly">
                        {{ form.is_use === 'Y' ? '사용' : '미사용' }}
                    </BaseCheckbox>
                </div>
            </div>

            <!-- 사용 가능 설비 N -->
            <div class="mt-5">
                <div class="flex items-center justify-between mb-2">
                    <div>
                        <span class="text-sm font-semibold text-gray-600">사용 가능 설비</span>
                        <span v-if="form.process_type === 'EQUIPMENT'" class="ml-1 text-xs text-red-500">* 설비생산은 1개 이상 필수</span>
                        <p class="text-xs text-gray-400 mt-0.5">물림·세팅 손실은 이 설비에 물릴 때 못 쓰게 되는 길이입니다( 품목 단위, 자르지 않는 공정은 0 )</p>
                    </div>
                    <BaseButton v-if="!readonly" size="sm" variant="secondary" :disabled="!availableEquipments.length" @click="addEquipment">+ 설비</BaseButton>
                </div>
                <p v-if="errors.equipments" class="mb-2 text-xs text-red-500">{{ errors.equipments[0] }}</p>
                <p v-if="!readonly && !equipLoading && !equipmentOptions.length" class="mb-2 text-xs text-amber-600">
                    사용 중인 설비가 없습니다. 설비관리에서 먼저 등록하세요.
                </p>

                <div class="overflow-x-auto border rounded">
                    <table class="w-full min-w-[424px] table-fixed text-sm">
                        <colgroup>
                            <col>
                            <col class="w-16">
                            <col class="w-40">
                            <col v-if="!readonly" class="w-10">
                        </colgroup>
                        <thead class="bg-gray-50 text-gray-500">
                            <tr>
                                <th class="px-2 py-1.5 font-medium">설비 <span class="text-red-400">*</span></th>
                                <th class="px-2 py-1.5 font-medium">기본</th>
                                <th class="px-2 py-1.5 font-medium">물림·세팅 손실</th>
                                <th v-if="!readonly" class="px-2 py-1.5"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!form.equipments.length">
                                <td :colspan="readonly ? 3 : 4" class="px-2 py-4 text-center text-gray-400">등록된 설비가 없습니다.</td>
                            </tr>
                            <tr v-for="(r, i) in form.equipments" :key="r._rowKey" class="border-t align-top">
                                <td class="px-1.5 py-1">
                                    <BaseSelect v-model="r.equipment_idx" :options="rowEquipmentOptions(r)" size="md" class="w-full" placeholder="설비 선택" :disabled="readonly" />
                                    <p v-if="rowError(i, 'equipment_idx')" class="text-[11px] text-red-500">{{ rowError(i, 'equipment_idx') }}</p>
                                </td>
                                <td class="px-1.5 py-1 text-center leading-[30px]">
                                    <input type="radio" class="accent-blue-600" :checked="r.is_default === 'Y'" :disabled="readonly" @change="setDefault(i)" />
                                </td>
                                <td class="px-1.5 py-1">
                                    <BaseInput v-model="r.setup_loss" type="number" min="0" :empty-value="0" size="md" class="w-full text-right" :disabled="readonly" />
                                    <p v-if="rowError(i, 'setup_loss')" class="text-[11px] text-red-500">{{ rowError(i, 'setup_loss') }}</p>
                                </td>
                                <td v-if="!readonly" class="px-1.5 text-center py-1 leading-[30px]">
                                    <button type="button" class="inline-flex items-center h-[30px] align-top px-1.5 text-gray-400 hover:text-red-500" title="행 삭제" @click="removeEquipment(i)">✕</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <FormField label="비고" class="mt-4">
                <textarea v-model="form.remark" rows="2" class="base-input w-full" :class="readonly ? 'resize-none': 'resize-y'" :disabled="readonly"></textarea>
            </FormField>
        </template>

        <!-- 액션 -->
        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">{{ readonly ? '닫기' : '취소' }}</BaseButton>
            <BaseButton v-if="!readonly" variant="primary" size="sm" :disabled="saving || loading" @click="save">
                {{ isEdit ? '저장' : '등록' }}
            </BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseCheckbox from '@core/Components/Base/BaseCheckbox.vue';
import FormField from '@core/Components/Common/FormField.vue';
import PartnerSelect from '@core/Components/Common/PartnerSelect.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { showAlert } from '@core/Utils/message';
import { PROCESS_TYPES, INSPECTION_KINDS } from '@core/Components/Config/processCodes';

const props = defineProps({
    process:  { type: Object,   default: null },   // 목록 행 ( process_idx 로 상세 재조회 )
    canWrite: { type: Boolean,  default: false },
    onSaved:  { type: Function, default: null },
});
const emit = defineEmits(['close']);

const isEdit   = computed(() => !!props.process?.process_idx);
const isSystem = computed(() => props.process?.is_system === 'Y');
const readonly = computed(() => !props.canWrite);

// ---- 폼 ----
let rowSeq = 0;
const form = reactive({
    process_idx:     props.process?.process_idx ?? null,
    process_code:    '',
    process_name:    '',
    process_type:    'PRODUCTION',
    class_code:      '',
    inspection_kind: 'NORMAL',
    insp_first: 'N', insp_middle: 'N', insp_last: 'N',   // 초 · 중 · 종 검사 기본값 ( 생산 공정 · 11-18 )
    default_partner_idx:  '',   // 기본 외주처 ( 외주 공정만 · 11-25 )
    default_partner_name: '',
    is_use:          'Y',
    remark:          '',
    equipments:      [],   // [{ _rowKey, equipment_idx, equipment_name, equipment_is_use, is_default, setup_loss }]
});

function applyProcess(p) {
    Object.assign(form, {
        process_idx:     p.process_idx,
        process_code:    p.process_code ?? '',
        process_name:    p.process_name ?? '',
        process_type:    p.process_type ?? 'PRODUCTION',
        class_code:      p.class_code ?? '',
        inspection_kind: p.inspection_kind ?? 'NORMAL',
        insp_first: p.insp_first ?? 'N', insp_middle: p.insp_middle ?? 'N', insp_last: p.insp_last ?? 'N',
        default_partner_idx:  p.default_partner_idx ?? '',
        default_partner_name: p.default_partner_name ?? '',
        is_use:          p.is_use ?? 'Y',
        remark:          p.remark ?? '',
        equipments:      (p.equipments ?? []).map(e => ({ ...e, _rowKey: `e${++rowSeq}` })),
    });
    loadedEquipIdxs = (p.equipments ?? []).map(e => Number(e.equipment_idx));
}
let loadedEquipIdxs = [];   // 불러온 설비 후보 — 저장 때 뺀 설비를 찾는다 ( 11-30 )

// 후보에서 뺀 설비를 공정 줄( 품목 · 라우팅 · 수주 )에 지정해 두었으면 알리고 묻는다 ( 11-30 ) — 계속하면 그 지정에서 빠진다
async function confirmRemovedEquip() {
    if (!form.process_idx) return true;
    const now = form.equipments.map(r => Number(r.equipment_idx));
    const removed = loadedEquipIdxs.filter(x => !now.includes(x));
    if (!removed.length) return true;
    try {
        const { data } = await window.axios.get(route('config.process.equipUsage'), { params: { process_idx: form.process_idx, equipment_idxs: removed } });
        if (!data.lines) return true;
        const r = await showAlert('설비 지정에서 빠집니다', `뺀 설비를 지정해 둔 공정 줄 ${data.lines}개( 품목 ${data.items}개 )에서도 그 설비가 빠지고, 남은 설비의 우선순위가 당겨집니다. 계속할까요?`, 'warning', 'confirm');
        return r.isConfirmed;
    } catch (e) {
        return true;   // 확인을 못 해도 저장은 된다 ( 서버가 정리한다 )
    }
}

// ---- 설비 선택지 ----
const equipmentOptions = ref([]);   // 사용 중 설비 [{ value, label }]
const equipLoading     = ref(false);

async function loadEquipmentOptions() {
    equipLoading.value = true;
    try {
        const { data } = await window.axios.get(route('config.process.equipments'));
        equipmentOptions.value = (data.equipments ?? []).map(e => ({ value: e.equipment_idx, label: `${e.equipment_name} [${e.equipment_code}]` }));
    } catch (e) {
        errorMsg.value = '설비 목록을 불러오지 못했습니다.';
    } finally {
        equipLoading.value = false;
    }
}

// 아직 어떤 행에도 고르지 않은 설비
const availableEquipments = computed(() =>
    equipmentOptions.value.filter(o => !form.equipments.some(r => Number(r.equipment_idx) === Number(o.value)))
);

// 행별 선택지 : 다른 행에서 고른 설비는 제외, 현재 값이 미사용 설비면 표시용으로 추가
function rowEquipmentOptions(row) {
    const others = new Set(form.equipments.filter(r => r !== row).map(r => Number(r.equipment_idx)));
    const opts   = equipmentOptions.value.filter(o => !others.has(Number(o.value)));
    if (row.equipment_idx && !opts.some(o => Number(o.value) === Number(row.equipment_idx))) {
        opts.push({ value: row.equipment_idx, label: `${row.equipment_name ?? row.equipment_idx} ( 미사용 )` });
    }
    return opts;
}

function addEquipment() {
    form.equipments.push({
        _rowKey:       `e${++rowSeq}`,
        equipment_idx: availableEquipments.value[0]?.value ?? '',
        // 첫 설비는 기본으로
        is_default:    form.equipments.some(r => r.is_default === 'Y') ? 'N' : 'Y',
        setup_loss:    0,
    });
}

// 기본 설비는 하나 → 라디오처럼 동작
function setDefault(i) {
    form.equipments.forEach((r, idx) => { r.is_default = idx === i ? 'Y' : 'N'; });
}

// 기본 설비 행을 지우면 남은 첫 행을 기본으로
function removeEquipment(i) {
    const wasDefault = form.equipments[i].is_default === 'Y';
    form.equipments.splice(i, 1);
    if (wasDefault && form.equipments.length) {
        form.equipments[0].is_default = 'Y';
    }
}

// ---- 초기 로드 ----
const loading = ref(false);
onMounted(async () => {
    if (!readonly.value) {
        loadEquipmentOptions();
        loadPartnerOptions();
    }
    if (!isEdit.value) return;

    loading.value = true;
    try {
        const { data } = await window.axios.get(route('config.process.show', form.process_idx));
        applyProcess(data.process);
    } catch (e) {
        errorMsg.value = e.response?.status === 404 ? '공정을 찾을 수 없습니다. 목록을 새로고침하세요.' : '공정을 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
});

// ---- 저장 ----
const errors   = ref({});
const errorMsg = ref('');
const saving   = ref(false);

// 초 · 중 · 종을 붙일 수 있는 공정 : 생산 · 설비생산 ( 시스템 공정 제외 — 서버 Process::isIfl )
// ---- 기본 외주처 선택지 ( 외주처 · 11-25 ) ----
const partnerOptions = ref([]);
async function loadPartnerOptions() {
    try {
        const { data } = await window.axios.get(route('config.process.partners'));
        partnerOptions.value = data.partners ?? [];
    } catch (e) { /* 못 불러와도 공정 저장은 된다 */ }
}

const IFL_KEYS = [{ key: 'insp_first', label: '초물' }, { key: 'insp_middle', label: '중물' }, { key: 'insp_last', label: '종물' }];
const iflOk    = computed(() => ['PRODUCTION', 'EQUIPMENT'].includes(form.process_type) && props.process?.is_system !== 'Y');

const rowError = (i, field) => errors.value[`equipments.${i}.${field}`]?.[0] ?? '';

async function save() {
    if (!(await confirmRemovedEquip())) return;
    saving.value = true;
    errors.value = {};
    errorMsg.value = '';
    try {
        const payload = {
            ...form,
            inspection_kind: form.process_type === 'INSPECTION' ? 'NORMAL' : null,
            ...Object.fromEntries(IFL_KEYS.map(k => [k.key, iflOk.value ? form[k.key] : 'N'])),
            default_partner_idx: form.process_type === 'SUBCON' && form.default_partner_idx !== '' ? Number(form.default_partner_idx) : null,
            default_partner_name: undefined,
            equipments: form.equipments.map(r => ({
                equipment_idx: r.equipment_idx === '' ? null : Number(r.equipment_idx),
                is_default:    r.is_default,
                setup_loss:    r.setup_loss,
            })),
        };
        const { data } = await window.axios.post(route('config.process.save'), payload);
        props.onSaved?.(data.process);
        emit('close');
    } catch (e) {
        if (e.response?.status === 422)      errors.value = e.response.data.errors || {};
        else if (e.response?.status === 403) errorMsg.value = '저장 권한이 없습니다.';
        else if (e.response?.status === 404) errorMsg.value = '공정을 찾을 수 없습니다. 목록을 새로고침하세요.';
        else                                 errorMsg.value = '저장에 실패했습니다.';
    } finally {
        saving.value = false;
    }
}
</script>
