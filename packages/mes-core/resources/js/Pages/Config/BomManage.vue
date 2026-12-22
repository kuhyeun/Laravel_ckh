<!-- BOM관리 ( BAS-03 ) / 기준정보관리 > BOM관리
     - 좌 : 품목 목록 ( 활성 버전 표시 )  /  우 : 선택 품목의 버전 + 자재 줄
     - 변경 한 번이 버전 하나 → 버전 목록이 곧 변경 이력 ( 별도 이력 화면 없음 )
     - 승인은 관문이 아니라 기록 : 승인 없이도 활성 전환되고 경고만
     - 정책 bom.activate_on_approve( 시스템 설정 · 기본 켬 ) : [승인] 하면 그 버전이 바로 활성 ( 끄면 승인은 기록만 )
     - 정책 bom.approval( 11-25 · 기본 끔 ) : 끄면 승인 표시 · [승인] · 승인 열이 없고, [저장] 하면 그 버전이 바로 활성 ( 사용 )
     - 투입 지점은 라우팅의 "줄" ( 그 줄이 작업지시에 없으면 그 자재도 소요 없음 )
     - 주소 ?item=품목번호&code=품번 ( 12-22 · 품목 상세 [BOM관리 열기] 새 탭 ) : 품번으로 찾아 그 품목을 바로 고른다
       주소 ?contains=품번 : 검색 조건 「포함 자재」 + 그 품번 ( 글자로 찾는 평소 검색 )
       주소 ?contains_item=품목번호&code=품번 ( 자재의 [BOM관리 열기] ) : 「이 자재만」 — 그 자재 하나가 들어가는 제품만 ( 품번이 겹치는 다른 자재는 섞지 않는다 )
         검색칸 = 그 품번 · 아래 띠 = 품번 · 품명 · 규격 · ✕ / 검색칸 · 조건을 고치거나 Enter 를 다시 누르면 평소 검색으로 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">

        <div class="flex flex-1 min-h-0 gap-4">
            <!-- 좌 : 품목 -->
            <div class="flex-[1] min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <div class="px-3 py-2 border-b bg-gray-50/70 shrink-0">
                    <div class="flex items-center gap-1.5">   <!-- 검색 조건 · 검색어 ( 11-30 · 통합검색 = 전부 ) -->
                        <BaseSelect v-model="itemSearch.search_field" :options="ITEM_SEARCH_FIELDS" size="md" class="w-28 shrink-0" />
                        <BaseInput v-model="itemSearch.keyword" size="md" class="flex-1 min-w-0" placeholder="검색어를 입력하세요" @keyup.enter="searchItems" />
                    </div>
                    <!-- 「이 자재만」 ( 12-22 · 자재의 [BOM관리 열기] ) — 어느 자재로 찾았는지 · ✕ = 검색칸의 품번으로 평소 검색 -->
                    <template v-if="onlyItem">
                        <div class="mt-1.5 flex items-center gap-1.5 px-2 py-1 rounded border border-blue-200 bg-blue-50 text-xs text-blue-800">
                            <span class="shrink-0 font-semibold">이 자재만</span>
                            <span class="flex-1 min-w-0 truncate" :title="withSpec(itemLabel(onlyItem), onlyItem.spec)">{{ withSpec(itemLabel(onlyItem), onlyItem.spec) }}</span>
                            <button type="button" class="shrink-0 cursor-pointer text-blue-500 hover:text-blue-800" title="풀기 — 검색칸의 품번으로 다시 찾습니다" @click="clearOnly">
                                <XMarkIcon class="w-3.5 h-3.5" />
                            </button>
                        </div>
                        <p class="mt-1 text-[11px] text-gray-500">{{ onlyItem.item_code }} 가 들어가는 제품 {{ items.length }}개</p>
                    </template>
                </div>
                <div class="flex-1 min-h-0 overflow-y-auto py-1">
                    <p v-if="!items.length" class="px-3 py-4 text-sm text-gray-400">품목이 없습니다.</p>
                    <button
                        v-for="it in items"
                        :key="it.item_idx"
                        type="button"
                        class="w-full text-left px-3 py-1.5 text-sm flex items-center gap-1.5 transition-colors"
                        :class="selectedItem?.item_idx === it.item_idx ? 'bg-blue-50 text-blue-700 font-medium' : 'hover:bg-gray-50 text-gray-700'"
                        @click="selectItem(it)"
                    >
                        <ItemName :item="it" class="min-w-0 truncate" :title="itemLabel(it)" />
                        <span class="flex-1"></span>
                        <span v-if="it.active_version" class="whitespace-nowrap text-[10px] px-1 rounded bg-blue-50 text-blue-600 shrink-0">{{ it.active_version }}</span>
                        <span v-else-if="it.bom_count" class="text-[10px] text-gray-400 shrink-0">{{ it.bom_count }}버전</span>
                    </button>
                </div>
            </div>

            <!-- 우 : 버전 + 줄 -->
            <div class="flex-[3] min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <div class="flex flex-wrap items-center gap-2 px-3 py-2 border-b bg-gray-50/70 shrink-0">
                    <span class="text-sm font-semibold text-gray-600">
                        {{ selectedItem ? withSpec(itemLabel(selectedItem), selectedItem.spec) : 'BOM' }}
                    </span>
                    <template v-if="selectedItem">
                        <BaseSelect
                            :model-value="form.bom_idx ?? ''"
                            :options="versionOptions" size="md" class="w-40"
                            @update:model-value="onVersionChange"
                        />
                        <span v-if="form.is_active === 'Y'" class="shrink-0 whitespace-nowrap text-[11px] px-1.5 py-0.5 rounded bg-blue-50 text-blue-700 border border-blue-200">활성</span>
                        <template v-if="approvalOn">
                            <span v-if="form.approved_at" class="text-[11px] text-gray-500">승인 {{ form.approved_at }}</span>
                            <span v-else-if="form.bom_idx" class="text-[11px] text-amber-600">미승인</span>
                        </template>
                    </template>
                    <div class="flex-1"></div>
                    <!-- 트리 보기 : 활성 BOM 을 하위 BOM 까지 ( 11-12 ) -->
                    <BaseButton v-if="selectedItem" size="sm" variant="secondary" @click="openTree">트리 보기</BaseButton>
                    <template v-if="selectedItem && canWrite">
                        <BaseButton size="sm" variant="secondary" @click="newVersion">{{ form.bom_idx ? '버전 추가' : '새 BOM' }}</BaseButton>
                        <BaseButton v-if="form.bom_idx && form.is_active !== 'Y'" size="sm" variant="secondary" @click="activate">활성으로</BaseButton>
                        <BaseButton v-if="approvalOn && form.bom_idx && !form.approved_at" size="sm" variant="secondary" @click="approve">승인</BaseButton>
                        <BaseButton size="sm" variant="primary" :disabled="saving" @click="save">저장</BaseButton>
                    </template>
                </div>

                <div class="flex-1 min-h-0 overflow-y-auto p-4">
                    <p v-if="!selectedItem" class="py-10 text-center text-sm text-gray-400">왼쪽에서 품목을 선택하세요.</p>
                    <p v-else-if="loading" class="py-10 text-center text-gray-400">불러오는 중...</p>

                    <template v-else>
                        <!-- 버전 머리 -->
                        <div class="grid grid-cols-3 gap-x-4 gap-y-3 text-sm mb-4">
                            <div>
                                <label class="block text-[13px] text-black font-medium mb-1">버전 <span class="ml-1 text-xs font-normal text-gray-400">비우면 자동</span></label>
                                <!-- 비우고 저장하면 서버가 다음 번호( V1 · V2 … · Bom::nextVersion · 12-03 ) -->
                                <BaseInput v-model="form.version" class="w-full" :placeholder="form.bom_idx ? '' : `비우면 ${nextVersion()}`" :disabled="!canWrite" />
                                <FieldError :error="errors.version" />
                            </div>
                            <div>
                                <label class="block text-[13px] text-black font-medium mb-1">
                                    변경일 <span class="text-xs text-gray-400">( 설계변경 발효일 )</span>
                                </label>
                                <BaseDatePicker v-model="form.changed_at" class="w-full" :disabled="!canWrite" />
                                <FieldError :error="errors.changed_at" />
                            </div>
                            <FormField label="변경 사유">
                                <BaseInput v-model="form.remark" class="w-full" placeholder="BOM 변경 사유 입력란" :disabled="!canWrite" />
                            </FormField>
                        </div>

                        <p v-if="SHOW_OP && !hasRouting" class="mb-3 text-xs text-amber-600">
                            이 품목에 기본 라우팅이 없어 투입 지점을 고를 수 없습니다. 품목관리에서 라우팅을 지정하면 선택할 수 있습니다.
                        </p>

                        <!-- 자재 줄 -->
                        <div class="flex items-center justify-between mb-2">
                            <div>
                                <span class="text-sm font-semibold text-gray-600">자재</span>
                                <span v-if="SHOW_OP" class="ml-1 text-xs text-gray-400">투입 지점을 비우면 언제나 소요됩니다. 같은 자재를 투입 지점만 다르게 두 번 넣을 수 있습니다.</span>
                            </div>
                            <div v-if="canWrite" class="flex items-center gap-2">
                                <BaseButton size="sm" variant="secondary" @click="addLine">+ 자재</BaseButton>
                                <BaseButton size="sm" variant="secondary" title="품목 목록에서 체크해 한 번에 여러 개" @click="openItemsMulti">+ 자재 여러 개</BaseButton>
                            </div>
                        </div>

                        <!-- 최소 너비 = 고정 칸 합 + 자재 칸 236px( 고르기 160 + 대체 단추 ) ( 계산식 · 절단 칸 표시 여부에 따라 ) -->
                        <LineTable :columns="lineColumns" :empty="!form.lines.length" empty-text="자재를 추가하세요." :min-width="SHOW_CALC ? 'min-w-[804px]' : 'min-w-[580px]'" size="sm">
                            <template v-for="(l, i) in form.lines" :key="l._rowKey">
                            <tr>
                                <td class="px-1.5 py-1">
                                    <div class="flex items-start gap-1.5">
                                        <div class="flex-1 min-w-0">
                                            <ItemPicker placeholder="자재 선택" v-model="l.child_item_idx" :remote="{}" :exclude="[selectedItem?.item_idx]" :can-create="canCreateItem" :disabled="!canWrite"
                                                :current="{ item_code: l.child_item_code, item_name: l.child_item_name, spec: l.child_item_spec }" @select="it => l.child_item_unit = it?.spec_unit ?? ''" />
                                            <FieldError :error="rowError(i, 'child_item_idx')" />
                                        </div>
                                        <!-- 대체 자재 : 이 줄 대신 쓸 수 있는 자재 ( 펼쳐서 편집 ) — 자재 칸 오른쪽( 12-17 · 아래에 두면 줄이 높아졌다 ) -->
                                        <button type="button" class="shrink-0 inline-flex items-center justify-center gap-1 h-[30px] min-w-[68px] px-2 rounded border text-xs whitespace-nowrap hover:bg-gray-50"
                                            :class="subHasError(i) ? 'border-red-400 text-red-500' : (l.substitutes.length ? 'border-blue-200 text-blue-700' : 'border-gray-200 text-gray-500')"
                                            :title="`대체 자재 ${l.substitutes.length}개 — ${l._open ? '접기' : '펼치기'}`" :aria-expanded="!!l._open" @click="l._open = !l._open">
                                            대체자재 {{ l.substitutes.length }}
                                            <component :is="l._open ? ChevronUpIcon : ChevronDownIcon" class="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                </td>
                                <td class="px-1.5 py-1">
                                    <!-- 소요량 / 생산 가능 수량 ( 11-12 ) -->
                                    <QtyModeInput v-model:qty="l.qty" v-model:yield="l.yield_qty" :unit="l.child_item_unit" :disabled="!canWrite" />
                                    <FieldError :error="(rowError(i, 'qty') || rowError(i, 'yield_qty')) ? (rowError(i, 'yield_qty') || rowError(i, 'qty')) : ''" />
                                </td>
                                <td v-if="SHOW_OP" class="px-1.5 py-1">
                                    <BaseSelect v-model="l.routing_line_idx" :options="routingOptions" size="md" class="w-full" :disabled="!canWrite || !hasRouting" />
                                    <FieldError :error="rowError(i, 'routing_line_idx')" />
                                </td>
                                <td v-if="SHOW_CALC" class="px-1.5 py-1">
                                    <BaseInput v-model="l.calc_code" size="md" class="w-full" placeholder="예: BAR_CUT" :disabled="!canWrite" />
                                </td>
                                <td v-if="SHOW_CALC" class="px-1.5 py-1">
                                    <BaseInput v-model="l.ext_n01" type="number" min="0" size="md" class="w-full text-right" :disabled="!canWrite" />
                                </td>
                                <td v-if="canWrite" class="px-1.5 text-center py-1 leading-[30px]">
                                    <button type="button" class="inline-flex items-center h-[30px] align-top px-1.5 text-gray-400 hover:text-red-500" title="자재 삭제" @click="form.lines.splice(i, 1)">✕</button>
                                </td>
                            </tr>
                            <!-- 대체 자재 : 소요는 대체 자재 기준 ( 출고 때 주 자재 대신 · 섞어서 낸다 — 자동 채움은 주 자재만 ) -->
                            <tr v-if="l._open" class="border-t-0 bg-gray-50/70">
                                <td :colspan="(canWrite ? 4 : 3) + (SHOW_CALC ? 2 : 0) - (SHOW_OP ? 0 : 1)" class="pl-6 pr-1.5 py-1.5">
                                    <table class="w-full table-fixed text-xs">
                                        <colgroup>
                                            <col class="w-6">
                                            <col>
                                            <col class="w-52">
                                            <col v-if="SHOW_OP" class="w-44">
                                            <col v-if="SHOW_CALC" class="w-32">
                                            <col v-if="SHOW_CALC" class="w-24">
                                            <col v-if="canWrite" class="w-10">
                                        </colgroup>
                                        <tbody>
                                            <!-- 고정 레이아웃이라 안내 문구는 전체 칸을 덮는다 -->
                                            <tr v-if="!l.substitutes.length">
                                                <td :colspan="(canWrite ? 5 : 4) + (SHOW_CALC ? 2 : 0) - (SHOW_OP ? 0 : 1)" class="py-1 text-gray-400">대체 자재가 없습니다. 이 자재 대신 쓸 수 있는 자재를 넣으면 자재 출고 때 대신 · 섞어서 낼 수 있습니다.</td>
                                            </tr>
                                            <tr v-for="(sub, j) in l.substitutes" :key="sub._rowKey" class="align-top">
                                                <td class="text-gray-300 py-1 leading-[30px]">└</td>
                                                <td class="pr-1.5 py-1">
                                                    <ItemPicker v-model="sub.child_item_idx" :remote="{}" :exclude="[selectedItem?.item_idx, l.child_item_idx]" placeholder="대체 자재 선택"
                                                        :can-create="canCreateItem" :disabled="!canWrite"
                                                        :current="{ item_code: sub.child_item_code, item_name: sub.child_item_name, spec: sub.child_item_spec }" @select="it => sub.child_item_unit = it?.spec_unit ?? ''" />
                                                    <FieldError :error="subError(i, j, 'child_item_idx')" />
                                                </td>
                                                <td class="pr-1.5 py-1">
                                                    <QtyModeInput v-model:qty="sub.qty" v-model:yield="sub.yield_qty" :unit="sub.child_item_unit" :disabled="!canWrite" />
                                                    <FieldError :error="(subError(i, j, 'qty') || subError(i, j, 'yield_qty')) ? (subError(i, j, 'yield_qty') || subError(i, j, 'qty')) : ''" />
                                                </td>
                                                <td v-if="SHOW_OP" class="pr-1.5 text-gray-400 py-1 leading-[30px]">투입 지점은 주 자재와 같음</td>
                                                <td v-if="SHOW_CALC" class="pr-1.5 py-1"><BaseInput v-model="sub.calc_code" size="md" class="w-full" placeholder="계산식" :disabled="!canWrite" /></td>
                                                <td v-if="SHOW_CALC" class="pr-1.5 py-1"><BaseInput v-model="sub.ext_n01" type="number" min="0" size="md" class="w-full text-right" :disabled="!canWrite" /></td>
                                                <td v-if="canWrite" class="text-center py-1 leading-[30px]">
                                                    <button type="button" class="inline-flex items-center h-[30px] align-top px-1.5 py-0.5 text-gray-400 hover:text-red-500" title="대체 자재 삭제" @click="l.substitutes.splice(j, 1)">✕</button>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                    <BaseButton v-if="canWrite" size="sm" variant="secondary" class="mt-1" @click="addSubstitute(l)">+ 대체 자재</BaseButton>
                                </td>
                            </tr>
                            </template>
                        </LineTable>

                        <!-- 버전 이력 -->
                        <div v-if="versions.length" class="mt-5">
                            <span class="text-sm font-semibold text-gray-600">버전 이력</span>
                            <span class="ml-1 text-xs text-gray-400">변경 한 번이 버전 하나입니다.</span>
                            <div class="mt-2 border rounded overflow-x-auto">
                                <table class="line-table-cols w-full min-w-[576px] table-fixed text-sm">
                                    <colgroup>
                                        <col>
                                        <col class="w-20">
                                        <col class="w-28">
                                        <col v-if="approvalOn" class="w-36">
                                        <col class="w-20">
                                    </colgroup>
                                    <thead class="bg-gray-50 text-gray-500">
                                        <tr>
                                            <th class="px-2 py-1.5 font-medium text-left">버전</th>
                                            <th class="px-2 py-1.5 font-medium">상태</th>
                                            <th class="px-2 py-1.5 font-medium">변경일</th>
                                            <th v-if="approvalOn" class="px-2 py-1.5 font-medium">승인</th>
                                            <th class="px-2 py-1.5 font-medium">자재</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr
                                            v-for="v in versions"
                                            :key="v.bom_idx"
                                            class="border-t cursor-pointer hover:bg-gray-50"
                                            :class="v.bom_idx === form.bom_idx ? 'bg-blue-50/50' : ''"
                                            @click="loadBom(v.bom_idx)"
                                        >
                                            <td class="px-2 py-1.5">{{ v.version }}</td>
                                            <td class="px-2 py-1.5 text-center">
                                                <span v-if="v.is_active === 'Y'" class="shrink-0 whitespace-nowrap text-[11px] px-1.5 py-0.5 rounded bg-blue-50 text-blue-700">활성</span>
                                                <span v-else class="text-gray-300">—</span>
                                            </td>
                                            <td class="px-2 py-1.5 text-center text-gray-600">{{ v.changed_at ?? '—' }}</td>
                                            <td v-if="approvalOn" class="px-2 py-1.5 text-center text-gray-600">{{ v.approved_at ?? '미승인' }}</td>
                                            <td class="px-2 py-1.5 text-center text-gray-600">{{ v.lines_count }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import { ChevronDownIcon, ChevronUpIcon, XMarkIcon } from '@heroicons/vue/24/outline';
import AppLayout from '@core/Layouts/AppLayout.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import ItemSearchModal from '@core/Components/Common/ItemSearchModal.vue';
import FormField from '@core/Components/Common/FormField.vue';
import BomTree from '@core/Components/Config/BomTree.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { useToast } from '@core/Composables/useToast';
import { useLatest } from '@core/Composables/useLatest';
import { withSpec, itemLabel } from '@core/Utils/format';
import QtyModeInput from '@core/Components/Config/QtyModeInput.vue';
import { qtyPayload } from '@core/Utils/materialNeed';
import { SHOW_INPUT_OP as SHOW_OP } from '@core/Utils/features';
import FieldError from '@core/Components/Common/FieldError.vue';
import LineTable from '@core/Components/Common/LineTable.vue';
import ItemName from '@core/Components/Common/ItemName.vue';

// 자재 표의 열 ( LineTable ) — 줄의 <td> 순서 · 조건과 같아야 한다
const lineColumns = computed(() => [
    { key: 'item', label: '자재',             required: true },
    { key: 'qty',  label: '소요 기준', width: 'w-52', required: true, title: '[제품당] 제품 1개에 드는 자재 양 · [자재당] 자재 1개로 만드는 제품 수 ( 필요량 = 수량 ÷ 이 값을 올림 ) — 자재마다 왼쪽 단추로 바꿉니다' },
    { key: 'op',   label: '투입 지점',        width: 'w-44', show: SHOW_OP },
    { key: 'calc', label: '계산식',           width: 'w-32', show: SHOW_CALC },
    { key: 'cut',  label: '절단(CUT)',        width: 'w-24', show: SHOW_CALC },
    { key: 'del',  label: '',                 width: 'w-10', show: canWrite.value },
]);

// BOM 트리 ( 활성 BOM · 하위까지 — 11-12 )
const modalStore = useModalStore();
function openTree() {
    const it = selectedItem.value;
    modalStore.open(BomTree, {
        itemIdx: it.item_idx, modalTitle: `BOM 트리 [ ${itemLabel(it)} ]`,
        // 노드의 [BOM 편집] → 그 품목을 연다 ( 왼쪽 목록에 있으면 그 줄을 · 없으면 노드 정보로 )
        onEdit: (n) => selectItem(items.value.find(x => x.item_idx === n.item_idx) ?? n),
        // 트리에서 저장한 뒤 : 왼쪽 목록( 활성 버전 표시 ) · 지금 연 품목을 다시 불러온다
        onSaved: async () => { await loadItems(); if (selectedItem.value) selectItem(selectedItem.value); },
    }, { size: 'full' });
}

defineOptions({ layout: AppLayout });

// 이 페이지( BOM관리 ) 권한
const page     = usePage();
const menuCode = page.props.menuCode;
const myPerm   = computed(() => page.props.permissions?.[menuCode] ?? {});
const canWrite = computed(() => myPerm.value.can_write === true);

const items        = ref([]);
const canCreateItem = ref(false);   // 자재 고르기의 [+ 새 자재 등록] ( 품목관리 쓰기 권한 )
const itemSearch   = reactive({ search_field: '', keyword: '' });   // 품목 찾기 ( 11-30 · 검색 조건 )
// 포함 자재 ( 12-22 ) : 그 자재( 품번 · 품명 · 규격 · 재질 )가 들어가는 제품 — 반제품을 거친 완제품까지 · 대체 자재 포함 · 활성 BOM 기준 ( 통합검색에는 안 들어간다 )
const ITEM_SEARCH_FIELDS = [{ value: '', label: '통합검색' }, { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }, { value: 'contains', label: '포함 자재' }];
const selectedItem = ref(null);
const versions     = ref([]);
const routingLines = ref([]);
const loading      = ref(false);
const saving       = ref(false);
const errors       = ref({});

// 계산식 · 절단(CUT) 칸 : 지금은 숨김 ( 값은 그대로 오가므로 저장해도 지워지지 않는다 — 출고 계산은 비어 있으면 품목 → 정책 → 개당 × 지시 )
//   다시 쓰려면 true ( 계산식은 자유 입력 대신 등록된 식에서 고르기로 바꿀 것 )
const SHOW_CALC = false;
let rowSeq = 0;
const blankForm = () => ({
    bom_idx: null, item_idx: null, version: '', is_active: 'N',
    changed_at: '', approved_at: null, remark: '', lines: [],
});
const form = reactive(blankForm());

const hasRouting = computed(() => !!routingLines.value.length);

// ---- 플래시 ----
const { showFlash } = useToast();   // 화면 알림 = Toast ( style-guide §7 )

// ---- 선택지 ----
// 다음 버전 이름 미리 보기 ( 서버 Bom::nextVersion 과 같은 규칙 — V 숫자 중 가장 큰 수 + 1 · 없으면 개수 + 1 )
function nextVersion() {
    const names = versions.value.map(v => String(v.version ?? '').trim().toUpperCase());
    const max = Math.max(0, ...names.map(v => { const m = /^V(\d+)$/.exec(v); return m ? Number(m[1]) : 0; }));
    let n = max > 0 ? max + 1 : names.length + 1;
    while (names.includes(`V${n}`)) n++;
    return `V${n}`;
}
const versionOptions = computed(() => [
    ...versions.value.map(v => ({ value: v.bom_idx, label: `${v.version}${v.is_active === 'Y' ? ' · 활성' : ''}` })),
    ...(form.bom_idx ? [] : [{ value: '', label: '( 새 BOM )' }]),
]);

// 투입 지점 : 그 품목 라우팅의 줄 ( "4. 조립" )
const routingOptions = computed(() => [
    { value: '', label: '( 없음 · 첫 공정 )' },
    ...routingLines.value.map(l => ({ value: l.routing_line_idx, label: `${l.seq}. ${l.process_name}` })),
]);

const rowError = (i, field) => errors.value[`lines.${i}.${field}`]?.[0] ?? '';
const subError = (i, j, field) => errors.value[`lines.${i}.substitutes.${j}.${field}`]?.[0] ?? '';
const subHasError = (i) => Object.keys(errors.value).some(k => k.startsWith(`lines.${i}.substitutes.`));

function addSubstitute(line) {
    line.substitutes.push({ _rowKey: `s${++rowSeq}`, child_item_idx: '', qty: line.qty || 1, calc_code: '', ext_n01: '', remark: '' });
    line._open = true;
}

// ---- 데이터 ----
// 「이 자재만」 ( 12-22 ) : { item_idx, item_code, item_name?, spec? } — 있으면 검색어 대신 이 품목 번호로 찾는다
const onlyItem = ref(null);
// 검색칸 · 조건을 고치면 평소 검색으로 ( 띠를 내린다 )
watch(() => [itemSearch.keyword, itemSearch.search_field], ([kw, field]) => {
    if (onlyItem.value && (kw !== onlyItem.value.item_code || field !== 'contains')) onlyItem.value = null;
});
function searchItems() { onlyItem.value = null; loadItems(); }   // Enter = 평소 검색
function clearOnly() { onlyItem.value = null; loadItems(); }      // ✕ = 검색칸의 품번으로 포함 자재 검색

async function loadItems() {
    try {
        const params = onlyItem.value ? { contains_item: onlyItem.value.item_idx }
            : itemSearch.keyword ? { keyword: itemSearch.keyword, search_field: itemSearch.search_field || undefined } : {};
        const { data } = await window.axios.get(route('config.bom.items'), { params });
        items.value = data.items ?? [];
        if (onlyItem.value) {
            onlyItem.value = data.contains_item ?? null;   // 품명 · 규격 채움
            if (onlyItem.value) itemSearch.keyword = onlyItem.value.item_code;   // 검색칸 = 그 자재의 실제 품번 ( 주소의 품번이 비었거나 달라도 )
            else return loadItems();   // 없는 번호 ( 지워진 품목 등 ) : 띠를 내리고 검색칸의 품번으로 평소 검색 — 전체 목록이 나오지 않게
        }
        canCreateItem.value = data.can_create_item === true;
    } catch (e) {
        showFlash('품목 목록을 불러오지 못했습니다', true);
    }
}

const selectLatest = useLatest();   // 품목 · 버전을 빠르게 바꿀 때 마지막 것만 반영 ( 앞 품목 BOM 이 뒤 품목 폼을 덮지 않게 )
async function selectItem(it) {
    const isLatest = selectLatest.begin();
    selectedItem.value = it;
    errors.value = {};
    Object.assign(form, blankForm());
    form.item_idx = it.item_idx;

    loading.value = true;
    try {
        const [vRes, rRes] = await Promise.all([
            window.axios.get(route('config.bom.versions', it.item_idx)),
            window.axios.get(route('config.bom.routingLines', it.item_idx)),
        ]);
        if (!isLatest()) return;
        versions.value     = vRes.data.versions ?? [];
        activateOnApprove.value = vRes.data.activate_on_approve !== false;
        approvalOn.value        = vRes.data.approval === true;
        routingLines.value = rRes.data.routingLines ?? [];

        // 활성 버전이 있으면 그것을, 없으면 첫 버전을 연다
        const target = versions.value.find(v => v.is_active === 'Y') ?? versions.value[0];
        if (target) await loadBom(target.bom_idx, isLatest);
    } catch (e) {
        if (isLatest()) showFlash('BOM 정보를 불러오지 못했습니다', true);
    } finally {
        if (isLatest()) loading.value = false;
    }
}

async function loadBom(bomIdx, isLatest = selectLatest.begin()) {
    errors.value = {};
    try {
        const { data } = await window.axios.get(route('config.bom.show', bomIdx));
        if (!isLatest()) return;
        const b = data.bom;
        routingLines.value = data.routingLines ?? routingLines.value;
        Object.assign(form, {
            bom_idx: b.bom_idx, item_idx: b.item_idx, version: b.version, is_active: b.is_active,
            changed_at: b.changed_at ?? '', approved_at: b.approved_at, remark: b.remark ?? '',
            lines: (b.lines ?? []).map(l => ({
                ...l, routing_line_idx: l.routing_line_idx ?? '', _rowKey: `b${++rowSeq}`,
                substitutes: (l.substitutes ?? []).map(sub => ({ ...sub, _rowKey: `s${++rowSeq}` })), _open: false,
            })),
        });
    } catch (e) {
        if (isLatest()) showFlash('BOM 을 불러오지 못했습니다', true);
    }
}

function onVersionChange(value) {
    if (value === '') {
        newBom();
    } else {
        loadBom(Number(value));
    }
}

function newBom() {
    errors.value = {};
    Object.assign(form, blankForm());
    form.item_idx = selectedItem.value?.item_idx ?? null;
}

function addLine() {
    form.lines.push({
        _rowKey: `b${++rowSeq}`, bom_line_idx: null,
        child_item_idx: '', routing_line_idx: '', qty: 1, calc_code: '', ext_n01: '', remark: '',
        substitutes: [], _open: false,
    });
}

// 자재 여러 개 ( 11-27 ) — 자재 칸과 같은 조건( 이 품목 · 이미 있는 자재 제외 ) · 빈 줄부터 채우고 모자라면 줄 추가 · 소요 1
function openItemsMulti() {
    modalStore.open(ItemSearchModal, {
        modalTitle: '자재 여러 개 추가',
        remote: {}, showType: true, multiple: true,
        exclude: [selectedItem.value?.item_idx, ...form.lines.map(l => l.child_item_idx)].filter(x => x !== '' && x !== null && x !== undefined),
        onPickMany: (items) => items.forEach(it => {
            let l = form.lines.find(x => x.child_item_idx === '' || x.child_item_idx === null);
            if (!l) { addLine(); l = form.lines[form.lines.length - 1]; }
            Object.assign(l, { child_item_idx: it.item_idx, child_item_code: it.item_code, child_item_name: it.item_name, child_item_spec: it.spec ?? '', child_item_unit: it.spec_unit });
        }),
    }, { size: 'xl' });
}

// 버전 추가 : 현재 버전을 복사 ( 승인 정보는 복사하지 않음 )
async function newVersion() {
    if (!form.bom_idx) {
        newBom();
        return;
    }

    // 다음 번호를 미리 채운다 ( 12-03 · 그대로 · 고쳐서 · 비워도 됨 — 비우면 서버가 다음 번호 )
    const result = await showAlert('버전 추가', '현재 버전을 복사해 새 버전을 만듭니다. 새 버전명을 확인하세요. ( 비우면 자동 )', 'question', 'prompt', { inputValue: nextVersion() });
    if (!result.isConfirmed) return;
    const version = (result.value ?? '').trim();

    try {
        const { data } = await window.axios.post(route('config.bom.copyVersion'), { bom_idx: form.bom_idx, version: version || null });
        await refreshVersions();
        await loadBom(data.bom_idx);
        showFlash(`${data.version ?? version} 버전을 만들었습니다. ( 승인 정보는 복사되지 않습니다 )`);
    } catch (e) {
        if (e.response?.status === 422) showFlash(Object.values(e.response.data.errors ?? {})[0]?.[0] ?? '입력값을 확인하세요', true);
        else                            showFlash('버전 추가에 실패했습니다', true);
    }
}

async function refreshVersions() {
    const { data } = await window.axios.get(route('config.bom.versions', form.item_idx ?? selectedItem.value.item_idx));
    versions.value = data.versions ?? [];
    activateOnApprove.value = data.activate_on_approve !== false;
    approvalOn.value        = data.approval === true;
    await loadItems();
}

// 정책 bom.activate_on_approve ( 시스템 설정 — 기본 켬 ) : 승인하면 바로 활성
const activateOnApprove = ref(true);
// 정책 bom.approval ( 11-25 · 기본 끔 ) : 끄면 승인 없이 — 저장하면 그 버전이 바로 활성
const approvalOn = ref(false);

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const payload = {
            bom_idx: form.bom_idx,
            item_idx: form.item_idx,
            version: form.version,
            changed_at: form.changed_at || null,
            remark: form.remark || null,
            lines: form.lines.map(l => ({
                bom_line_idx: l.bom_line_idx,
                child_item_idx: l.child_item_idx === '' ? null : Number(l.child_item_idx),
                routing_line_idx: l.routing_line_idx === '' ? null : Number(l.routing_line_idx),
                ...qtyPayload(l),   // { qty, yield_qty } — 글자로 ( 숫자 검증에 float 를 넘기면 brick/math 경고 ) · 생산 가능 수량이면 qty 는 서버가 맞춘다
                calc_code: l.calc_code || null,
                ext_n01: l.ext_n01 === '' ? null : l.ext_n01,
                remark: l.remark ?? null,
                substitutes: l.substitutes.map(sub => ({
                    child_item_idx: sub.child_item_idx === '' ? null : Number(sub.child_item_idx),
                    ...qtyPayload(sub),
                    calc_code: sub.calc_code || null,
                    ext_n01: sub.ext_n01 === '' || sub.ext_n01 === null ? null : String(sub.ext_n01),
                    remark: sub.remark ?? null,
                })),
            })),
        };
        const { data } = await window.axios.post(route('config.bom.save'), payload);
        const wasApproved = !!form.approved_at;
        const wasActive   = form.is_active === 'Y';
        await refreshVersions();
        await loadBom(data.bom.bom_idx);

        const notes = [...(data.warnings ?? [])];
        if (approvalOn.value && wasApproved && !form.approved_at) notes.push('자재가 바뀌어 승인이 해제되었습니다.');
        const done = !approvalOn.value && !wasActive && form.is_active === 'Y' ? `저장되었습니다. [ ${form.version} ] 이 사용 중인 버전이 되었습니다.` : '저장되었습니다.';
        showFlash(notes.length ? `${done} ⚠ ${notes.join(' / ')}` : done);
    } catch (e) {
        const status = e.response?.status;
        if (status === 422) {
            errors.value = e.response.data.errors || {};
            form.lines.forEach((l, i) => { if (subHasError(i)) l._open = true; });   // 대체 자재 오류가 있는 줄은 펼친다
            showFlash('입력값을 확인하세요', true);
        }
        else if (status === 403) showFlash('저장 권한이 없습니다.', true);
        else                     showFlash('저장에 실패했습니다.', true);
    } finally {
        saving.value = false;
    }
}

