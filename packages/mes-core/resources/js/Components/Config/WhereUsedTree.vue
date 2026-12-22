<!-- 사용처 트리 ( 12-22 · 품목 상세 [사용처] 탭 · 조회만 ) — BOM 트리( BomTree )를 거꾸로 : 맨 아래 = 이 품목 → 위로 이 품목이 들어가는 품목 → 맨 위 제품
     - 데이터 : config.item.bom 의 up { items, edges[ { parent_idx, child_idx, version, qty, yield_qty, substitute } ] } ( BomService::whereUsed · 활성 품목 BOM )
     - 흐름도 : Vue Flow + dagre 아래에서 위 ( rankdir BT ) · 같은 품목은 한 번만 ( 여러 길로 닿으면 선이 여러 개 )
       화살표 = 들어가는 방향 ( 아래 → 위 · BOM 트리와 같다 ) · 선 위 = 위 품목 1개에 드는 양( × ) 또는 자재당 생산 수량( ÷ ) · 대체 자재로 들어가면 점선
     - 제품 노드의 [BOM 편집 ›] = onEdit ( 품목 상세 : BOM관리 새 탭 ) — 없으면 숨김 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 h-full text-sm">
        <div class="relative flex-1 min-h-[300px] border border-gray-200 rounded bg-gray-50/40">
            <VueFlow v-if="flowNodes.length > 1" :key="flowKey" :nodes="flowNodes" :edges="flowEdges" :nodes-draggable="false" :nodes-connectable="false" :elements-selectable="true"
                :delete-key-code="null" :nodes-focusable="false" :zoom-on-double-click="false" :min-zoom="0.1" :max-zoom="1.6" fit-view-on-init :default-edge-options="{ type: 'smoothstep' }">
                <template #node-used="{ data }">
                    <div class="w-[230px] rounded-md border bg-white shadow-sm text-left overflow-hidden" :class="data.isRoot ? 'border-2 border-gray-500' : 'border-gray-300'">
                        <div class="flex items-center gap-1.5 px-2 py-1 text-[11px] font-medium" :class="typeOf(data).head">
                            <span>{{ typeOf(data).label }}</span>
                            <span v-if="data.top" class="px-1 rounded bg-white/80 text-blue-700 text-[10px]">최상위</span>
                            <span v-if="data.is_use === 'N'" class="px-1 rounded bg-white/80 text-gray-500 text-[10px]">미사용</span>
                            <span class="ml-auto flex items-center gap-1">
                                <span v-if="data.version" class="text-[10px] opacity-70">BOM {{ data.version }}</span>
                                <button v-if="onEdit && !data.isRoot && data.item_type === 'PRODUCT'" type="button"
                                    class="nodrag nopan px-1.5 rounded border border-black/10 bg-white/80 text-[10px] hover:bg-white hover:shadow-sm"
                                    title="BOM관리에서 이 품목의 BOM 을 엽니다 ( 새 탭 )" @click.stop="onEdit(data)">BOM 편집 ›</button>
                            </span>
                        </div>
                        <div class="px-2 py-1.5">
                            <p class="font-semibold text-[13px] truncate" :title="itemLabel(data)">{{ itemParts(data).main }}</p>
                            <p v-if="itemParts(data).sub" class="text-[11px] text-gray-600 truncate" :title="itemParts(data).sub">{{ itemParts(data).sub }}</p>
                            <p v-if="data.specText" class="text-[11px] text-gray-400 truncate" :title="data.specText">{{ data.specText }}</p>
                        </div>
                    </div>
                </template>
                <Background :gap="18" pattern-color="#e5e7eb" />
                <Controls :show-interactive="false" position="top-right" />
                <MiniMap pannable zoomable :node-color="n => typeOf(n.data).mini" position="bottom-right" />
            </VueFlow>
            <p v-else class="absolute inset-0 flex items-center justify-center text-xs text-gray-400">다른 품목의 BOM 에 들어가지 않습니다. ( 활성 BOM 기준 )</p>
        </div>

        <!-- 범례 -->
        <div class="flex items-center flex-wrap gap-x-3 gap-y-1 pt-1.5 text-[11px] text-gray-500 shrink-0">
            <span v-for="k in LEGEND" :key="k" class="inline-flex items-center gap-1"><span class="w-3 h-3 rounded-sm border border-black/10" :style="{ background: TYPE[k].mini }"></span>{{ TYPE[k].label }}</span>
            <span class="inline-flex items-center gap-1"><span class="w-5 border-t-2 border-dashed border-gray-400"></span>대체 자재로 들어감</span>
            <span class="ml-2 text-gray-400">굵은 테두리 = 이 품목 · 화살표 = 들어가는 방향 · 선 위 = 위 품목 1개에 드는 양( × ) 또는 자재당 생산 수량( ÷ )</span>
        </div>
    </div>
</template>

