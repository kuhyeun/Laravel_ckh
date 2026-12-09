<!-- 불량유형 설정 ( 12-08 · 불량유형분석 [불량유형 등록] ) — 코드관리의 불량유형( DEFECT_TYPE )을 여기서 등록 · 수정 · 삭제
     - 권한 = 불량유형분석 메뉴의 쓰기 · 삭제 ( 서버 quality.defect.types · typeSave · typeDelete )
     - 코드키는 새로 넣을 때만 ( 지난 불량 기록이 이 키로 유형을 찾는다 )
     - 삭제 = 미사용으로 내림 ( 코드관리와 같은 규칙 ADR 0019 — 지난 기록에는 이름이 남고, 사용을 켜면 다시 쓴다 ) -->
<template>
    <div class="mt-3 text-sm flex flex-col">
        <div class="flex items-center justify-between pb-2">
            <span class="text-xs text-gray-500">총 <b class="text-gray-700">{{ rows.length }}</b> 건 · 삭제한 유형은 미사용으로 바뀌고 지난 기록에는 그대로 남습니다.</span>
            <BaseButton v-if="canWrite" size="sm" variant="secondary" :disabled="loading || busy" @click="add">+ 추가</BaseButton>
        </div>

        <div class="border border-gray-200 rounded overflow-auto max-h-[55vh]">
            <table class="w-full table-fixed">
                <colgroup><col class="w-36"><col class="w-40"><col><col class="w-20"><col class="w-14"><col class="w-14"></colgroup>
                <thead class="sticky top-0 z-[1] bg-gray-50 text-xs text-gray-500">
                    <tr>
                        <th class="px-2 py-1.5 text-left">코드키 <span class="text-red-500">*</span></th>
                        <th class="px-2 py-1.5 text-left">유형 이름 <span class="text-red-500">*</span></th>
                        <th class="px-2 py-1.5 text-left">설명</th>
                        <th class="px-2 py-1.5 text-center">정렬</th>
                        <th class="px-2 py-1.5 text-center">사용</th>
                        <th class="px-2 py-1.5 text-center">삭제</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="loading"><td colspan="6" class="px-2 py-6 text-center text-gray-400">불러오는 중…</td></tr>
                    <tr v-else-if="!rows.length"><td colspan="6" class="px-2 py-6 text-center text-gray-400">등록한 불량유형이 없습니다.</td></tr>
                    <tr v-for="r in rows" v-else :key="r.uid" class="border-t align-top" :class="r.is_use === 'N' ? 'bg-gray-50' : ''">
                        <td class="px-1.5 py-1">
                            <BaseInput v-model="r.system_code_key" size="sm" placeholder="예: SCRATCH" maxlength="30" :disabled="!canWrite || !!r.system_code_idx"
                                :title="r.system_code_idx ? '코드키는 등록 후 바꿀 수 없습니다' : ''" />
                            <p v-if="r.errors.system_code_key" class="text-xs text-red-500 mt-0.5">{{ r.errors.system_code_key }}</p>
                        </td>
                        <td class="px-1.5 py-1">
                            <BaseInput v-model="r.system_code_name" size="sm" maxlength="200" :disabled="!canWrite" />
                            <p v-if="r.errors.system_code_name" class="text-xs text-red-500 mt-0.5">{{ r.errors.system_code_name }}</p>
                        </td>
                        <td class="px-1.5 py-1">
                            <BaseInput v-model="r.system_code_desc" size="sm" maxlength="200" :disabled="!canWrite" />
                            <p v-if="r.errors.system_code_desc" class="text-xs text-red-500 mt-0.5">{{ r.errors.system_code_desc }}</p>
                        </td>
                        <td class="px-1.5 py-1">
                            <BaseInput v-model="r.sort_order" type="number" size="sm" min="0" :empty-value="0" :disabled="!canWrite" />
                            <p v-if="r.errors.sort_order" class="text-xs text-red-500 mt-0.5">{{ r.errors.sort_order }}</p>
                        </td>
                        <td class="px-1.5 py-2 text-center"><input v-model="r.is_use" type="checkbox" class="accent-blue-600" true-value="Y" false-value="N" :disabled="!canWrite" /></td>
                        <td class="px-1.5 py-1 text-center">
                            <button v-if="!r.system_code_idx || (canDelete && r.saved.is_use === 'Y')" type="button" class="p-1 rounded text-gray-400 hover:text-red-600 hover:bg-red-50 disabled:opacity-40"
                                :disabled="busy" title="삭제" @click="remove(r)"><TrashIcon class="w-4 h-4" /></button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <ModalFooter>
            <BaseButton variant="secondary" @click="$emit('close')">닫기</BaseButton>
            <BaseButton v-if="canWrite" variant="primary" :disabled="loading || busy" @click="save">저장</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { route } from 'ziggy-js';
