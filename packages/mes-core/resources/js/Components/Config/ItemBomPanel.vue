<!-- 품목 상세 [BOM] · [사용처] 탭 본체 ( 12-22 · 조회만 ) — 서버 config.item.bom
     - 제품 : 활성 BOM 을 하위까지 흐름도로 ( BomTree readonly — BOM관리 [트리 보기] 와 같은 모양 · 조회만 — 노드의 [BOM 편집 ›] 없음 ) + 이 품목이 들어가는 위 품목( 반제품 )
     - 자재 : 이 품목이 들어가는 위 품목을 맨 위 제품까지 흐름도로 ( 사용처 )
     - 고치기는 BOM관리 — [BOM관리 열기 ↗] 는 새 탭 ( 제품 = 그 품목 ?item= · 자재 = 이 자재만 ?contains_item= · BOM관리 읽기 권한이 있을 때만 )
     - 사용처 : WhereUsedTree ( BOM 트리를 거꾸로 — 맨 아래 = 이 품목 ) · upRows 는 최상위 수에만 쓴다 -->
<template>
    <div class="flex flex-col gap-4 text-sm">
        <p v-if="loading" class="py-10 text-center text-gray-400">불러오는 중…</p>
        <p v-else-if="failed" class="py-10 text-center text-red-500">BOM 을 불러오지 못했습니다.</p>
        <template v-else-if="data">
            <!-- 머리 : 활성 BOM · [BOM관리 열기] -->
            <div class="flex items-center gap-2">
                <template v-if="isProduct">
                    <span class="text-gray-600">활성 BOM</span>
                    <template v-if="data.active_bom">
                        <span class="px-1.5 py-0.5 rounded bg-blue-50 text-blue-700 text-xs font-semibold">{{ data.active_bom.version }}</span>
                        <span class="text-xs text-gray-400">버전 {{ data.bom_count }}개</span>
                    </template>
                    <span v-else class="text-xs text-gray-400">없음 ( BOM관리에서 등록 )</span>
                </template>
                <span v-else class="text-gray-600">이 자재가 들어가는 품목</span>
                <span class="text-xs text-gray-400">· 조회만 — 고치기는 BOM관리</span>
                <BaseButton v-if="data.bom_url" size="sm" variant="secondary" class="ml-auto" @click="openBomManage">
                    BOM관리 열기 <ArrowTopRightOnSquareIcon class="inline w-3.5 h-3.5 -mt-0.5" />
                </BaseButton>
            </div>

            <!-- 하위 구성 ( 제품 ) — BOM관리 [트리 보기] 와 같은 흐름도 · 조회만 ( 12-22 ) -->
            <section v-if="isProduct" class="h-[58vh] flex flex-col">
                <BomTree :item-idx="itemIdx" readonly tree-route="config.item.bomTree" />
            </section>

            <!-- 사용처 ( 위 품목 ) — 사용처 트리 ( 12-22 · 맨 아래 = 이 품목 → 위로 맨 위 제품까지 ) -->
            <section v-if="!isProduct || upRows.length" class="flex flex-col" :class="isProduct ? 'h-[46vh]' : 'h-[58vh]'">
                <p class="mb-1 text-xs font-semibold text-gray-600 shrink-0">
                    {{ isProduct ? '이 품목이 들어가는 위 품목' : '사용처' }}
                    <span class="font-normal text-gray-400">( 활성 BOM 기준 · 맨 위 제품까지 · 최상위 {{ topCount }}개 )</span>
                </p>
                <div class="flex-1 min-h-0 flex flex-col">
                    <WhereUsedTree :item-idx="itemIdx" :up="data.up" />
                </div>
            </section>
        </template>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import { ArrowTopRightOnSquareIcon } from '@heroicons/vue/24/outline';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BomTree from '@core/Components/Config/BomTree.vue';
import WhereUsedTree from '@core/Components/Config/WhereUsedTree.vue';

const props = defineProps({
    itemIdx:  { type: Number, required: true },
    itemCode: { type: String, default: '' },
    itemType: { type: String, default: '' },   // PRODUCT = 하위 구성 + 위 품목 / 그 밖 = 사용처만
});

const isProduct = computed(() => props.itemType === 'PRODUCT');
const data    = ref(null);
const loading = ref(false);
const failed  = ref(false);

async function load() {
    loading.value = true;
    failed.value  = false;
    try {
        data.value = (await window.axios.get(route('config.item.bom', props.itemIdx))).data;
    } catch (e) {
        failed.value = true;
    } finally {
        loading.value = false;
    }
}
onMounted(load);

// ---- 사용처 : 아래 → 위 ( 바로 위 품목부터 · 그 위는 들여써서 ) ----
const parentsOf = computed(() => {
    const map = {};
    for (const e of data.value?.up?.edges ?? []) (map[e.child_idx] ??= []).push(e);
    return map;
});
const upRows = computed(() => {
    const items = data.value?.up?.items ?? {};
    const out = [];
    const walk = (childIdx, depth, path) => {
        (parentsOf.value[childIdx] ?? []).forEach((e, i) => {
            if (out.length > 1000) return;
            const loop = path.includes(e.parent_idx);
            const top  = !loop && !(parentsOf.value[e.parent_idx]?.length);
            out.push({ key: `${path.join('-')}-${e.parent_idx}-${i}`, depth, edge: e, item: items[e.parent_idx], childUnit: items[childIdx]?.spec_unit, substitute: e.substitute, loop, top });
            if (!loop) walk(e.parent_idx, depth + 1, [...path, e.parent_idx]);
        });
    };
    walk(props.itemIdx, 1, [props.itemIdx]);
    return out;
});
const topCount = computed(() => new Set(upRows.value.filter(r => r.top).map(r => r.edge.parent_idx)).size);

// [BOM관리 열기] : 새 탭 ( 12-22 )
//   제품 = 그 품목을 골라 연다 ( ?item= · ?code= ) / 자재 = 「이 자재만」 ( ?contains_item= — 이 자재 하나가 들어가는 제품 · 검색칸에는 품번 )
function openBomManage() {
    const q = isProduct.value
        ? `?item=${props.itemIdx}&code=${encodeURIComponent(props.itemCode ?? '')}`
        : `?contains_item=${props.itemIdx}&code=${encodeURIComponent(props.itemCode ?? '')}`;
    window.open(`${data.value.bom_url}${q}`, '_blank');
}
</script>
