<!-- 수주 품목 도면 고르기 ( 12-01 · 수주 등록 창의 품목 줄 [도면] ) — 모달 본체
     - 그 품목의 도면 버전 ( 도면 버전 관리와 같은 데이터 · 최신순 ) — 버전을 펼치면 파일( 보기 · 받기 )
     - [이 버전으로 지정] → onPick( { drawing_version_idx, version_no, file_count } ) 후 닫힘 ( 수주 저장 때 반영 )
     - [+ 새 버전] ( 쓰기 권한 ) : DrawingVersionForm 을 위에 열어 등록 → 그 버전을 바로 지정 ( 수주관리 권한 · 고치기 · 지우기는 도면 버전 관리에서 )
     - 지정하지 않으면 수주 저장 때 그 품목의 최신 버전이 들어간다 -->
<template>
    <div class="mt-3 text-sm">
        <div class="flex items-center gap-2 mb-2">
            <p class="text-gray-800">{{ itemLabel(item) }}<span v-if="item.item_spec" class="ml-1 text-gray-400">· {{ item.item_spec }}</span></p>
            <div class="flex-1"></div>
            <BaseButton v-if="canWrite" size="sm" variant="primary" @click="openNew">+ 새 버전</BaseButton>
        </div>

        <div class="border rounded overflow-auto max-h-[60vh]">
            <p v-if="loading" class="px-3 py-6 text-center text-gray-400">불러오는 중…</p>
            <p v-else-if="!versions.length" class="px-3 py-6 text-center text-gray-400">등록된 도면이 없습니다.<template v-if="canWrite"> [+ 새 버전]으로 고객 도면을 올리세요.</template></p>
            <div v-for="v in versions" :key="v.drawing_version_idx" class="border-b last:border-b-0">
                <div class="px-3 py-2 flex items-center gap-3" :class="v.drawing_version_idx === selectedIdx ? 'bg-blue-50' : ''">
                    <span class="font-semibold w-16">{{ v.version_no }}</span>
                    <span v-if="v.is_latest" class="px-1.5 rounded text-[11px] bg-green-50 text-green-700">최신</span>
                    <span v-if="v.drawing_version_idx === selectedIdx" class="px-1.5 rounded text-[11px] bg-blue-100 text-blue-700">지정됨</span>
                    <span class="min-w-0 flex-1 truncate text-gray-600" :title="v.remark">{{ v.remark }}</span>
                    <span class="text-xs text-gray-400 whitespace-nowrap">{{ v.created_at }} · {{ v.created_by }}</span>
                    <button type="button" class="text-xs text-blue-700 hover:underline whitespace-nowrap" @click="open[v.drawing_version_idx] = !open[v.drawing_version_idx]">
                        파일 {{ v.file_count }} {{ open[v.drawing_version_idx] ? '▾' : '▸' }}
                    </button>
                    <BaseButton v-if="canPick && v.drawing_version_idx !== selectedIdx" size="sm" variant="secondary" @click="pick(v)">이 버전으로 지정</BaseButton>
                </div>
                <div v-if="open[v.drawing_version_idx]" class="px-3 pb-3">
                    <AttachFiles ref-type="drawing_version" :ref-id="v.drawing_version_idx" category="DRAWING" readonly />
                </div>
            </div>
        </div>
        <p class="mt-1 text-xs text-gray-400">지정하지 않으면 수주를 저장할 때 그 품목의 최신 버전이 들어갑니다. 버전 고치기 · 지우기는 DATA 관리 > 도면 버전 관리에서 합니다.</p>

        <ModalFooter>
            <BaseButton size="sm" variant="secondary" @click="$emit('close')">닫기</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import AttachFiles from '@core/Components/Common/AttachFiles.vue';
import DrawingVersionForm from '@core/Components/Document/DrawingVersionForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { toastErrors } from '@core/Composables/useFormErrors';
import { itemLabel } from '@core/Utils/format';

const props = defineProps({
    item:       { type: Object,   required: true },   // { item_idx, item_code, item_name, item_spec }
    selectedIdx: { type: Number,  default: null },    // 지금 지정된 버전
    canWrite:   { type: Boolean,  default: false },   // 새 버전 등록 ( 수주관리 쓰기 )
    canPick:    { type: Boolean,  default: false },   // 지정 ( 수주를 고칠 수 있을 때 )
    onPick:     { type: Function, default: null },
});
const emit = defineEmits(['close']);
const modalStore = useModalStore();

const versions = ref([]);
const nextNo   = ref('V1');
const loading  = ref(true);
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const open     = reactive({});

async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('order.sales.drawings', props.item.item_idx));
        versions.value = data.versions ?? [];
        nextNo.value = data.next_no ?? 'V1';
    } catch (e) {
        errorMsg.value = e.response?.status === 404 ? '도면을 관리하는 품목( 제품 )이 아닙니다.' : '도면을 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
}

function pick(v) {
    props.onPick?.({ drawing_version_idx: v.drawing_version_idx, version_no: v.version_no, file_count: v.file_count, is_latest: v.is_latest, latest_no: versions.value[0]?.version_no ?? null });
    emit('close');
}

function openNew() {
    modalStore.open(DrawingVersionForm, {
        item: props.item, nextNo: nextNo.value, saveRoute: 'order.sales.drawingSave',
        onSaved: async (no, idx) => {
            await load();
            const v = versions.value.find(x => x.drawing_version_idx === idx);
            if (v && props.canPick) pick(v);
        },
        modalTitle: `도면 새 버전 [ ${itemLabel(props.item)} ]`,
    }, { width: 800, closeOnClickOutside: false });
}

onMounted(load);
</script>
