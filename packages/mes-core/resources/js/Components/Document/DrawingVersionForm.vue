<!-- 도면 버전 등록 · 수정 창 ( 11-27 · 도면 버전 관리 ) — DrawingManage 의 [+ 새 버전] · [수정]
     - 버전 번호 : 비우면 V1 · V2 … ( 서버가 매김 · 칸에 「비우면 V3」 ) · 직접 입력 가능 · 같은 품목 안에서 같은 번호는 막는다
     - 새 버전 : 파일을 여러 개 골라 두면 등록 뒤 올린다 ( AttachFiles deferred → flush ) — 올리지 못한 파일만 알린다
     - 수정 : 번호 · 비고만 ( 파일은 버전 칸에서 바로 더하고 지운다 )
     - 크기 ( 11-27 ) : 창 폭 800 ( 여는 쪽 width ) · 새 버전은 높이를 100 더 ( 최소 높이 · 단추 줄은 맨 아래 ) -->
<template>
    <div class="mt-3 text-sm flex flex-col" :class="version ? '' : 'min-h-[483px]'">
        <p v-if="errorMsg" class="mb-3 text-xs text-red-500 whitespace-pre-line">{{ errorMsg }}</p>
        <div class="grid grid-cols-3 gap-x-4 gap-y-3">
            <FormField label="품목" class="col-span-2">
                <p class="h-[30px] flex items-center text-gray-800">{{ item.item_code }} {{ item.item_name }}<span v-if="item.item_spec" class="ml-1 text-gray-400">· {{ item.item_spec }}</span></p>
            </FormField>
            <FormField label="버전 번호" :error="errors.version_no">
                <BaseInput v-model="form.version_no" class="w-full" maxlength="30" :placeholder="version ? version.version_no : `비우면 ${nextNo}`" />
            </FormField>
            <FormField label="비고 ( 변경 내용 )" class="col-span-3" :error="errors.remark">
                <BaseInput v-model="form.remark" class="w-full" maxlength="500" placeholder="예 : 구멍 위치 변경 · 공차 수정" />
            </FormField>
        </div>

        <div v-if="!version" class="mt-4">
            <p class="mb-1.5 text-[13px] font-medium text-gray-500">도면 파일 <span class="text-xs font-normal text-gray-400">여러 개 · 등록할 때 같이 올라갑니다</span></p>
            <AttachFiles ref="attachRef" deferred ref-type="drawing_version" :ref-id="null" category="DRAWING" />
        </div>

        <div class="flex-1"></div>
        <ModalFooter>
            <BaseButton size="sm" variant="secondary" @click="emit('close')">취소</BaseButton>
            <BaseButton size="sm" variant="primary" :disabled="saving" @click="save">{{ saving ? '저장 중…' : (version ? '저장' : '등록') }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import AttachFiles from '@core/Components/Common/AttachFiles.vue';
import { useFormErrors } from '@core/Composables/useFormErrors';
import { showAlert } from '@core/Utils/message';

const props = defineProps({
    item:    { type: Object,   required: true },    // { item_idx, item_code, item_name, item_spec }
    version: { type: Object,   default: null },     // 있으면 수정 { drawing_version_idx, version_no, remark }
    nextNo:  { type: String,   default: 'V1' },     // 자동 번호 미리보기
    onSaved: { type: Function, default: null },     // ( 버전 번호, 버전 IDX )
    saveRoute: { type: String, default: 'document.drawing.save' },   // 수주 화면에서 열면 order.sales.drawingSave ( 12-01 · 수주관리 권한 · 새로 등록만 )
});
const emit = defineEmits(['close']);

const saving = ref(false);
const attachRef = ref(null);
const { errors, errorMsg, clear, handle } = useFormErrors(['version_no', 'remark']);
const form = reactive({ version_no: props.version?.version_no ?? '', remark: props.version?.remark ?? '' });

async function save() {
    saving.value = true; clear();
    try {
        const { data } = await window.axios.post(route(props.saveRoute), {
            drawing_version_idx: props.version?.drawing_version_idx ?? null,
            item_idx:   props.item.item_idx,
            version_no: form.version_no.trim() || null,
            remark:     form.remark.trim() || null,
        });
        if (!props.version) {
            const failed = (await attachRef.value?.flush(data.drawing_version_idx)) ?? [];
            if (failed.length) await showAlert('파일 일부 실패', `${data.version_no} 은( 는 ) 등록했고, 아래 파일은 올리지 못했습니다. 버전 칸의 [파일 추가]로 다시 올리세요.\n${failed.join('\n')}`, 'warning');
        }
        props.onSaved?.(data.version_no, data.drawing_version_idx);
        emit('close');
    } catch (e) {
        handle(e, '저장하지 못했습니다.', '도면 버전 관리 쓰기 권한이 없습니다.');
    } finally {
        saving.value = false;
    }
}
</script>
