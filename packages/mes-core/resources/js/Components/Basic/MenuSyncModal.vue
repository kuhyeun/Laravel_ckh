<!-- menus.php 반영 ( 12-18 · 메뉴관리 — 개발 PC 전용 )
     - 지금 연결된 DB 의 메뉴 ↔ menus.php ( 새 설치 · 업데이트용 사본 ) 차이 : 추가 · 변경 · 삭제
     - 줄을 누르면 이번 반영에서 뺀다 ( 다시 누르면 넣기 ) — 시험 삼아 만든 메뉴 등
     - [반영] : menus.php 를 다시 쓴다 ( 주석 · 칸 순서 유지 ) · 지운 메뉴는 menus_retired.php → 설치된 곳은 업데이트 때 미사용
     - 반영한 뒤 커밋해야 업체 설치 파일에 들어간다 -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <p v-if="loading" class="py-10 text-center text-gray-400">비교하는 중...</p>
        <p v-else-if="loadError" class="py-10 text-center text-red-500">{{ loadError }}</p>

        <template v-else>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2 rounded border border-gray-200 bg-gray-50/70 text-xs text-gray-600">
                <span>비교 DB <b class="text-gray-800">{{ db }}</b></span>
                <span>파일 <span class="font-mono text-gray-800">{{ file }}</span></span>
                <span class="ml-auto flex items-center gap-1.5">
                    <span v-for="k in KINDS" :key="k.value" class="px-1.5 rounded font-semibold" :class="k.badge">{{ k.label }} {{ countOf(k.value) }}</span>
                </span>
            </div>

            <p v-if="!items.length" class="py-10 text-center text-gray-500">menus.php 가 메뉴관리와 같습니다. 반영할 것이 없습니다.</p>

            <template v-else>
                <!-- 삭제 = DB 에 없는 메뉴 — 시연 DB 처럼 다른 DB 에 붙어 있으면 「지운 것」이 아니라 「아직 없는 것」일 수 있다 -->
                <p v-if="countOf('remove')" class="mt-2 px-3 py-1.5 rounded bg-red-50 text-xs text-red-700">
                    삭제 {{ countOf('remove') }}건은 <b>{{ db }}</b> 에 없는 메뉴입니다. 메뉴관리에서 지운 것이 맞는지 확인하세요. ( 개발 DB 가 아니면 반영하지 마세요 — 업데이트 때 업체 메뉴가 미사용이 됩니다 )
                </p>
                <p class="mt-2 mb-1 text-xs text-gray-400">줄을 누르면 이번 반영에서 뺍니다. ( 다시 누르면 넣기 ) · 삭제는 이미 설치된 곳에서 업데이트 때 미사용이 됩니다.</p>
                <div class="border rounded overflow-auto max-h-[55vh]">
                    <table class="line-table-cols w-full text-xs">
                        <thead class="sticky top-0 bg-gray-50 text-gray-500">
                            <tr>
                                <th class="w-14 px-2 py-1.5 font-medium">구분</th>
                                <th class="w-16 px-2 py-1.5 font-medium text-left">코드</th>
                                <th class="w-48 px-2 py-1.5 font-medium text-left">메뉴</th>
                                <th class="px-2 py-1.5 font-medium text-left">내용</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="it in items" :key="it.key" class="border-t cursor-pointer select-none"
                                :class="skipped.has(it.key) ? 'bg-gray-50 text-gray-400' : 'hover:bg-blue-50'" @click="toggle(it.key)">
                                <td class="px-2 py-1.5 text-center">
                                    <span v-if="skipped.has(it.key)" class="px-1.5 rounded bg-gray-200 text-gray-500">뺌</span>
                                    <span v-else class="px-1.5 rounded font-semibold" :class="kindOf(it.kind).badge">{{ kindOf(it.kind).label }}</span>
                                </td>
                                <td class="px-2 py-1.5 font-mono tabular-nums" :class="{ 'line-through': skipped.has(it.key) }">{{ it.code }}</td>
                                <td class="px-2 py-1.5" :class="{ 'line-through': skipped.has(it.key) }">
                                    <span class="font-medium" :class="skipped.has(it.key) ? '' : 'text-gray-800'">{{ it.name }}</span>
                                    <span v-if="it.parent" class="ml-1 text-gray-400">( {{ it.parent_name || it.parent }} 아래 )</span>
                                </td>
                                <td class="px-2 py-1.5">
                                    <template v-if="it.kind === 'change'">
                                        <span v-for="(f, i) in it.fields" :key="i" class="mr-3 whitespace-nowrap">
                                            <span class="mr-1 text-gray-500">{{ f.field }}</span>
                                            <template v-if="f.before"><span class="text-gray-400 line-through">{{ f.before }}</span><span class="mx-1 text-gray-400">→</span></template>
                                            <b :class="skipped.has(it.key) ? '' : 'text-gray-800'">{{ f.after }}</b>
                                        </span>
                                    </template>
                                    <span v-else class="text-gray-500">{{ it.detail || '( 화면 없음 )' }}</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs text-gray-400">반영한 뒤 커밋해야 새 설치 · 업데이트 파일에 들어갑니다.</p>
            </template>
        </template>

        <ModalFooter>
            <BaseButton size="sm" variant="secondary" @click="$emit('close')">닫기</BaseButton>
            <BaseButton size="sm" variant="primary" :disabled="saving || loading || !applyCount" @click="apply">
                {{ saving ? '반영 중…' : `반영 ( ${applyCount}건 )` }}
            </BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { useToast } from '@core/Composables/useToast';

const props = defineProps({
    onDone: { type: Function, default: null },   // 반영한 뒤 ( 결과 건수 )
});
const emit = defineEmits(['close']);
const { showFlash } = useToast();

const KINDS = [
    { value: 'add',    label: '추가', badge: 'bg-blue-100 text-blue-700' },
    { value: 'change', label: '변경', badge: 'bg-amber-100 text-amber-700' },
    { value: 'remove', label: '삭제', badge: 'bg-red-100 text-red-700' },
];
const kindOf = (v) => KINDS.find(k => k.value === v) ?? KINDS[1];

const loading   = ref(true);
const loadError = ref('');
const saving    = ref(false);
const items     = ref([]);
const db        = ref('');
const file      = ref('');
const skipped   = reactive(new Set());

const countOf    = (kind) => items.value.filter(it => it.kind === kind).length;
const applyCount = computed(() => items.value.filter(it => !skipped.has(it.key)).length);

function toggle(key) {
    if (skipped.has(key)) skipped.delete(key); else skipped.add(key);
}

async function load() {
    loading.value = true;
    loadError.value = '';
    try {
        const { data } = await window.axios.get(route('menu.sync.diff'));
        items.value = data.items ?? [];
        db.value    = data.db ?? '';
        file.value  = data.file ?? '';
        skipped.clear();
    } catch (e) {
        loadError.value = e.response?.data?.message || '비교하지 못했습니다.';
    } finally {
        loading.value = false;
    }
}

async function apply() {
    saving.value = true;
    try {
        const { data } = await window.axios.post(route('menu.sync.apply'), { skip: [...skipped] });
        showFlash(`menus.php 에 반영했습니다. ( 추가 ${data.added} · 변경 ${data.changed} · 삭제 ${data.removed} )`);
        props.onDone?.(data);
        emit('close');
    } catch (e) {
        showFlash(e.response?.data?.message || '반영하지 못했습니다.', true);
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>