<script setup>
import { ref, watch } from 'vue';
import { VueFlow } from '@vue-flow/core';
import { Background } from '@vue-flow/background';
import { Controls } from '@vue-flow/controls';
import { MiniMap } from '@vue-flow/minimap';
import '@vue-flow/core/dist/style.css';
import '@vue-flow/core/dist/theme-default.css';
import '@vue-flow/controls/dist/style.css';
import '@vue-flow/minimap/dist/style.css';
import dagre from '@dagrejs/dagre';
import { itemLabel, itemParts } from '@core/Utils/format';
import { perShort } from '@core/Utils/materialNeed';

const props = defineProps({
    itemIdx: { type: Number, required: true },
    up:      { type: Object, default: () => ({ items: {}, edges: [] }) },   // config.item.bom 의 up
    onEdit:  { type: Function, default: null },                            // ( 품목 ) → BOM관리 새 탭
});

// 품목 구분 색 — BomTree 와 같다 ( 제품 파랑 · 반제품 보라 · 자재 노랑 )
const TYPE = {
    ROOT:     { label: '이 품목', head: 'bg-gray-700 text-white',       mini: '#374151' },
    PRODUCT:  { label: '제품',   head: 'bg-blue-50 text-blue-700',     mini: '#93c5fd' },
    SEMI:     { label: '반제품', head: 'bg-violet-50 text-violet-700', mini: '#c4b5fd' },
    MATERIAL: { label: '자재',   head: 'bg-amber-50 text-amber-700',   mini: '#fde68a' },
    OTHER:    { label: '기타',   head: 'bg-gray-100 text-gray-600',    mini: '#d1d5db' },
};
const LEGEND = ['ROOT', 'PRODUCT', 'SEMI', 'MATERIAL'];
const typeOf = (d) => d.isRoot ? TYPE.ROOT : d.item_kind === 'SEMI' ? TYPE.SEMI : (TYPE[d.item_type] ?? TYPE.OTHER);

const NODE_W = 230;
const heightOf = (n) => 78 + (n.spec || n.material ? 18 : 0);
const flowNodes = ref([]);
const flowEdges = ref([]);
const flowKey   = ref(0);

function layout() {
    const items = props.up?.items ?? {};
    const edges = props.up?.edges ?? [];
    // 이 품목에서 위로 닿는 것만 ( 서버가 이미 그렇게 모았지만 한 번 더 — 다른 품목만의 선은 빼고 )
    const reach = new Set([props.itemIdx]);
    const byChild = {};
    edges.forEach(e => (byChild[e.child_idx] ??= []).push(e));
    const queue = [props.itemIdx];
    while (queue.length) {
        const c = queue.shift();
        for (const e of byChild[c] ?? []) if (!reach.has(e.parent_idx)) { reach.add(e.parent_idx); queue.push(e.parent_idx); }
    }
    const used  = edges.filter(e => reach.has(e.child_idx) && reach.has(e.parent_idx));
    const hasParent = new Set(used.map(e => e.child_idx));
    const versionOf = {};
    used.forEach(e => { versionOf[e.parent_idx] = e.version; });

    const list = [...reach].map(idx => {
        const it = items[idx] ?? {};
        return { ...it, key: String(idx), isRoot: idx === props.itemIdx, top: idx !== props.itemIdx && !hasParent.has(idx), version: versionOf[idx] ?? null };
    });
    const g = new dagre.graphlib.Graph({ multigraph: true });
    g.setGraph({ rankdir: 'BT', nodesep: 30, ranksep: 48, marginx: 20, marginy: 20 });   // 아래 = 이 품목 → 위 = 제품
    g.setDefaultEdgeLabel(() => ({}));
    list.forEach(n => g.setNode(n.key, { width: NODE_W, height: heightOf(n) }));
    used.forEach((e, i) => g.setEdge(String(e.child_idx), String(e.parent_idx), {}, `e${i}`));
    dagre.layout(g);

    flowNodes.value = list.map(n => {
        const p = g.node(n.key);
        return { id: n.key, type: 'used', position: { x: p.x - NODE_W / 2, y: p.y - heightOf(n) / 2 }, data: { ...n, specText: [n.spec, n.material].filter(Boolean).join(' · ') } };
    });
    // 선 : BomTree 와 같이 위 품목( 아래 끝 ) → 아래 품목( 위 끝 )으로 긋고 화살표를 위쪽 끝에 ( 들어가는 방향 ) · 대체 자재는 점선
    //   노드에 연결점이 없어 Vue Flow 는 시작 = 노드 아래 · 끝 = 노드 위에 붙인다 → 위 품목을 시작으로 해야 선이 곧다
    flowEdges.value = used.map((e, i) => ({
        id: `u${i}-${e.child_idx}-${e.parent_idx}`, source: String(e.parent_idx), target: String(e.child_idx), type: 'smoothstep',
        label: e.substitute ? `대체 ${perShort(e)}` : perShort(e), markerStart: 'arrowclosed', labelBgPadding: [4, 2], labelBgBorderRadius: 3,
        labelStyle: { fontSize: '11px', fill: e.substitute ? '#6b7280' : '#374151' },
        style: e.substitute ? { stroke: '#9ca3af', strokeDasharray: '5 4' } : { stroke: '#9ca3af' },
    }));
    flowKey.value++;
}
watch(() => [props.itemIdx, props.up], layout, { immediate: true });
</script>
