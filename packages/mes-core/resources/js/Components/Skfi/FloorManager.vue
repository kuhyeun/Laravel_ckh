<template>
    <div class="fm">
        <select aria-label="공장 배치도 선택" :value="current.id" :disabled="busy" @change="selectFloor">
            <option v-for="item in floors" :key="item.id" :value="item.id">{{ item.name }}</option>
        </select>
        <template v-if="editable">
            <button type="button" :disabled="busy" class="fm-add" @click="open('create')"><PlusIcon />배치도 추가</button>
            <button type="button" :disabled="busy" title="배치도 이름 변경" aria-label="배치도 이름 변경" @click="open('rename')"><PencilSquareIcon /></button>
            <button v-if="deletable" type="button" :disabled="busy" title="배치도 삭제" aria-label="배치도 삭제" @click="open('delete')"><TrashIcon /></button>
        </template>
        <button v-if="current.id !== 'default' && writable" type="button" :disabled="busy" @click="open('machines')">
            설비 선택 {{ pins.length }} / {{ machines.length }}대
        </button>
        <strong v-else>{{ current.id === 'default' ? 'PLC 연결' : '배치 설비' }} {{ current.id === 'default' ? machines.length : pins.length }}대</strong>
        <dialog ref="dialog" class="fm-dialog" aria-labelledby="fm-heading" @keydown.stop @cancel="busy && $event.preventDefault()">
            <form @submit.prevent="submit">
                <h3 id="fm-heading">{{ titles[action] }}</h3>
                <template v-if="action === 'machines'">
                    <p>선택한 설비만 이 배치도에 표시됩니다. 적용한 뒤 배치 저장을 눌러 주세요.</p>
                    <div class="fm-options">
                        <strong>{{ checked.length }} / {{ machines.length }}대</strong>
                        <button type="button" @click="checked = machines.map(m => m.machine_id)">전체 선택</button>
                        <button type="button" @click="checked = []">전체 해제</button>
                    </div>
                    <div class="fm-list">
                        <label v-for="machine in machines" :key="machine.machine_id">
                            <input type="checkbox" :value="machine.machine_id" v-model="checked" />
                            {{ machine.name }}
                        </label>
                        <p v-if="!machines.length">SKFI와 PLC 코드가 일치하는 설비가 없습니다.</p>
                    </div>
                </template>
                <p v-else-if="action === 'delete'"><b>{{ current.name }}</b> 배치도를 삭제할까요? 저장한 도면과 설비 위치를 복구할 수 없습니다. 설비와 보관함 모델은 유지됩니다.</p>
                <template v-else>
                    <label>배치도 이름
                        <input ref="input" v-model="name" type="text" maxlength="40" required placeholder="예: 제2공장 가공동" />
                    </label>
                    <p v-if="action === 'create'">빈 배치도를 추가합니다. 설비 선택에서 배치할 설비를 지정하세요.</p>
                </template>
                <p v-if="message" class="fm-error" role="alert">{{ message }}</p>
                <footer>
                    <button type="button" :disabled="busy" @click="dialog.close()">취소</button>
                    <button type="submit" :disabled="busy" :class="action === 'delete' ? 'fm-danger' : 'fm-primary'">{{ submitText[action] }}</button>
                </footer>
            </form>
        </dialog>
    </div>
</template>

<script setup>
import { computed, nextTick, ref } from 'vue';
import { PencilSquareIcon, PlusIcon, TrashIcon } from '@heroicons/vue/24/outline';

const props = defineProps({
    floors: Array, floorId: String, machines: Array, pins: Array, editable: Boolean,
    writable: Boolean, deletable: Boolean, busy: Boolean, apply: Function,
});
const emit = defineEmits(['switch']);
const current = computed(() => props.floors.find(item => item.id === props.floorId));
const titles = { create: '배치도 추가', rename: '배치도 이름 변경', delete: '배치도 삭제', machines: '배치할 설비 선택' };
const submitText = { create: '추가', rename: '변경', delete: '삭제', machines: '적용' };
const dialog = ref(null);
const input = ref(null);
const action = ref('');
const checked = ref([]);
const name = ref('');
const message = ref('');

function selectFloor(event) {
    const id = event.target.value;
    event.target.value = props.floorId;
    emit('switch', id);
}

async function open(kind) {
    action.value = kind;
    name.value = kind === 'rename' ? current.value.name : '';
    checked.value = [...props.pins];
    message.value = '';
    await nextTick();
    dialog.value.showModal();
    input.value?.select();
}

async function submit() {
    if (props.busy) return;
    const value = name.value.trim();
    if (['create', 'rename'].includes(action.value)) {
        if (!value) return message.value = '배치도 이름을 입력하세요.';
        if (props.floors.some(f => f.name.toLowerCase() === value.toLowerCase()
            && (action.value === 'create' || f.id !== props.floorId))) return message.value = '이미 사용 중인 이름입니다.';
    }
    try {
        if (await props.apply(action.value, value, checked.value)) dialog.value?.close();
    } catch (e) {
        message.value = e.message;
    }
}
</script>

<style scoped>
.fm, .fm button, .fm-options, footer { display: flex; align-items: center; gap: 6px; }
.fm { flex-wrap: wrap; min-width: 0; font-size: 13px; }
.fm select, .fm button, .fm-dialog input[type=text] {
    color: #304969; background: white; border: 1px solid #cbd9ea; border-radius: 7px; padding: 6px 9px;
    font-weight: 600; font-size: 13px; min-height: 32px;
}
.fm select { width: clamp(140px, 13vw, 235px); text-overflow: ellipsis; }
.fm button { cursor: pointer; }
.fm button:disabled { opacity: .55; cursor: wait; }
.fm button:hover { border-color: #4480d8; }
.fm svg { width: 16px; height: 16px; }
.fm .fm-add { color: #1b59b6; background: #eff6ff; border-color: #bad4f6; }
.fm-dialog { margin: auto; width: min(400px, 94vw); max-height: 90vh; padding: 22px; border: 0; border-radius: 14px; color: #1e3655; background: white; box-shadow: 0 18px 56px #0c264744; }
.fm-dialog::backdrop { background: #0d213d66; }
.fm-dialog h3 { font-size: 17px; font-weight: 700; margin-bottom: 14px; }
.fm-dialog input[type=text] { width: 100%; margin-top: 6px; height: 38px; }
.fm-dialog p { margin: 8px 0; color: #526681; line-height: 1.6; overflow-wrap: anywhere; }
.fm-dialog footer { margin-top: 20px; justify-content: flex-end; }
.fm-dialog footer button { padding: 8px 18px; }
.fm .fm-error { color: #ac2832; }
.fm .fm-primary, .fm .fm-danger { background: #195cc0; color: white; border: none; }
.fm .fm-danger { background: #bd2b37; }
.fm-options { margin: 12px 0 6px; }
.fm-options strong { margin-right: auto; }
.fm-list { max-height: 42vh; overflow: auto; border: 1px solid #dbe3ee; border-radius: 8px; }
.fm-list label { display: flex; align-items: center; gap: 10px; padding: 10px 12px; overflow-wrap: anywhere; cursor: pointer; }
.fm-list label:hover, .fm-list label:has(:checked) { background: #eff6ff; }
.fm-list input { accent-color: #195cc0; }
</style>
