<!-- 그리드 열 설정 창 ( DataGrid setting-key — 오른쪽 클릭 "열 설정…" · GridSettingButton )
     - 열마다 표시 · 이름 · 너비( px · 화면 기본 너비가 처음 값 · 자동 너비 열은 빈칸 · 비우면 화면 기본 ) · 순서 ( ↑↓ 또는 끌어 옮기기 ) — 사용자 자신의 설정 ( 사용자 × 화면 × 그리드 )
       너비는 그리드에서 열 경계를 끌어도 저장된다 ( 같은 값 )
     - 숨긴 열도 엑셀에는 나간다 ( 엑셀에서 숨김 처리 — 필요하면 펼쳐 본다 )
     - 꼭 있어야 하는 열( lockHide )은 숨길 수 없다 / [기본값으로] = 내 설정을 지우고 화면 기본 구성으로 -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <p class="text-xs text-gray-500 mb-2 shrink-0">체크를 끄면 화면에서 숨깁니다 ( 엑셀에는 숨긴 열로 나갑니다 ). 이름 · 너비를 비우면 원래 값으로 돌아갑니다.</p>
        <div class="flex-1 min-h-0 overflow-y-auto overflow-x-auto border border-gray-200 rounded">
            <table class="w-full min-w-[504px] table-fixed text-sm">
                <colgroup>
                    <col class="w-10">
                    <col>
                    <col class="w-32">
                    <col class="w-24">
                    <col class="w-20">
                </colgroup>
                <thead class="bg-gray-50 text-xs text-gray-500 sticky top-0">
                    <tr>
                        <th class="px-2 py-1.5">표시</th>
                        <th class="px-2 py-1.5 text-left">이름</th>
                        <th class="px-2 py-1.5 text-left">원래 이름</th>
                        <th class="px-2 py-1.5">너비( px )</th>
                        <th class="px-2 py-1.5">순서</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(c, i) in list" :key="c.name" class="border-t border-gray-100" :class="[dragIdx === i ? 'opacity-40' : '', overIdx === i && dragIdx !== i ? 'bg-blue-50' : '']"
                        draggable="true" @dragstart="dragIdx = i" @dragover.prevent="overIdx = i" @dragleave="overIdx = null" @drop="drop(i)" @dragend="dragIdx = overIdx = null">
                        <td class="px-2 py-1 text-center">
                            <input type="checkbox" class="row-check accent-blue-600" :checked="!c.hidden" :disabled="c.lockHide" :title="c.lockHide ? '꼭 있어야 하는 열입니다' : ''" @change="c.hidden = !$event.target.checked" />
                        </td>
                        <td class="px-2 py-1"><BaseInput v-model="c.header" size="md" class="w-full" :placeholder="c.origHeader" maxlength="50" /></td>
                        <td class="px-2 py-1 text-xs text-gray-400 truncate" :title="c.origHeader">{{ c.origHeader }}</td>
                        <td class="px-2 py-1">
                            <BaseInput v-model="c.width" type="number" min="20" size="md" class="w-full text-right" :placeholder="c.origWidth ? String(c.origWidth) : '자동'" :title="c.origWidth ? '' : '남는 폭을 채우는 열 — 넣은 값은 최소 너비가 됩니다'" :class="widthBad(c) ? 'border-red-400' : ''" />
                        </td>
                        <td class="px-2 py-1 text-center whitespace-nowrap">
                            <span class="cursor-grab text-gray-300 mr-1" title="끌어서 옮기기">⠿</span>
                            <button type="button" class="px-1 text-gray-500 hover:text-blue-700 disabled:opacity-30" :disabled="i === 0" @click="move(i, -1)">↑</button>
                            <button type="button" class="px-1 text-gray-500 hover:text-blue-700 disabled:opacity-30" :disabled="i === list.length - 1" @click="move(i, 1)">↓</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="flex items-center gap-2 mt-4 pt-4 border-t shrink-0">
            <BaseButton size="sm" variant="secondary" :disabled="busy" @click="reset">기본값으로</BaseButton>
            <span class="text-xs text-gray-400">보이는 열 {{ list.filter(c => !c.hidden).length }} / {{ list.length }}</span>
            <div class="flex-1"></div>
            <BaseButton size="sm" variant="secondary" @click="$emit('close')">취소</BaseButton>
            <BaseButton size="sm" variant="primary" :disabled="busy || !list.some(c => !c.hidden)" @click="apply">{{ busy ? '저장 중…' : '저장' }}</BaseButton>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive } from 'vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    columns: { type: Array,    required: true },   // 설정 대상 열 ( 현재 순서 ) — { name, header, _origHeader, _origWidth, _userHidden, lockHide, _savedWidth }
    onApply: { type: Function, required: true },   // ( [{ name, header, hidden, width }] ) → Promise
    onReset: { type: Function, required: true },   // () → Promise
});
const emit = defineEmits(['close']);

const list = reactive(props.columns.map(c => ({
    name:       c.name,
    origHeader: c._origHeader ?? c.header,
    header:     c.header !== (c._origHeader ?? c.header) ? c.header : '',
    hidden:     !!c._userHidden,
    lockHide:   !!c.lockHide,
    origWidth:  c._origWidth ?? null,
    width:      c._savedWidth ?? c._origWidth ?? '',   // 화면 기본 너비도 값으로 ( ↑↓ 로 1px 씩 ) · 자동 너비만 비움
})));
// 너비 : 비우면 화면 기본 · 넣으면 20 ~ 2000 정수 ( 서버 검증과 같다 )
const WIDTH_MIN = 20, WIDTH_MAX = 2000;
const widthOf  = (c) => String(c.width ?? '').trim() === '' ? null : Number(c.width);
const widthBad = (c) => { const w = widthOf(c); return w !== null && !(Number.isInteger(w) && w >= WIDTH_MIN && w <= WIDTH_MAX); };
const busy     = ref(false);
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const dragIdx  = ref(null);
const overIdx  = ref(null);

function move(i, d) {
    const [c] = list.splice(i, 1);
    list.splice(i + d, 0, c);
}
function drop(i) {
    if (dragIdx.value === null || dragIdx.value === i) return;
    const [c] = list.splice(dragIdx.value, 1);
    list.splice(i, 0, c);
    dragIdx.value = overIdx.value = null;
}

async function run(fn) {
    busy.value = true;
    errorMsg.value = '';
    try {
        await fn();
        emit('close');
    } catch (e) {
        errorMsg.value = '저장하지 못했습니다.';
    } finally {
        busy.value = false;
    }
}
function apply() {
    if (list.some(widthBad)) {
        errorMsg.value = `너비는 ${WIDTH_MIN} ~ ${WIDTH_MAX} 사이 정수로 넣거나 비워 두세요.`;
        return;
    }
    // 화면 기본 너비와 같으면 저장하지 않는다 ( 나중에 화면 코드 너비가 바뀌면 따라가게 )
    const savedWidth = (c) => { const w = widthOf(c); return w === c.origWidth ? null : w; };
    run(() => props.onApply(list.map(c => ({ name: c.name, header: c.header.trim() || null, hidden: c.hidden && !c.lockHide, width: savedWidth(c) }))));
}
const reset = () => run(() => props.onReset());
</script>