// 활성 전환 ( 승인 없어도 되고, 없으면 경고 )
async function activate() {
    const msg = form.approved_at || !approvalOn.value
        ? `[ ${form.version} ]을(를) 활성으로 전환합니다.`
        : `[ ${form.version} ]은(는) 아직 승인되지 않았습니다.\n그래도 활성으로 전환할까요?`;
    const result = await showAlert('활성 전환', msg, 'question', 'confirm');
    if (!result.isConfirmed) return;

    try {
        const { data } = await window.axios.post(route('config.bom.activate'), { bom_idx: form.bom_idx });
        await refreshVersions();
        await loadBom(form.bom_idx);
        showFlash((data.warnings ?? []).length ? `활성으로 전환했습니다. ⚠ ${data.warnings.join(' / ')}` : '활성으로 전환했습니다.');
    } catch (e) {
        showFlash('활성 전환에 실패했습니다', true);
    }
}

// 승인 ( 기록 ) — 정책이 켜져 있으면 그 버전을 바로 활성으로 ( 이전 활성 버전은 비활성 )
async function approve() {
    const willActivate = activateOnApprove.value && form.is_active !== 'Y';
    const prev = willActivate ? versions.value.find(v => v.is_active === 'Y' && v.bom_idx !== form.bom_idx) : null;
    const msg = willActivate
        ? `[ ${form.version} ]을(를) 승인하고 활성으로 전환합니다.` + (prev ? `\n지금 활성인 [ ${prev.version} ]은(는) 비활성이 됩니다.` : '')
        : `[ ${form.version} ]을(를) 승인합니다.`;
    const result = await showAlert('BOM 승인', `${msg}\n승인 후 자재를 고치면 승인이 해제됩니다.`, 'question', 'confirm');
    if (!result.isConfirmed) return;

    try {
        const { data } = await window.axios.post(route('config.bom.approve'), { bom_idx: form.bom_idx });
        await refreshVersions();
        await loadBom(form.bom_idx);
        showFlash(data.activated ? '승인하고 활성으로 전환했습니다.' : '승인되었습니다.');
    } catch (e) {
        showFlash('승인에 실패했습니다', true);
    }
}