import { TrashIcon } from '@heroicons/vue/24/outline';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { clearCommonCodeCache } from '@core/Composables/useCommonCode';
import { useToast, failMsg } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';

const props = defineProps({
    modalTitle: { type: String, default: '' },
    canWrite:   { type: Boolean, default: false },
    canDelete:  { type: Boolean, default: false },
    onChanged:  { type: Function, default: null },   // 저장 · 삭제한 뒤 ( 화면이 선택지 · 목록을 다시 읽는다 )
});
defineEmits(['close']);

const FIELDS = ['system_code_key', 'system_code_name', 'system_code_desc', 'sort_order', 'is_use'];
const { showFlash } = useToast();
const rows    = ref([]);
const loading = ref(false);
const busy    = ref(false);
let uid = 0;

const pick = (r) => Object.fromEntries(FIELDS.map(f => [f, r[f] ?? '']));
const toRow = (c) => ({ uid: ++uid, system_code_idx: c.system_code_idx ?? null, ...pick(c), saved: pick(c), errors: {} });
const changed = (r) => !r.system_code_idx || FIELDS.some(f => String(r[f]) !== String(r.saved[f]));

async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('quality.defect.types'));
        rows.value = (data.codes ?? []).map(toRow);
    } catch (e) {
        showFlash(failMsg(e), true);
    } finally {
        loading.value = false;
    }
}

function add() {
    const next = Math.max(0, ...rows.value.map(r => Number(r.sort_order) || 0)) + 1;
    rows.value.push(toRow({ is_use: 'Y', sort_order: next }));
}

function afterChange() {
    clearCommonCodeCache(['DEFECT_TYPE']);
    props.onChanged?.();
}

async function save() {
    if (busy.value) return;
    const list = rows.value.filter(changed);
    if (!list.length) return showFlash('변경된 내용이 없습니다', true);
    rows.value.forEach(r => { r.errors = {}; });
    busy.value = true;
    try {
        const { data } = await window.axios.post(route('quality.defect.typeSave'), {
            rows: list.map(r => ({ system_code_idx: r.system_code_idx, ...pick(r) })),
        });
        showFlash(`${data.saved ?? list.length}건이 저장되었습니다`);
        afterChange();
        await load();
    } catch (e) {
        const errors = e.response?.status === 422 ? e.response.data.errors ?? {} : null;
        if (!errors) return showFlash(failMsg(e), true);
        for (const [key, msg] of Object.entries(errors)) {
            const m = key.match(/^rows\.(\d+)\.(\w+)$/);
            if (m && list[m[1]]) list[m[1]].errors[m[2]] = msg[0];
        }
        showFlash(Object.values(errors)[0]?.[0] ?? '입력값을 확인하세요', true);
    } finally {
        busy.value = false;
    }
}

async function remove(r) {
    if (!r.system_code_idx) {   // 아직 저장하지 않은 줄
        rows.value = rows.value.filter(x => x !== r);
        return;
    }
    const cfm = await showAlert('불량유형 삭제', `「${r.saved.system_code_name}」 을(를) 삭제합니다.\n새로 고를 수 없게 되고, 지난 불량 기록에는 그대로 남습니다.`, 'warning', 'confirm');
    if (!cfm.isConfirmed) return;
    busy.value = true;
    try {
        await window.axios.post(route('quality.defect.typeDelete'), { system_code_idx: r.system_code_idx });
        r.is_use = r.saved.is_use = 'N';   // 다른 줄에 입력하던 내용이 남도록 다시 읽지 않는다
        showFlash('삭제( 미사용 )되었습니다');
        afterChange();
    } catch (e) {
        showFlash(failMsg(e), true);
    } finally {
        busy.value = false;
    }
}

onMounted(load);
</script>
