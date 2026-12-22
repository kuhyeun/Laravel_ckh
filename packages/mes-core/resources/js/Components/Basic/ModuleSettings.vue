<!-- 모듈 사용 ( 12-21 · 시스템 설정 「모듈」 탭 ) — 업체마다 쓰는 모듈만 켠다 ( 표 system_module · ModuleService )
     - 목록 = 최상위 메뉴의 모듈 코드 ( 메뉴관리에서 새로 만들면 바로 여기 · 켜짐 )
     - 끄면 그 모듈의 메뉴가 왼쪽 메뉴 · 권한에서 빠진다 ( 데이터는 그대로 — 다시 켜면 보인다 ) · 저장하면 바로 ( 빌드 · 재시작 없음 )
     - 기준정보 · 설정은 늘 사용 · 바꾸기는 시스템 계정만 ( 관리자는 보기만 )
     - 필요한 모듈이 꺼지면 경고 ( 막지 않음 — 저장 전에 한 번 더 묻는다 )
     - 전자결재( Approval )를 끌 때 결재 진행 중 건수를 경고 ( 12-21 — 끄면 결재 중이어도 업무를 막지 않고, 다시 켜면 이어서 결재 ) -->
<template>
    <div class="flex flex-col min-h-0 text-sm">
        <div class="flex items-center gap-3 pb-3 border-b shrink-0">
            <BaseButton variant="primary" :disabled="saving || !editable || !dirty.length" @click="save">
                저장<span v-if="dirty.length"> ( {{ dirty.length }} )</span>
            </BaseButton>
            <BaseButton v-if="dirty.length" variant="secondary" :disabled="saving" @click="reset">되돌리기</BaseButton>
            <span class="text-gray-500">사용 {{ onCount }} / {{ rows.length }}</span>
            <span v-if="!canEdit" class="text-xs text-gray-400">시스템 계정만 바꿀 수 있습니다</span>
            <span v-else class="text-xs text-gray-400">끈 모듈의 메뉴는 왼쪽 메뉴에서 빠지고 화면도 열리지 않습니다. 데이터는 지우지 않습니다.</span>
        </div>

        <div v-for="w in needWarnings" :key="w" class="mt-3 px-3 py-2 rounded border border-amber-200 bg-amber-50 text-amber-700 shrink-0">⚠ {{ w }}</div>

        <div class="flex-1 min-h-0 overflow-y-auto pt-4">
            <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중...</p>
            <div v-else class="border rounded overflow-x-auto max-w-5xl">
                <table class="line-table-cols w-full min-w-[720px] table-fixed">
                    <colgroup><col class="w-20"><col class="w-36"><col><col class="w-20"><col class="w-52"><col class="w-56"></colgroup>
                    <thead class="bg-gray-50 text-xs text-gray-500">
                        <tr>
                            <th class="px-3 py-2 text-center">사용</th><th class="px-3 py-2 text-left">모듈</th><th class="px-3 py-2 text-left">최상위 메뉴</th>
                            <th class="px-3 py-2 text-right">메뉴 수</th><th class="px-3 py-2 text-left">필요한 모듈</th><th class="px-3 py-2 text-left">마지막 변경</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="m in rows" :key="m.module_code" class="border-t" :class="[m.on ? '' : 'bg-gray-50 text-gray-400', editable && !m.always ? 'cursor-pointer hover:bg-blue-50/40' : '']"
                            @click="toggle(m)">
                            <td class="px-3 py-2 text-center">
                                <span v-if="m.always" class="text-xs text-gray-500">항상</span>
                                <input v-else type="checkbox" class="base-checkbox" :checked="m.on" :disabled="!editable" @click.stop @change="toggle(m)" />
                            </td>
                            <td class="px-3 py-2 font-mono text-xs">
                                {{ m.module_code }}
                                <span v-if="m.on !== m.is_use" class="ml-1 px-1 rounded bg-blue-50 text-blue-700 font-sans">{{ m.on ? '켬' : '끔' }}</span>
                            </td>
                            <td class="px-3 py-2 truncate" :class="m.on ? 'text-gray-800' : ''" :title="m.menu_name">{{ m.menu_name }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ m.menu_count }}</td>
                            <td class="px-3 py-2 text-xs">
                                <span v-for="n in m.needs" :key="n" class="mr-1 px-1 rounded" :class="isOn(n) ? 'bg-gray-100 text-gray-600' : 'bg-amber-50 text-amber-700'">{{ nameOf(n) }}</span>
                            </td>
                            <td class="px-3 py-2 text-xs text-gray-500">{{ m.updated_at ? `${m.updated_by ?? ''} · ${m.updated_at}` : '' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import { router } from '@inertiajs/vue3';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import { useToast } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';

const props = defineProps({
    canWrite: { type: Boolean, default: false },   // 이 화면 쓰기 권한 ( 저장은 거기에 더해 시스템 계정 )
});

const { showFlash } = useToast();
const rows    = ref([]);   // [{ module_code, menu_name, menu_count, always, is_use( 저장된 값 ), on( 화면 값 ), needs, updated_by, updated_at }]
const canEdit = ref(false);
const loading = ref(true);
const approvalPending = ref(0);   // 결재 진행 중 건수 ( 12-21 )
const saving  = ref(false);
const editable = computed(() => canEdit.value && props.canWrite);

const dirty   = computed(() => rows.value.filter(m => !m.always && m.on !== m.is_use));
const onCount = computed(() => rows.value.filter(m => m.on).length);
const byCode  = computed(() => Object.fromEntries(rows.value.map(m => [m.module_code, m])));
const isOn    = (code) => byCode.value[code]?.on ?? false;
const nameOf  = (code) => byCode.value[code] ? `${byCode.value[code].menu_name} ( ${code} )` : code;

// 켜진 모듈이 쓰는 모듈이 꺼져 있으면
const needWarnings = computed(() => rows.value.filter(m => m.on).flatMap(m => m.needs.filter(n => !isOn(n))
    .map(n => `${nameOf(m.module_code)} 는 ${nameOf(n)} 가 켜져 있어야 제대로 동작합니다.`)));

function fill(list) {
    rows.value = list.map(m => ({ ...m, on: m.is_use }));
}
async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('basic.config.modules'));
        canEdit.value = data.can_edit === true;
        approvalPending.value = data.approval_pending ?? 0;
        fill(data.modules ?? []);
    } catch (e) {
        showFlash('모듈 목록을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
function toggle(m) {
    if (!editable.value || m.always) return;
    m.on = !m.on;
}
function reset() {
    rows.value.forEach(m => { m.on = m.is_use; });
}
async function save() {
    const off = dirty.value.filter(m => !m.on).map(m => m.menu_name);
    const on  = dirty.value.filter(m => m.on).map(m => m.menu_name);
    const approvalOff = approvalPending.value > 0 && dirty.value.some(m => m.module_code === 'Approval' && !m.on)
        ? [`⚠ 결재 진행 중 ${approvalPending.value}건 — 끄면 결재 없이 진행되고, 다시 켜면 이어서 결재를 받아야 합니다.`] : [];
    const warn = [...needWarnings.value.map(w => `⚠ ${w}`), ...approvalOff];
    const text = [on.length ? `켬 : ${on.join(', ')}` : '', off.length ? `끔 : ${off.join(', ')}` : '', ...warn].filter(Boolean).join('\n');
    const r = await showAlert('모듈 사용 저장', `${text}\n\n저장하면 바로 왼쪽 메뉴에 반영됩니다.`, warn.length ? 'warning' : 'question', 'confirm');
    if (!r.isConfirmed) return;
    saving.value = true;
    try {
        const { data } = await window.axios.post(route('basic.config.modules.save'), { modules: Object.fromEntries(dirty.value.map(m => [m.module_code, m.on])) });
        fill(data.modules ?? []);
        showFlash(`모듈 ${data.changed}개를 바꿨습니다.`);
        router.reload({ only: ['userMenu', 'adminMenu', 'permissions'] });   // 왼쪽 메뉴 · 권한 바로 다시 받기 ( 메뉴관리와 같음 )
    } catch (e) {
        showFlash(e.response?.data?.message && e.response.status !== 500 ? e.response.data.message : '저장하지 못했습니다.', true);
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>