// 주소의 ?item= · ?code= ( 품목 상세 [BOM관리 열기] — 12-22 ) : 품번으로 찾고 그 품목을 고른다 · 목록에 없으면 찾은 결과만 보여 준다
onMounted(async () => {
    const q    = new URLSearchParams(window.location.search);
    const idx  = Number(q.get('item')) || null;
    const code = q.get('code')?.trim() || '';
    const contains = q.get('contains')?.trim() || '';
    const onlyIdx  = Number(q.get('contains_item')) || null;
    if (onlyIdx) {   // 자재에서 연 BOM관리 : 이 자재만 ( 12-22 ) — 검색칸에는 품번
        itemSearch.search_field = 'contains';
        itemSearch.keyword      = code;
        onlyItem.value          = { item_idx: onlyIdx, item_code: code };
        await loadItems();
        return;
    }
    if (code) {
        itemSearch.search_field = 'item_code';
        itemSearch.keyword      = code;
    } else if (contains) {   // 자재에서 연 BOM관리 : 포함 자재 검색 ( 12-22 )
        itemSearch.search_field = 'contains';
        itemSearch.keyword      = contains;
    }
    await loadItems();
    const hit = idx ? items.value.find(it => Number(it.item_idx) === idx) : null;
    if (hit) selectItem(hit);
});
</script>
