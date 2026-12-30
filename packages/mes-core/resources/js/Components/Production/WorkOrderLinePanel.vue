<!-- 작업지시서의 품목 줄 편집 ( PRD-03 의 줄 부분 ) — docs/screens/50-생산.md §3 · "1단계 보완" B-4
     - 줄 하나 = 지금의 작업지시 하나. 착수 · 기한 · 비고는 지시서( WorkOrderForm )에서
     - 품목을 고르면 기본 라우팅의 공정 · 사용 중 BOM 자재 · 회당 상승 기본값을 채운다
     - 공정 탭 : 라우팅의 사본 — 끌어서 순서 · 추가 · 삭제 · 설비( 공정의 후보 ) · 작업자 · 공정 기한 · 초중종. 라우팅 원본은 그대로
     - 자재 탭 : BOM 사본 보기 ( 소요 = 개당 × 지시 수량, 현재고 참고 ) · [출고 →]
     - 수주 연결 : 분할 · 병합. 수주 줄마다 담은 수량 · 추가한 사람 · 일시( 병합 이력 )
     - 대기면 전부, 진행이면 실적 기본 수량 · 공정 기한 · 작업자만, 완료 · 취소는 읽기 전용
     - line 은 부모( 지시서 )의 줄 객체 — 여기서 직접 고친다
     - 탭 내용은 이 패널 높이 안에서 스크롤 ( 부모가 높이를 정함 ) -->
