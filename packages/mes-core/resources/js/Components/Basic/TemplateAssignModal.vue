<!-- 권한 템플릿 일괄 지정 ( 사용자권한관리 · 11-13 )
     - 사용자 탭 : 고른 사용자들( lockUsers ) → 템플릿을 고른다
     - 템플릿 탭 : 그 템플릿( lockTemplate ) → 붙일 사용자를 고른다 ( 찾기 · 전체 고르기 )
     - 개인 지정( 예외 )은 기본으로 초기화 — [개인 지정 유지]를 켜면 남긴다 ( 새 템플릿 값과 같아진 것은 서버가 지운다 )
     - 지정 후 onDone()
     - 표 = PickTable ( 12-11 ) · 고르기 = 줄 누르기 → 오른쪽 선택 목록 ( 12-11 · PickedList · 템플릿 탭 )
       사용자 탭( lockUsers )은 오른쪽 목록 없이 고른 사람만 잠긴 체크로 보여 준다 ( 누르기 없음 ) -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <div class="flex items-center gap-2 mb-3">
            <span class="text-[13px] text-black font-medium w-16 shrink-0">템플릿</span>
            <span v-if="lockTemplate" class="font-semibold text-gray-800">{{ templateName }}</span>
            <BaseSelect v-else v-model="templateSel" :options="templateOptions" class="flex-1" size="md" />
        </div>

        <div class="flex items-center gap-2 mb-1.5">
            <span class="text-[13px] text-black font-medium w-16 shrink-0">사용자</span>
            <template v-if="!lockUsers">
                <KeywordField v-model="q" v-model:field="qField" :fields="USER_FIELDS" class="flex-1" input-class="flex-1 min-w-0" />
            </template>
            <span class="text-xs text-gray-400 whitespace-nowrap">{{ checkedIds.length }}명 선택</span>
        </div>
        <!-- 사용자 탭( lockUsers ) = 고른 사람 고정 — 잠긴 체크로 보기만 · 누르기 없음 -->
        <div v-if="lockUsers" class="border rounded overflow-auto max-h-[46vh]">
            <PickTable :selected="checkedIds" :columns="COLUMNS" :rows="shown" row-key="account_idx" selectable
                :clickable="false" :can-select="() => false" show-locked empty-text="고른 사용자가 없습니다.">
                <template #cell-user="{ row: u }">{{ u.user_name || u.user_id }} <span class="text-gray-400">{{ u.user_id }}</span></template>
                <template #cell-override="{ row: u }"><span v-if="u.override_count > 0" class="shrink-0 whitespace-nowrap px-1 rounded bg-amber-50 text-amber-600">{{ u.override_count }}</span></template>
            </PickTable>
        </div>
        <!-- 템플릿 탭 = 줄 누르기 → 오른쪽 선택 목록 ( 12-11 ) -->
        <div v-else class="flex gap-3 min-h-0">
            <div class="flex-1 min-w-0 border rounded h-[46vh] overflow-auto">
                <PickTable :columns="COLUMNS" :rows="shown" row-key="account_idx" :picked="checkedIds" empty-text="붙일 수 있는 사용자가 없습니다." @row-click="pick" @unpick="unpick">
                    <template #cell-user="{ row: u }">{{ u.user_name || u.user_id }} <span class="text-gray-400">{{ u.user_id }}</span></template>
                    <template #cell-override="{ row: u }"><span v-if="u.override_count > 0" class="shrink-0 whitespace-nowrap px-1 rounded bg-amber-50 text-amber-600">{{ u.override_count }}</span></template>
                </PickTable>
            </div>
            <PickedList class="w-72 shrink-0 h-[46vh]" :items="pickedUsers" item-key="account_idx" heading="지정할 사용자"
                :title="u => u.user_name || u.user_id" :sub="u => [u.user_id, u.dept_name, u.override_count > 0 ? `개인 지정 ${u.override_count}` : ''].filter(Boolean).join(' · ')"
                @remove="unpick" @clear="checkedIds = []" />
        </div>

        <label class="flex items-start gap-2 mt-3 cursor-pointer">
            <input v-model="keep" type="checkbox" class="base-checkbox mt-0.5" />
            <span>
                <span class="text-gray-700">개인 지정( 예외 ) 유지</span>
                <span class="block text-xs text-gray-400">끄면( 기본 ) 고른 사용자의 개인 지정을 지우고 템플릿 그대로 씁니다. 지금 개인 지정이 있는 사용자 : {{ overrideUsers }}명</span>
            </span>
        </label>

        <div class="modal-foot flex items-center justify-end gap-2 mt-3 pt-4 border-t">
            <BaseButton size="sm" variant="secondary" @click="emit('close')">취소</BaseButton>
            <BaseButton size="sm" variant="primary" :disabled="saving || !checkedIds.length" @click="submit">{{ checkedIds.length }}명에게 지정</BaseButton>
        </div>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue';
import { route } from 'ziggy-js';
import KeywordField from '@core/Components/Common/KeywordField.vue';
import PickTable from '@core/Components/Common/PickTable.vue';
import PickedList from '@core/Components/Common/PickedList.vue';
import { matchKeyword } from '@core/Utils/keyword';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    users:        { type: Array,   default: () => [] },   // 보여 줄 사용자 ( 사용자 탭 = 고른 사람 · 템플릿 탭 = 붙일 수 있는 사람 )
    checked:      { type: Array,   default: () => [] },   // 처음에 고른 account_idx
    lockUsers:    { type: Boolean, default: false },
    templates:    { type: Array,   default: () => [] },
    templateIdx:  { type: [Number, String], default: '' },
    lockTemplate: { type: Boolean, default: false },
    onDone:       { type: Function, default: null },
});
const emit = defineEmits(['close']);

const templateSel = ref(props.templateIdx ? String(props.templateIdx) : '');
const templateOptions = computed(() => [{ value: '', label: '템플릿 없음' }, ...props.templates.map(t => ({ value: String(t.template_idx), label: t.template_name }))]);
const templateName = computed(() => templateOptions.value.find(o => o.value === templateSel.value)?.label ?? '');

const q = ref('');
const qField = ref('');   // 검색 조건 ( 12-02 · KeywordField )
const USER_FIELDS = [{ value: 'user_name', label: '이름' }, { value: 'user_id', label: '아이디' }, { value: 'dept_name', label: '부서' }, { value: 'template_name', label: '지금 템플릿' }];
const USER_PICK = { user_name: u => u.user_name, user_id: u => u.user_id, dept_name: u => u.dept_name, template_name: u => u.template_name };
const shown = computed(() => props.users.filter(u => matchKeyword(u, q.value, qField.value, USER_PICK)));

// 표 칸 ( PickTable )
const COLUMNS = [
    { key: 'user',          label: '사용자' },
    { key: 'dept_name',     label: '부서',        width: 'w-24', align: 'center', cellClass: 'text-gray-500' },
    { key: 'template_name', label: '지금 템플릿', width: 'w-40', format: u => u.template_name || '없음', cellClass: u => u.template_name ? 'text-gray-700' : 'text-gray-400' },
    { key: 'override',      label: '개인',        width: 'w-14', align: 'center' },
];

const checkedIds = ref([...new Set(props.checked)]);   // account_idx 배열
// 오른쪽 목록 = 담은 순서대로 ( 검색으로 왼쪽에서 사라져도 남는다 )
const pickedUsers = computed(() => checkedIds.value.map(id => props.users.find(u => u.account_idx === id)).filter(Boolean));
function pick(u) {
    if (!props.lockUsers && !checkedIds.value.includes(u.account_idx)) checkedIds.value = [...checkedIds.value, u.account_idx];
}
const unpick = (u) => { checkedIds.value = checkedIds.value.filter(id => id !== u.account_idx); };
const overrideUsers = computed(() => props.users.filter(u => checkedIds.value.includes(u.account_idx) && u.override_count > 0).length);

const keep     = ref(false);
const saving   = ref(false);
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
async function submit() {
    if (saving.value || !checkedIds.value.length) return;
    saving.value = true;
    errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('basic.memauth.template.assign'), {
            account_idxs: [...checkedIds.value],
            permission_template_idx: templateSel.value === '' ? null : Number(templateSel.value),
            keep_overrides: keep.value,
        });
        props.onDone?.({ count: data.count ?? checkedIds.value.length, templateName: templateName.value });
        emit('close');
    } catch (e) {
        errorMsg.value = e.response?.status === 403 ? '저장 권한이 없습니다.' : '템플릿을 지정하지 못했습니다.';
    } finally {
        saving.value = false;
    }
}
</script>