<template>
    <div class="text-sm flex flex-col min-h-0">
        <div class="flex items-end gap-1 h-9 border-b shrink-0">
            <button v-for="t in TABS" :key="t.key" type="button"
                class="px-3 py-1.5 -mb-px border-b-2 text-sm transition-colors"
                :class="tab === t.key ? 'border-blue-600 text-blue-700 font-semibold' : 'border-transparent text-gray-500 hover:text-gray-700'"
                @click="tab = t.key">
                {{ t.label }}
                <span v-if="t.key === 'ops'" class="text-xs text-gray-400">( {{ line.ops.length }} )</span>
                <span v-if="t.key === 'materials'" class="text-xs text-gray-400">( {{ materials.length }} )</span>
                <span v-if="t.key === 'files' && fileCount" class="text-xs text-gray-400">( {{ fileCount }} )</span>
                <span v-if="tabHasError(t.key)" class="ml-0.5 text-red-500">•</span>
            </button>
        </div>

        <!-- 탭 내용 : 모달 높이 안에서 스크롤 ( 탭 머리는 고정 ) -->
        <div class="flex-1 min-h-0 overflow-y-auto pr-1">
        <!-- 기본 -->
        <div v-show="tab === 'basic'" class="pt-4 space-y-4">
            <!-- 칸 너비 고정 · 왼쪽 정렬 ( 12-16 ) — 세 줄이 같은 세로선 : [ 품목 순번 | 사용처 ] = 품목 = 라우팅 / LOT = 지시 수량 = LOT 규칙 / 상태 = 실적 기본 수량 = BOM -->
            <div class="space-y-3">
                <!-- 품목 순번 · 사용처 · LOT · 상태는 수정 창에서만 ( 12-16 ) — 등록할 때 사용처는 기본값 「수동」( blankLine ) · 수주 연결이 있으면 저장할 때 「수주」 -->
                <div v-if="isEdit" class="flex flex-wrap items-start gap-x-4 gap-y-3">
                    <div class="w-[216px]">
                        <label class="lbl">품목 순번</label>
                        <p class="h-[30px] flex items-center text-gray-700">{{ line.wo_no || '저장할 때 매깁니다' }}</p>
                    </div>
                    <div class="w-[216px]">
                        <label class="lbl">사용처</label>
                        <div v-if="line.sources.length" class="h-[30px] flex items-center"><span class="text-blue-700 font-semibold">수주</span><span class="ml-1 text-xs text-gray-400">( 수주 연결이 있음 )</span></div>
                        <div v-else class="h-[30px] flex items-center gap-3">
                            <label v-for="s in [{ v: 'MANUAL', l: '수동' }, { v: 'STOCK', l: '재고' }]" :key="s.v" class="inline-flex items-center gap-1" :class="!structEditable ? 'opacity-60' : 'cursor-pointer'">
                                <input type="radio" class="accent-blue-600" :value="s.v" v-model="line.source" :disabled="!structEditable" /> {{ s.l }}
                            </label>
                        </div>
                    </div>
                    <div class="w-44">
                        <label class="lbl">LOT</label>
                        <p class="h-[30px] flex items-center text-gray-700 whitespace-nowrap">{{ line.lot_no || ( !ctx.lot.enabled ? 'LOT 미사용' : ctx.lot.run_lot ? '실적마다 발급합니다' : '저장할 때 발급합니다' ) }}</p>
                    </div>
                    <div class="w-44">
                        <label class="lbl">상태</label>
                        <p class="h-[30px] flex items-center font-semibold" :style="{ color: woStatusColor(line.status) }">{{ woStatusLabel(line.status) }}</p>
                    </div>
                </div>

                <div class="flex flex-wrap items-start gap-x-4 gap-y-3">
                    <div class="w-[448px]">
                        <label class="lbl">품목 <span class="text-red-500">*</span></label>
                        <ItemPicker v-model="line.item_idx" :remote="{ types: ['PRODUCT'] }" size="md" :disabled="!structEditable || !!line.rework" :current="line.savedItem ? { item_name: line.savedItem } : null"
                            @select="row => { if (row) line.savedItem = withSpec(itemLabel(row), row.spec); }" @update:model-value="onItemChange" />
                        <p v-if="errors.item_idx" class="err">{{ errors.item_idx[0] }}</p>
                        <!-- 출처 생산계획 ( 계획에서 만든 지시 ) -->
                        <p v-if="line.plan_no" class="mt-0.5 text-[11px] text-blue-700"><span class="shrink-0 whitespace-nowrap px-1 rounded bg-blue-50">계획</span> {{ line.plan_no }}</p>
                        <p v-if="errors.production_plan_idx" class="err">{{ errors.production_plan_idx[0] }}</p>
                    </div>
                    <div class="w-44">
                        <label class="lbl">지시 수량 <span class="text-red-500">*</span></label>
                        <BaseInput v-model="line.target_qty" type="number" min="0" class="w-full text-right" :disabled="!structEditable" />
                        <p v-if="errors.target_qty" class="err">{{ errors.target_qty[0] }}</p>
                    </div>
                    <!-- 실적 기본 수량 ( 12-08 ) : 실적 등록 창의 양품 수량에 미리 넣을 값 — 진행 중에도 바꿀 수 있다 -->
                    <div class="w-44">
                        <label class="lbl">실적 기본 수량</label>
                        <BaseSelect v-model="line.run_qty_mode" :options="runQtyOptions" class="w-full" :disabled="!runEditable"
                            title="공정 실적을 등록할 때( 공정흐름표 바코드 · 실적 등록 버튼 ) 양품 수량에 미리 들어갈 값입니다. 지시 수량 전체 = 아직 실적을 넣지 않은 남은 수량" />
                        <p v-if="errors.run_qty_mode" class="err">{{ errors.run_qty_mode[0] }}</p>
                    </div>
                    <div v-if="SHOW_SCAN_QTY" class="w-44">
                        <label class="lbl">회당 상승 수량</label>
                        <BaseInput v-model="line.scan_qty" type="number" min="0" class="w-full text-right" :disabled="!structEditable" />
                        <p v-if="errors.scan_qty" class="err">{{ errors.scan_qty[0] }}</p>
                    </div>
                </div>

                <div class="flex flex-wrap items-start gap-x-4 gap-y-3">
                    <div class="w-[448px]">
                        <label class="lbl">라우팅</label>
                        <BaseSelect :key="routingKey" :model-value="line.routing_idx" :options="routingOptions" class="w-full" :disabled="!structEditable" @update:modelValue="onRoutingChange" />
                    </div>
                    <div class="w-44">
                        <label class="lbl">LOT 규칙</label>
                        <BaseSelect v-if="ctx.lot.rules.length > 1" v-model="line.lot_rule_idx" :options="ruleOptions" class="w-full" :disabled="!structEditable" />
                        <p v-else class="h-[30px] flex items-center text-gray-700">{{ ctx.lot.rules[0]?.lot_rule_name ?? '—' }}</p>
                        <p v-if="errors.lot_rule_idx" class="err">{{ errors.lot_rule_idx[0] }}</p>
                    </div>
                    <div class="flex-1 min-w-44">
                        <label class="lbl">BOM</label>
                        <p class="min-h-[30px] flex items-center text-gray-700">
                            <span v-if="!line.item_idx" class="text-gray-400">품목을 고르면 사용 중 BOM 을 보여 줍니다</span>
                            <span v-else-if="line.rework?.type === 'REWORK' && !bomInfo" class="text-gray-500">재작업 — 자재 없이 불량품을 다시 씁니다 ( 필요하면 자재출고의 BOM 외 자재 )</span>
                            <template v-else-if="bomInfo">{{ bomInfo }}</template>
                            <span v-else class="text-amber-700">사용 중 BOM 이 없습니다 — 자재 없는 지시로 저장됩니다</span>
                        </p>
                    </div>
                </div>
            </div>

            <!-- 수주 연결 ( 병합 이력 ) -->
            <section>
                <div class="flex items-center gap-2 mb-1.5">
                    <span class="text-xs font-semibold text-gray-500">수주 연결</span>
                    <span class="text-xs text-gray-400">( 분할 · 병합 — 수주 품목마다 이 품목에 담는 수량 )</span>
                    <div class="flex-1"></div>
                    <BaseButton v-if="structEditable && !line.rework" size="sm" variant="secondary" :disabled="!line.item_idx" @click="openOrderLines">+ 수주 품목</BaseButton>
                </div>
                <LineTable :columns="sourceColumns" :empty="!line.sources.length" empty-text="수주 연결 없음 ( 재고 · 수동 지시 )" min-width="min-w-[832px]">
                    <tr v-for="(s, i) in line.sources" :key="s.sales_order_line_idx" class="align-middle">
                        <td class="px-2 py-1">{{ s.order_no }} #{{ s.line_no }}</td>
                        <td class="px-2 py-1 truncate" :title="s.partner_name">{{ s.partner_name }}</td>
                        <td class="px-2 py-1 text-center">{{ s.due_date }}</td>
                        <td class="px-2 py-1 text-right">{{ line.rework ? (line.rework.type === 'REWORK' ? '재작업' : '재생산') : fmt(s.remaining) }}</td>
                        <td class="px-1.5 py-1">
                            <BaseInput v-model="s.qty" type="number" min="0" size="md" class="w-full text-right" :disabled="!structEditable" />
                            <p v-if="errors[`sources.${i}.qty`]" class="err">{{ errors[`sources.${i}.qty`][0] }}</p>
                            <p v-else-if="!line.rework && num(s.qty) > num(s.remaining)" class="text-[11px] text-amber-600">남은 지시 수량 초과</p>
                        </td>
                        <td class="px-2 py-1 text-gray-500 truncate" :title="s.added_at ? `${s.added_by ?? ''} · ${s.added_at}` : ''">{{ s.added_at ? `${s.added_by ?? ''} · ${s.added_at}` : '저장 전' }}</td>
                        <td class="px-1 text-center"><button v-if="structEditable && !line.rework" type="button" class="text-gray-400 hover:text-red-500" @click="line.sources.splice(i, 1)">✕</button></td>
                    </tr>
                </LineTable>
                <p v-if="line.sources.length && Math.abs(sourceSum - num(line.target_qty)) > 0.000001" class="text-xs text-amber-600 mt-1">수주 연결 합( {{ fmt(sourceSum) }} )이 지시 수량과 다릅니다.</p>
            </section>
        </div>

        <!-- 공정 -->
        <div v-show="tab === 'ops'" class="pt-4">
            <p v-if="errors.ops" class="err mb-1">{{ errors.ops[0] }}</p>
            <LineTable :columns="opColumns" :empty="!line.ops.length" empty-text="품목을 고르면 라우팅의 공정이 채워집니다. [+ 공정]으로 더할 수 있습니다." min-width="min-w-[872px]">
                <tr v-for="(o, i) in line.ops" :key="o._key" class="align-middle"
                    :class="dragIndex === i ? 'opacity-40' : ''"
                    :draggable="opEditable(o)" @dragstart="dragIndex = i" @dragover.prevent @drop="dropOn(i)" @dragend="dragIndex = null">
                    <td class="px-1 text-center text-gray-300" :class="opEditable(o) ? 'cursor-move' : ''">
                        <LockClosedIcon v-if="isLocked(o)" class="w-3.5 h-3.5 mx-auto text-gray-400" title="시작된 공정 — 빼거나 순서를 바꿀 수 없습니다" />
                        <template v-else>≡</template>
                    </td>
                    <td class="px-2 py-1 text-center text-gray-500">{{ seqLabels[i] }}</td>
                    <td class="px-2 py-1">{{ procOf(o)?.process_name }} <span class="text-gray-400 whitespace-nowrap">{{ procOf(o)?.process_code }}</span>
                        <span v-if="!o.routing_line_idx" class="ml-1 text-[10px] text-blue-600">추가</span>
                        <p v-if="errors[`ops.${i}.process_idx`]" class="err">{{ errors[`ops.${i}.process_idx`][0] }}</p>
                    </td>
                    <td class="px-2 py-1 text-center text-gray-500">{{ processKindLabel(procOf(o)) }}</td>
                    <!-- 「설비 - 작업자」 묶음 ( 11-25 · MES_1125 #5 ) — 설비마다 한 줄 · 그 설비의 작업자 여러 명 · 첫 줄 = 대표( 실적 등록 기본 설비 )
                         설비 후보가 없는 공정은 작업자만 한 줄 · 생산계획표에는 설비 칸마다 그 설비의 작업자만 -->
                    <td class="px-1.5 py-1">
                        <div v-for="(c, ci) in o.crews" :key="c._k" class="flex items-center gap-1" :class="ci ? 'mt-1' : ''">
                            <template v-if="procOf(o)?.equipments?.length">
                                <BaseSelect v-model="c.equipment_idx" :options="crewEquipOptions(o, c)" size="md" class="w-28 shrink-0" :disabled="!opEditable(o)" />
                                <span class="text-gray-300 shrink-0">-</span>
                            </template>
                            <MultiSelect v-model="c.worker_idxs" :options="workerOptions" :first-tag="ci === 0 ? '대표' : ''" placeholder="작업자" empty-text="고를 수 있는 작업자가 없습니다." class="flex-1 min-w-0" :disabled="!runEditable" />
                            <span v-if="ci === 0 && o.crews.length > 1" class="shrink-0 text-[10px] px-1 rounded bg-blue-50 text-blue-700" title="실적 등록의 기본 설비 · 작업자">대표</span>
                            <button v-if="opEditable(o) && o.crews.length > 1" type="button" class="shrink-0 px-1 text-gray-400 hover:text-red-500" title="이 설비 빼기" @click="o.crews.splice(ci, 1)">✕</button>
                        </div>
                        <button v-if="opEditable(o) && procOf(o)?.equipments?.length > o.crews.length" type="button" class="mt-1 text-[11px] text-blue-600 hover:underline" @click="o.crews.push(blankCrew())">+ 설비 추가</button>
                        <p v-if="errors[`ops.${i}.equipment_idx`]" class="err">{{ errors[`ops.${i}.equipment_idx`][0] }}</p>
                        <p v-for="k in crewErrorKeys(i)" :key="k" class="err">{{ errors[k][0] }}</p>
                    </td>
                    <!-- 공정 기간 ( 11-27 ) : 달력에서 시작 · 끝을 한 번에 ( 하루면 같은 날 두 번 또는 한 번 ) -->
                    <td class="px-1.5 py-1">
                        <BaseDatePicker :model-value="[o.start_date, o.due_date]" range clearable size="md" class="w-full" :disabled="!runEditable"
                            @update:model-value="([a, b]) => { o.start_date = a; o.due_date = b; }" />
                        <p v-if="errors[`ops.${i}.due_date`]" class="err">{{ errors[`ops.${i}.due_date`][0] }}</p>
                    </td>
                    <td class="px-2 py-1 text-center">
                        <template v-if="isIfl(procOf(o))">
                            <input v-for="k in IFL_KEYS" :key="k.key" type="checkbox" class="accent-blue-600 w-4 h-4 mx-1.5 align-middle cursor-pointer" true-value="Y" false-value="N" v-model="o[k.key]" :disabled="!opEditable(o)" :title="`${k.label} 검사 — 판정은 품질관리 > 공정검사에서`" />
                            <p v-if="errors[`ops.${i}.insp_first`]" class="err">{{ errors[`ops.${i}.insp_first`][0] }}</p>
                        </template>
                    </td>
                    <td class="px-1 text-center"><button v-if="opEditable(o)" type="button" class="text-gray-400 hover:text-red-500" @click="line.ops.splice(i, 1)">✕</button></td>
                </tr>
            </LineTable>
            <div v-if="opsEditable" class="flex items-center gap-2 mt-2">
                <!-- 11-25 : 찾기 · 큰 창이 되는 공정 고르기 -->
                <ProcessPicker v-model="addProcessIdx" :processes="ctx.processes" class="w-64" placeholder="더할 공정" />
                <BaseButton size="sm" variant="secondary" :disabled="!addProcessIdx" @click="addOp">+ 공정</BaseButton>
                <span class="text-xs text-gray-400">줄을 끌어 순서를 바꿉니다. 라우팅 원본은 바뀌지 않습니다.</span>
            </div>
            <!-- 진행 중 ( 12-09 ) : 시작된 공정까지는 잠금 · 그 뒤만 더하기 · 빼기 · 순서 -->
            <p v-if="line.status === 'RUN' && opsEditable" class="mt-1 text-xs text-gray-500">
                <LockClosedIcon class="inline w-3.5 h-3.5 -mt-0.5 text-gray-400" /> 시작된 공정( 그 앞 공정 포함 )은 빼거나 순서를 바꿀 수 없습니다. 그 뒤로만 공정을 더하고 빼고 순서를 바꿉니다.
                뒤 공정을 모두 빼면 시작된 공정에서 마무리합니다 ( 저장할 때 제품 입고 창고를 묻습니다 ).
            </p>
        </div>

        <!-- 자재 -->
        <div v-show="tab === 'materials'" class="pt-4">
            <div class="border rounded">
                <table class="line-table-cols w-full text-xs">
                    <thead class="bg-gray-50 text-gray-500">
                        <tr><th class="px-2 py-1.5 text-left">자재</th><th class="px-2 py-1.5 text-left">재질</th><th class="px-2 py-1.5 text-left">규격</th><th class="px-2 py-1.5 text-right">소요 기준</th><th class="px-2 py-1.5 text-right">소요 ( 지시 {{ fmt(line.target_qty) }} )</th><th v-if="SHOW_OP" class="px-2 py-1.5 text-left">투입 공정</th><th class="px-2 py-1.5 text-right">현재고</th><template v-if="showIssued"><th class="px-2 py-1.5 text-right">출고</th><th class="px-2 py-1.5 text-right">사용</th><th class="px-2 py-1.5 text-right">보유</th></template></tr>
                    </thead>
                    <tbody>
                        <tr v-if="!materials.length"><td :colspan="(showIssued ? 10 : 7) - (SHOW_OP ? 0 : 1)" class="px-2 py-4 text-center text-gray-400">자재가 없습니다 ( 사용 중 BOM 없음 )</td></tr>
                        <template v-for="m in materials" :key="m.child_item_idx + '-' + m.qty_per + (m.is_extra ? '-x' : '')">
                        <tr class="border-t">
                            <td class="px-2 py-1"><span v-if="m.is_extra" class="shrink-0 whitespace-nowrap mr-1 px-1 rounded bg-purple-50 text-purple-700" title="BOM 에 없는 자재 — 자재출고 창에서 추가했습니다 ( 소요 없음 )">BOM 외</span>{{ itemLabel(m) }}</td>
                            <td class="px-2 py-1">{{ m.item_material }}</td>
                            <td class="px-2 py-1">{{ m.item_spec }}</td>
                            <td class="px-2 py-1 text-right">{{ m.is_extra ? '-' : perLabel(m) }}</td>
                            <td class="px-2 py-1 text-right font-semibold">{{ m.is_extra ? '-' : `${fmt(need(m))} ${m.spec_unit ?? ''}` }}</td>
                            <td v-if="SHOW_OP" class="px-2 py-1">{{ m.is_extra ? '' : inputOpLabel(m) }}</td>
                            <td class="px-2 py-1 text-right" :class="!m.is_extra && m.stock_qty < need(m) ? 'text-red-600' : 'text-gray-600'">{{ fmt(m.stock_qty) }}</td>
                            <template v-if="showIssued">
                                <td class="px-2 py-1 text-right">{{ fmt(m.issued_qty) }}</td>
                                <td class="px-2 py-1 text-right text-gray-500">{{ fmt(m.consumed_qty) }}</td>
                                <td class="px-2 py-1 text-right font-semibold">{{ fmt(m.held_qty) }}</td>
                            </template>
                        </tr>
                        <!-- 대체 자재 : 주 자재 대신 · 섞어서 출고할 수 있다 ( 자기 소요 · 투입 공정은 주 자재와 같음 · 자동 채움 안 함 ) -->
                        <tr v-for="sub in (m.substitutes ?? [])" :key="'s' + m.child_item_idx + '-' + sub.child_item_idx" class="text-gray-500">
                            <td class="px-2 py-1 pl-5"><span class="text-gray-300">└</span> <span class="shrink-0 whitespace-nowrap text-[10px] px-1 rounded bg-gray-100">대체</span> {{ itemLabel(sub) }}</td>
                            <td class="px-2 py-1">{{ sub.item_material }}</td>
                            <td class="px-2 py-1">{{ sub.item_spec }}</td>
                            <td class="px-2 py-1 text-right">{{ perLabel(sub) }}</td>
                            <td class="px-2 py-1 text-right">{{ fmt(need(sub)) }} {{ sub.spec_unit }}</td>
                            <td v-if="SHOW_OP" class="px-2 py-1 text-gray-400">주 자재와 같음</td>
                            <td class="px-2 py-1 text-right">{{ fmt(sub.stock_qty) }}</td>
                            <template v-if="showIssued">
                                <td class="px-2 py-1 text-right">{{ fmt(sub.issued_qty) }}</td>
                                <td class="px-2 py-1"></td>
                                <td class="px-2 py-1"></td>
                            </template>
                        </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <div class="flex items-start gap-2 mt-1">
                <p class="flex-1 text-xs text-gray-400">저장할 때 사용 중 BOM 을 복사해 둡니다( 출고된 자재가 있으면 다시 복사하지 않습니다 ). 출고와 계산식 소요( 절단 · 물림 손실 )는 자재출고에서 품목 단위로 합니다. 현재고가 모자라도 지시는 막지 않습니다.</p>
                <BaseButton v-if="canIssue" size="sm" variant="secondary" @click="$emit('issue', line)">출고 →</BaseButton>
            </div>
        </div>

        <!-- 첨부 ( 품목 줄 단위 ) -->
        <div v-show="tab === 'files'" class="pt-4">
            <AttachFiles v-if="line.work_order_idx" ref-type="work_order" :ref-id="line.work_order_idx" category="DRAWING" :readonly="!canWrite" @change="n => fileCount = n" />
            <p v-else class="py-4 text-center text-xs text-gray-400">지시서를 저장한 뒤 첨부할 수 있습니다.</p>
        </div>
        </div>
    </div>
</template>

<script setup>
import { SHOW_INPUT_OP as SHOW_OP } from '@core/Utils/features';
import { ref, computed, watch } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import MultiSelect from '@core/Components/Common/MultiSelect.vue';   // 설비 · 작업자 여러 개 ( 11-25 )
import OrderLinePick from '@core/Components/Production/OrderLinePick.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import AttachFiles from '@core/Components/Common/AttachFiles.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { useLatest } from '@core/Composables/useLatest';
import { woStatusLabel, woStatusColor, processKindLabel, isIfl, opSeqLabels } from '@core/Components/Production/productionCodes';
import { usePage } from '@inertiajs/vue3';
import { LockClosedIcon } from '@heroicons/vue/24/outline';
const IFL_KEYS = [{ key: 'insp_first', label: '초물' }, { key: 'insp_middle', label: '중물' }, { key: 'insp_last', label: '종물' }];
import { blankOp, blankCrew, toOps, applyItemDefaults, applyOrderRouting } from '@core/Components/Production/workOrderLine';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import ProcessPicker from '@core/Components/Common/ProcessPicker.vue';
import LineTable from '@core/Components/Common/LineTable.vue';
import { withSpec, fmtNum, itemLabel } from '@core/Utils/format';
import { needOf, perText } from '@core/Utils/materialNeed';

const props = defineProps({
    line:     { type: Object,  required: true },   // 부모의 줄 객체 ( workOrderLine.blankLine )
    ctx:      { type: Object,  required: true },   // 선택지 { items, routings, processes, workers, lot, issueUrl }
    canWrite: { type: Boolean, default: false },
    isEdit:   { type: Boolean, default: false },   // 저장된 지시서를 연 창 ( 등록 창이면 false )
    errors:   { type: Object,  default: () => ({}) },   // 이 줄의 오류 ( lines.{n}. 을 뗀 키 )
});

// 공정 표의 열 ( LineTable ) — 줄의 <td> 순서 · 조건과 같아야 한다
const opColumns = [
    { key: 'grip',   label: '',              width: 'w-6' },
    { key: 'op',     label: 'OP',            width: 'w-12' },
    { key: 'proc',   label: '공정',          align: 'left' },
    { key: 'kind',   label: '구분',          width: 'w-14' },
    { key: 'crew',   label: '설비 · 작업자', width: 'w-[20rem]', align: 'left', note: '( 설비마다 그 설비의 작업자 )' },
    { key: 'period', label: '기간',          width: 'w-64', note: '( 시작 ~ 기한 )' },
    { key: 'insp',   label: '초 · 중 · 종',  width: 'w-28' },
    { key: 'del',    label: '',              width: 'w-8' },
];

// 수주 연결 표의 열 ( LineTable ) — 줄의 <td> 순서 · 조건과 같아야 한다
const sourceColumns = [
    { key: 'order',   label: '수주',      width: 'w-36', align: 'left' },
    { key: 'partner', label: '고객사',    align: 'left' },
    { key: 'due',     label: '납품일',    width: 'w-28' },
    { key: 'remain',  label: '남은 지시', width: 'w-20', align: 'right' },
    { key: 'qty',     label: '담을 수량', width: 'w-28', align: 'right' },
    { key: 'added',   label: '추가',      width: 'w-60', align: 'left' },
    { key: 'del',     label: '',          width: 'w-8' },
];
defineEmits(['issue']);

// 회당 상승 수량 : 스캔 · 라우트시트를 만들 때까지 숨김 ( 값은 품목 포장 수량 기본값으로 저장 )
const SHOW_SCAN_QTY = false;

const TABS = [
    { key: 'basic', label: '기본' },
    { key: 'ops', label: '공정' },
    { key: 'materials', label: '자재' },
    { key: 'files', label: '첨부' },
];
const tab       = ref('basic');
const fileCount = ref(0);

// 다른 줄을 고르면 기본 탭부터
watch(() => props.line._key, () => { tab.value = 'basic'; fileCount.value = 0; });
// 오류가 오면 그 탭으로
watch(() => props.errors, (e) => {
    const first = Object.keys(e ?? {})[0];
    if (first) tab.value = TAB_OF(first);
});

// 대기면 전부, 진행이면 공정 기한 · 작업자 + 시작 안 된 뒤 공정( 12-09 ), 완료 · 취소는 읽기 전용
const structEditable = computed(() => props.canWrite && props.line.status === 'WAIT');
// 부적합품 재생산( 12-09 ) : 수주 품목이 하나뿐이라 담은 수량은 지시 수량을 따라간다
watch(() => props.line.target_qty, (v) => { if (props.line.rework && structEditable.value && props.line.sources.length === 1) props.line.sources[0].qty = v; });
const runEditable    = computed(() => props.canWrite && ['WAIT', 'RUN'].includes(props.line.status));
// 공정 구성 ( 12-09 ) : 대기 = 전부 / 진행 = 시작된 공정( locked · 서버가 정함 )까지는 잠그고 그 뒤만
const opsEditable    = computed(() => structEditable.value || (props.canWrite && props.line.status === 'RUN'));
const isLocked       = (o) => props.line.status === 'RUN' && !!o.locked;
const opEditable     = (o) => opsEditable.value && !isLocked(o);
const lockedCount    = computed(() => props.line.ops.filter(isLocked).length);
const isSaved        = computed(() => !!props.line.work_order_idx);

// ---- 선택지 ----
// 선택지는 라우팅 틀( ① ) — 불러온 품목 공정( ② ) · 수주 공정( ③ )은 틀 목록에 없으므로 따로 보인다 ( docs/라우팅-3단계-설계.md )
const routingOptions = computed(() => {
    const opts = [{ value: '', label: '( 없음 )' }, ...props.ctx.routings.map(r => ({ value: r.routing_idx, label: `${r.routing_name} [${r.routing_code}]` }))];
    if (props.line.routing_idx && !opts.some(o => Number(o.value) === Number(props.line.routing_idx))) {
        opts.splice(1, 0, { value: props.line.routing_idx, label: props.line.sources.length ? '수주 공정' : '품목 공정' });
    }
    return opts;
});
// 빈칸은 이 기능 전에 만든 지시( 값 없음 )일 때만
const runQtyOptions  = computed(() => [...(props.line.run_qty_mode ? [] : [{ value: '', label: '빈칸 ( 직접 입력 )' }]), { value: 'ALL', label: '지시 수량 전체' }, { value: 'ONE', label: '1개씩' }]);
const ruleOptions    = computed(() => props.ctx.lot.rules.map(r => ({ value: r.lot_rule_idx, label: `${r.lot_rule_name} ( ${r.rule_type === 'PRODUCE_END' ? '종료일' : '생산일'} )` })));

const procOf = (o) => props.ctx.processes.find(p => Number(p.process_idx) === Number(o.process_idx));
// 공정 순번 ( 11-26 ) — 원자재출고 = 설정 문자( M ) · 나머지는 원자재출고를 빼고 010 · 020 … ( 저장하면 서버도 같은 규칙 )
const page = usePage();
const seqLabels = computed(() => opSeqLabels(props.line.ops.map(o => !!procOf(o)?.is_rm_out), page.props.rmOutSeq || 'M'));
// 묶음의 설비 선택지 — 다른 줄에서 고른 설비는 뺀다 ( 같은 설비 두 번 X ) · 「· 기본」 표시는 뺐다 ( 11-25 — 첫 줄 「대표」로 충분 )
// 설비 선택지 — 품목 공정 줄에 지정한 설비( eq_priority · 11-30 )를 우선순위 순으로 맨 위에 「1 · 2 · 3」 · 나머지 공정 후보는 그 아래
const prioOf = (o, idx) => { const k = (o.eq_priority ?? []).findIndex(x => Number(x) === Number(idx)); return k < 0 ? null : k + 1; };
const crewEquipOptions = (o, c) => [{ value: '', label: '( 미지정 )' }, ...(procOf(o)?.equipments ?? [])
    .filter(e => Number(e.equipment_idx) === Number(c.equipment_idx) || !o.crews.some(x => x !== c && Number(x.equipment_idx) === Number(e.equipment_idx)))
    .map(e => ({ e, p: prioOf(o, e.equipment_idx) }))
    .sort((a, b) => (a.p ?? 999) - (b.p ?? 999))
    .map(({ e, p }) => ({ value: e.equipment_idx, label: p ? `${p}순위 · ${e.equipment_name}` : e.equipment_name }))];
const crewErrorKeys = (i) => Object.keys(props.errors ?? {}).filter(k => k.startsWith(`ops.${i}.crews.`));
const workerOptions = computed(() => (props.ctx.workers ?? []).map(u => ({ value: u.account_idx, label: u.user_name || u.user_id })));

const num = (v) => (v === '' || v === null || v === undefined || isNaN(Number(v))) ? 0 : Number(v);
const fmt = (v) => fmtNum(num(v));   // 빈 칸 · 글자는 0 ( 입력 칸용 ) — 모양은 공용 fmtNum
// 자재 소요 : 개당 × 지시 수량 / 생산 가능 수량( 자재 1개로 제품 N개 · 11-12 )이면 올림( 지시 수량 ÷ N ) — 서버 MaterialNeed 와 같은 규칙
const need     = (m) => needOf(props.line.target_qty, m.qty_per, m.yield_qty);
const perLabel = (m) => perText({ qty: m.qty_per, yield_qty: m.yield_qty || null }, m.spec_unit);

// ---- 자재 ( 새로 고른 품목이면 BOM 미리보기, 아니면 저장된 사본 ) ----
const materials = computed(() => props.line.bom ? props.line.bom.lines.map(l => ({ ...l })) : props.line.savedMaterials);
const bomInfo = computed(() => props.line.bom ? `${props.line.bom.version} ( 사용 중 · 자재 ${props.line.bom.lines.length} )`
    : (props.line.savedMaterials.length ? `저장 때 복사한 사본 · 자재 ${props.line.savedMaterials.length}` : ''));
const showIssued = computed(() => isSaved.value && !props.line.bom);
const canIssue   = computed(() => !!props.ctx.issueUrl && isSaved.value && ['WAIT', 'RUN'].includes(props.line.status) && props.line.savedMaterials.length > 0);

function inputOpLabel(m) {
    // 미리보기 : BOM 줄의 라우팅 줄 → 같은 라우팅 줄을 가진 지시 공정 / 저장본 : 지시 공정 IDX
    const ops = props.line.ops;
    const i = m.work_order_op_idx
        ? ops.findIndex(o => Number(o.work_order_op_idx) === Number(m.work_order_op_idx))
        // BOM 은 품목 공정( ② ) 줄을 가리킨다 — 수주 공정( ③ ) 줄이면 그 원본 줄로
        : ops.findIndex(o => m.routing_line_idx && (Number(o.routing_line_idx) === Number(m.routing_line_idx) || Number(o.source_routing_line_idx) === Number(m.routing_line_idx)));
    if (i < 0) return '첫 수량 공정';
    return `${seqLabels.value[i]} ${procOf(ops[i])?.process_name ?? ''}`;
}

// ---- 공정 ----
const dragIndex = ref(null);
function dropOn(i) {
    const from = dragIndex.value;
    if (from === null || from === i) return;
    if (i < lockedCount.value) { dragIndex.value = null; return; }   // 시작된 공정 사이 · 앞으로는 못 옮긴다
    const [moved] = props.line.ops.splice(from, 1);
    props.line.ops.splice(i, 0, moved);
    dragIndex.value = null;
}
const addProcessIdx = ref('');
function addOp() {
    const p = props.ctx.processes.find(x => Number(x.process_idx) === Number(addProcessIdx.value));
    if (!p) return;
    const def = p.equipments?.find(e => e.is_default === 'Y');
    // 초 · 중 · 종은 그 공정의 기본값( 공정관리 )을 받는다 ( 11-18 )
    props.line.ops.push(blankOp({ process_idx: p.process_idx, crews: [blankCrew(def?.equipment_idx ?? '')], ...(isIfl(p) ? { insp_first: p.insp_first ?? 'N', insp_middle: p.insp_middle ?? 'N', insp_last: p.insp_last ?? 'N' } : {}) }));
    addProcessIdx.value = '';
}

// ---- 품목 · 라우팅 ----
async function onItemChange(v) {
    if (!v) return;
    try {
        await applyItemDefaults(props.line, v, { isNew: !isSaved.value });
    } catch (e) {
        showAlert('품목', '품목 정보를 불러오지 못했습니다.', 'error');
    }
}

// 라우팅 변경 : 확인을 받은 뒤에만 값을 바꾼다 ( 취소하면 원래 라우팅 · 공정 그대로 — 12-30 )
const routingLatest = useLatest();   // 빠르게 두 번 바꾸면 마지막 것만
const routingKey    = ref(0);        // 취소 · 실패 때 선택칸을 다시 그려 원래 라우팅을 보이게 ( <select> 는 값이 같으면 다시 그리지 않음 )
async function onRoutingChange(v) {
    if (String(v ?? '') === String(props.line.routing_idx ?? '')) return;
    if (props.line.ops.length) {
        const r = await showAlert('라우팅 변경', '공정 탭을 이 라우팅의 공정으로 다시 채웁니다. 지금 공정 구성은 사라집니다.', 'question', 'confirm');
        if (!r.isConfirmed) { routingKey.value++; return; }
    }
    const isLatest = routingLatest.begin();
    if (!v) { props.line.routing_idx = v; props.line.ops = []; return; }
    try {
        const { data } = await window.axios.get(route('production.workOrder.routingOps', v));
        if (!isLatest()) return;
        props.line.routing_idx = v;
        props.line.ops = toOps(data.ops ?? []);
    } catch (e) {
        if (isLatest()) {
            routingKey.value++;
            showAlert('라우팅', '라우팅 공정을 불러오지 못했습니다. 라우팅은 바꾸지 않았습니다.', 'error');
        }
    }
}

// ---- 수주 연결 ( 같은 품목 ) ----
const modalStore = useModalStore();
const sourceSum = computed(() => props.line.sources.reduce((s, x) => s + num(x.qty), 0));
// 큰 찾기 창 ( 12-08 ) — 이 품목의 수주 줄만 · 공정 · 자재가 첫 수주 줄과 다르면 담지 않는다 ( 따로 지시 )
function openOrderLines() {
    const line = props.line, f = line.sources[0];
    modalStore.open(OrderLinePick, {
        modalTitle: '수주 품목 찾기',
        kind: 'workOrder', single: true,
        itemIdx: Number(line.item_idx), workOrderIdx: line.work_order_idx ?? null,
        baseLine: f ? { item_idx: Number(line.item_idx), routing_key: f.routing_key, material_key: f.material_key } : null,
        exclude: line.sources.map(s => s.sales_order_line_idx),
        onPickMany: (list) => addSources(line, list),
    }, { size: 'xl' });
}
async function addSources(line, list) {
    // 처음 담는 수주 줄 : 공정을 그 줄의 수주 공정으로 ( 대기 · 공정 구성을 바꿀 수 있을 때 )
    if (!line.sources.length && structEditable.value) {
        const r = await showAlert('수주 품목 담기', '공정 · 자재 탭을 이 수주 품목의 공정 · 자재로 다시 채웁니다. 지금 공정 구성은 사라집니다.', 'question', 'confirm');
        if (!r.isConfirmed) return;
        try {
            await applyOrderRouting(line, list[0].sales_order_line_idx);
        } catch (e) {
            showAlert('수주 품목 담기', '수주 공정을 불러오지 못했습니다.', 'error');
            return;
        }
    }
    line.sources.push(...list.map(l => ({ ...l, qty: String(l.remaining) })));
}

// ---- 오류 ----
const TAB_OF = (k) => k.startsWith('ops') ? 'ops' : 'basic';
const tabHasError = (key) => Object.keys(props.errors).some(k => TAB_OF(k) === key);
</script>

<style scoped>
.lbl { display: block; font-size: 13px; font-weight: 500; margin-bottom: 0.25rem; }
.err { font-size: 11px; color: theme('colors.red.500'); margin-top: 0.125rem; }
</style>
