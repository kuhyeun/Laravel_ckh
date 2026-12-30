<!-- 작업지시 공정 실적 창 ( 11-25 · MES_1125 #6 — 공정실적관리 개편 · size: full ) — 공정실적관리( OpResult ) 목록의 줄을 누르면
     - 위 : 지시 요약 + [모든 공정 완료] · [현물 전환]( 12-09 · RepairWipModal ) · [완료 취소]
     - 왼쪽 : 공정 목록 ( 기존 화면의 오른쪽 공정 표 ) — 누르면 오른쪽이 공정 종류에 맞게 바뀐다
     - 오른쪽 :
         원자재출고  → 자재 출고 · 반납 화면 ( MaterialIssuePanel 그대로 )
         생산 공정   → 위 : 요약( 기준 · 실적 · 남음 ) + [실적 등록]( OpRunFormModal ) · [검사]( 초중종 ) · [공정 완료] / 아래 : 실적 이력
         외주 공정   → 위 : 요약( 12-14 · 앞 공정 · 출고 · 입고 합격 · 외주처에 있음 · 불량 ) + [외주 출고 / 입고]( SubconOpModal — 둘을 하나로 ) · [공정 완료]
                       아래 : 외주 발주( 12-14 · 발주번호 · 외주처 · 단가 · 금액 · 납기 지남 빨강 ) · 외주 이력( 출고 중 · 일부 입고 · 입고 완료 · 줄 누르면 입고 내역 )
         검사 공정   → [검사]( 공정검사 창 ) / 아래 : 불량 유형별 합 · 검사 이력( 12-14 · 검사 건마다 일시 · 검사자 · 판정 · 수량 · 불량 유형 · 기준서 · 비고 )
     - 처리 로직은 기존 OpResult.vue 와 같다 ( 같은 API ) -->
<template>
    <div class="flex flex-col min-h-0 text-sm text-gray-800" @click="clearRunSel">
        <div v-if="!line" class="flex-1 flex items-center justify-center text-gray-400">{{ loading ? '불러오는 중…' : '작업지시를 불러오지 못했습니다.' }}</div>
        <template v-else>
            <!-- 지시 요약 -->
            <div class="shrink-0 px-3 py-2 rounded bg-gray-50 border border-gray-200 flex items-center gap-x-4 gap-y-1 flex-wrap">
                <span class="font-semibold">{{ line.wo_no }}</span>
                <span class="text-gray-600">{{ line.item_label }} · 지시 <b>{{ fmtNum(line.target_qty) }}</b> {{ line.spec_unit }}<!-- 12-14 : 공정 중 현물 전환분은 만들 수량에서 뺀다 --><template v-if="line.repair_qty > 0"> <span class="text-amber-700" title="공정 중 현물 전환으로 지시에서 뺀 수량">− 현물 전환 {{ fmtNum(line.repair_qty) }} = 만들 수량 <b>{{ fmtNum(line.target_qty - line.repair_qty) }}</b></span></template></span>
                <span v-if="line.lot_no" class="text-xs text-gray-500">LOT {{ line.lot_no }}</span>
                <span v-if="line.due_date" class="text-xs text-gray-500">기한 {{ line.due_date }}</span>
                <span v-if="line.received_qty" class="text-xs text-blue-700">입고 {{ fmtNum(line.received_qty) }} {{ line.spec_unit }}</span>
                <span class="font-semibold" :style="{ color: woStatusColor(line.status) }">{{ woStatusLabel(line.status) }}</span>
                <div class="flex-1"></div>
                <!-- 공정흐름표 ( 11-26 ) — 이 작업지시 한 장 -->
                <BaseButton size="sm" variant="secondary" @click="openFlowSheet">공정흐름표</BaseButton>
                <template v-if="canWrite && line.complete_all?.can">
                    <WarehouseSelect v-if="line.complete_all.needs_warehouse" v-model="allWarehouse" :options="ctx.warehouses ?? []" class="w-40" placeholder="입고 창고" />
                    <BaseButton size="sm" variant="primary" :disabled="busy" title="실적이 지시 수량을 채운 작업지시의 남은 공정을 순서대로 한 번에 완료합니다" @click="completeAll">모든 공정 완료 ( {{ line.complete_all.open }} )</BaseButton>
                </template>
                <!-- 현물 전환 ( 12-09 ) — 진행 중 지시를 멈추고 남은 수량을 현물품으로 · 취소는 현물수정관리 [현물 입고] -->
                <BaseButton v-if="canWrite && line.repair?.can" size="sm" variant="secondary" :disabled="busy" title="공정별 재공 중 일부 · 전부를 현물품으로 입고합니다 ( 남은 수량을 다 넘기면 지시 완료 )" @click="openRepairWip">현물 전환</BaseButton>
                <span v-if="line.repair?.txn_no" class="text-xs text-amber-700" title="되돌리려면 현물수정관리 [현물 입고] 탭에서 입고 취소">현물 전환 {{ line.repair.txn_no }}</span>
                <BaseButton v-else-if="canDelete && line.status === 'DONE'" size="sm" variant="danger" :disabled="busy" @click="cancelLineDone">완료 취소 ( 제품 입고 되돌림 )</BaseButton>
            </div>

            <div class="flex-1 min-h-0 flex gap-3 mt-3">
                <!-- 왼쪽 : 공정 목록 -->
                <div class="w-80 shrink-0 flex flex-col border border-gray-200 rounded overflow-hidden">
                    <div class="px-3 py-2 bg-gray-50/70 text-xs font-semibold text-gray-500 shrink-0">공정 <span class="font-normal text-gray-400">{{ line.ops.length }}</span></div>
                    <div class="flex-1 min-h-0 overflow-y-auto">
                        <button v-for="o in line.ops" :key="o.work_order_op_idx" type="button"
                            class="w-full text-left px-3 py-2 border-b border-gray-100 flex items-start gap-2"
                            :class="selectedIdx === o.work_order_op_idx ? 'bg-blue-50 border-l-4 border-l-blue-600 pl-2' : 'hover:bg-gray-50'"
                            @click="pick(o)">
                            <span class="text-xs text-gray-400 tabular-nums pt-0.5">{{ o.seq_label }}</span>
                            <span class="flex-1 min-w-0">
                                <span class="flex items-center gap-1.5">
                                    <span class="font-medium truncate">{{ o.name }}</span>
                                    <span class="shrink-0 text-[10px] px-1 rounded" :class="KIND_CLASS[kindOf(o)]">{{ KIND_LABEL[kindOf(o)] }}</span>
                                </span>
                                <span class="block text-xs text-gray-500 mt-0.5">
                                    <template v-if="o.is_qty || o.is_inspection">실적 <b class="text-gray-700">{{ fmtNum(o.qty) }}</b> / {{ o.base_qty === null ? '—' : fmtNum(o.base_qty) }}</template>
                                    <template v-if="o.due_date"> · {{ o.start_date && o.start_date !== o.due_date ? `기간 ${o.start_date.slice(5)} ~ ${o.due_date.slice(5)}` : `기한 ${o.due_date}` }}</template>
                                </span>
                                <span v-if="mySessions(o).length" class="mt-0.5 inline-block px-1 rounded text-[10px] bg-green-50 text-green-700 font-semibold">진행 중 {{ mySessions(o).length }}</span>
                                <span v-if="o.ifl?.length" class="mt-0.5 inline-flex items-center gap-0.5">
                                    <span v-for="s in o.ifl" :key="s.stage" class="px-1 rounded text-[10px]" :class="IFL_CLASS[s.result] ?? 'bg-gray-100 text-gray-500'">{{ s.short }}</span>
                                </span>
                            </span>
                            <span class="shrink-0 text-xs font-semibold" :style="{ color: woStatusColor(o.status) }">{{ woStatusLabel(o.status) }}</span>
                        </button>
                    </div>
                </div>

                <!-- 오른쪽 : 고른 공정 -->
                <div class="flex-1 min-w-0 flex flex-col border border-gray-200 rounded overflow-hidden">
                    <div v-if="!op" class="flex-1 flex items-center justify-center text-gray-400">왼쪽에서 공정을 고르세요.</div>
                    <template v-else>
                        <!-- 머리 : 공정 · 상태 · 단추 -->
                        <div class="shrink-0 px-3 py-2 bg-gray-50/70 border-b flex items-center gap-2 flex-wrap">
                            <span class="font-semibold">{{ op.seq_label }} {{ op.name }}</span>
                            <span class="text-[11px] px-1 rounded" :class="KIND_CLASS[kind]">{{ KIND_LABEL[kind] }}</span>
                            <span class="font-semibold" :style="{ color: woStatusColor(op.status) }">{{ woStatusLabel(op.status) }}</span>
                            <span v-if="op.started_at" class="text-xs text-gray-400">시작 {{ op.started_at }}</span>
                            <span v-if="op.done_at" class="text-xs text-gray-400">· 완료 {{ op.done_at }}</span>
                            <span v-if="op.short_qty" class="text-xs px-1.5 py-0.5 rounded bg-amber-50 text-amber-700">미달 {{ fmtNum(op.short_qty) }}<template v-if="op.short_reason"> · {{ op.short_reason }}</template></span>
                            <span v-else-if="op.block" class="text-xs text-gray-500">· {{ op.block }}</span>
                            <div class="flex-1"></div>
                            <!-- 생산 : 실적 등록 · 초중종 검사 -->
                            <!-- 작업 시작 / 종료 ( 12-01 · 시스템 설정 production.op_run_start_stop ) : 켜면 [실적 등록] 대신 [작업 시작] · 종료는 아래 진행 중 목록에서 -->
                            <BaseButton v-if="kind === 'RUN' && canRun && ctx.start_stop" size="sm" variant="primary" @click="openStart">작업 시작</BaseButton>
                            <BaseButton v-else-if="kind === 'RUN' && canRun" size="sm" variant="primary" @click="openRunForm()">실적 등록</BaseButton>
                            <!-- 유휴 ( 12-01 ) : 실적 이력에서 고른 실적의 유휴 시간 · 실적이 없어도 보인다 ( 12-04 ) -->
                            <BaseButton v-if="kind === 'RUN'" size="sm" :variant="selRun ? 'primary' : 'secondary'" :title="selRun ? `${selRun.no}번째 실적의 유휴 시간` : '실적 이력에서 실적을 먼저 고르세요'" data-keep-run-sel @click="openIdle">유휴</BaseButton>
                            <BaseButton v-if="op.ifl?.length && !readOnly" size="sm" variant="secondary" @click="openInspection(op)">검사</BaseButton>
                            <!-- 외주 : 출고 / 입고 하나로 -->
                            <BaseButton v-if="kind === 'SUBCON' && !readOnly && (urls.issue || urls.receipt)" size="sm" variant="primary" @click="openSubcon">외주 출고 / 입고</BaseButton>
                            <span v-else-if="kind === 'SUBCON'" class="text-xs text-gray-400">외주관리에서 처리</span>
                            <!-- 검사 공정 -->
                            <BaseButton v-if="kind === 'INSP' && line.quality_on && !readOnly" size="sm" :variant="op.status === 'DONE' ? 'secondary' : 'primary'" @click="openInspection(op)">검사</BaseButton>
                            <!-- 완료 · 완료 취소 -->
                            <BaseButton v-if="canComplete" size="sm" :variant="kind === 'RUN' ? 'secondary' : 'primary'" :disabled="busy || (!op.is_qty && !!op.block)" @click="confirmComplete(op)">{{ op.is_qty ? '공정 완료' : '완료' }}</BaseButton>
                            <BaseButton v-if="canDelete && op.status === 'DONE' && line.status !== 'DONE' && !(op.is_inspection && line.quality_on)" size="sm" variant="secondary" :disabled="busy" @click="cancelComplete(op)">완료 취소</BaseButton>
                        </div>

                        <!-- 원자재출고 : 자재 출고 · 반납 화면 그대로 -->
                        <div v-if="kind === 'RM_OUT'" class="flex-1 min-h-0 p-3 flex flex-col">
                            <MaterialIssuePanel :key="`mi-${line.work_order_idx}`" class="flex-1 min-h-0"
                                :initial-mode="line.status === 'DONE' ? 'return' : 'issue'" :wo-idx="line.work_order_idx"
                                :can-write="canWrite" :can-cancel="canDelete" :routes="ISSUE_ROUTES"
                                @changed="loadDetail" @flash="(t, e) => showFlash(t, e)" />
                        </div>

                        <!-- 생산 · 외주 · 검사 : 요약 + 이력 -->
                        <div v-else class="flex-1 min-h-0 overflow-y-auto p-3 space-y-3">
                            <!-- 요약 카드 -->
                            <div v-if="(op.is_qty || op.is_inspection) && !subcon" class="grid grid-cols-4 gap-2">
                                <div class="card"><p class="card-l">{{ op.is_first_qty ? '지시 수량' : '앞 공정 실적' }}</p><p class="card-v">{{ op.base_qty === null ? '—' : fmtNum(op.base_qty) }}</p></div>
                                <div class="card"><p class="card-l">{{ kind === 'INSP' ? '합격' : '실적 ( 양품 )' }}</p><p class="card-v text-blue-700">{{ fmtNum(op.qty) }}</p></div>
                                <div class="card"><p class="card-l">남은 수량</p><p class="card-v" :class="leftQty > 0 ? 'text-amber-700' : 'text-gray-400'">{{ op.base_qty === null ? '—' : fmtNum(leftQty) }}</p></div>
                                <!-- 불량 ( 11-25 ) — 이 공정의 불량 기록 합 : 초 · 중 · 종 · 검사 · 실적 불량( 앞으로 ) · 실적( 양품 )에는 들어가지 않는다 -->
                                <div class="card" title="이 공정에 기록된 불량 합계 ( 초 · 중 · 종 검사 · 검사 · 실적 불량 )"><p class="card-l">불량</p><p class="card-v" :class="op.defect_qty > 0 ? 'text-red-600' : 'text-gray-400'">{{ fmtNum(op.defect_qty ?? 0) }}</p></div>
                            </div>
                            <p v-if="kind === 'RUN' && op.receives_on_run" class="text-xs text-blue-700">마지막 공정 — 실적을 넣으면 그 수량만큼 바로 제품을 입고합니다.</p>
                            <!-- 외주 요약 카드 ( 12-14 ) — 출고 · 입고( 합격 ) · 외주처에 있는 수량 -->
                            <div v-if="subcon" class="grid grid-cols-5 gap-2">
                                <div class="card"><p class="card-l">{{ op.is_first_qty ? '지시 수량' : '앞 공정 실적' }}</p><p class="card-v">{{ op.base_qty === null ? '—' : fmtNum(op.base_qty) }}</p></div>
                                <div class="card"><p class="card-l">외주 출고</p><p class="card-v">{{ fmtNum(subcon.issued) }}</p></div>
                                <div class="card" :title="subcon.waiting > 0 ? `검사 대기 ${fmtNum(subcon.waiting)} 포함 안 함` : null">
                                    <p class="card-l">입고 ( 합격 )<span v-if="subcon.waiting > 0" class="ml-1 text-amber-600">검사 대기 {{ fmtNum(subcon.waiting) }}</span></p>
                                    <p class="card-v text-blue-700">{{ fmtNum(subcon.passed) }}</p>
                                </div>
                                <div class="card" title="출고 − 입고 ( 아직 외주처에 있는 수량 )"><p class="card-l">외주처에 있음</p><p class="card-v" :class="subcon.out > 0 ? 'text-amber-700' : 'text-gray-400'">{{ fmtNum(subcon.out) }}</p></div>
                                <div class="card" title="이 공정에 기록된 불량 합계"><p class="card-l">불량</p><p class="card-v" :class="op.defect_qty > 0 ? 'text-red-600' : 'text-gray-400'">{{ fmtNum(op.defect_qty ?? 0) }}</p></div>
                            </div>
                            <!-- 불량 유형별 ( 12-14 ) -->
                            <div v-if="op.defect_types?.length" class="flex flex-wrap items-center gap-1 text-xs">
                                <span class="mr-1 text-gray-500">불량 유형</span>
                                <span v-for="d in op.defect_types" :key="d.name" class="px-1.5 py-0.5 rounded bg-red-50 text-red-700">{{ d.name }} <b>{{ fmtNum(d.qty) }}</b></span>
                            </div>
                            <p v-if="kind === 'INSP'" class="text-xs text-gray-500">판정 · 합격 수량 · 불량은 [검사] 창에서 넣습니다. 합격 수량이 다음 공정의 기준이 됩니다.</p>
                            <p v-if="kind === 'ETC'" class="text-xs text-gray-500">수량을 받지 않는 공정입니다. 끝나면 [완료] 를 누르세요.</p>

                            <!-- 검사 이력 ( 12-14 ) — 검사 창에서 넣은 건마다 · 오래된 것부터 · 취소는 줄 긋기 -->
                            <section v-if="kind === 'INSP'">
                                <div class="mb-1 text-xs font-semibold text-gray-500">검사 이력 <span class="font-normal text-gray-400">{{ inspRows.length }}</span></div>
                                <div class="border rounded overflow-auto">
                                    <table class="line-table-cols w-full table-fixed text-xs min-w-[760px]">
                                        <colgroup><col class="w-10"><col class="w-32"><col class="w-24"><col class="w-20"><col class="w-16"><col class="w-16"><col class="w-16"><col><col class="w-32"><col class="w-32"></colgroup>
                                        <thead class="text-gray-500 bg-gray-50"><tr>
                                            <th class="px-2 py-1.5">#</th><th class="px-2 py-1.5">검사 일시</th><th class="px-2 py-1.5 text-left">검사자</th><th class="px-2 py-1.5">판정</th>
                                            <th class="px-2 py-1.5 text-right">검사</th><th class="px-2 py-1.5 text-right">합격</th><th class="px-2 py-1.5 text-right">불합격</th>
                                            <th class="px-2 py-1.5 text-left">불량 유형</th><th class="px-2 py-1.5 text-left">기준서</th><th class="px-2 py-1.5 text-left">비고</th>
                                        </tr></thead>
                                        <tbody>
                                            <tr v-if="!inspRows.length"><td colspan="10" class="py-4 text-center text-gray-400">검사 기록이 없습니다. [검사] 로 넣으세요.</td></tr>
                                            <tr v-for="(h, n) in inspRows" :key="h.inspection_idx" class="border-t" :class="h.is_canceled ? 'text-gray-400 line-through' : ''">
                                                <td class="px-2 py-1.5 text-center text-gray-400">{{ n + 1 }}</td>
                                                <td class="px-2 py-1.5 text-center tabular-nums">{{ h.inspected_at }}<p v-if="h.started_at" class="text-gray-400" title="검사 시작 ~ 종료">{{ h.started_at.slice(h.started_at.slice(0, 10) === h.inspected_at?.slice(0, 10) ? 11 : 5) }} ~ {{ h.ended_at?.slice(11) }}</p></td>
                                                <td class="px-2 py-1.5 truncate">{{ h.inspector || '—' }}</td>
                                                <td class="px-2 py-1.5 text-center"><span class="inline-block px-1.5 py-0.5 rounded no-underline" :class="h.is_canceled ? 'bg-red-50 text-red-600' : INSP_RESULT[h.result]?.cls">{{ h.is_canceled ? '취소' : (INSP_RESULT[h.result]?.label ?? h.result) }}</span></td>
                                                <td class="px-2 py-1.5 text-right">{{ fmtNum(h.pass_qty + h.fail_qty) }}</td>
                                                <td class="px-2 py-1.5 text-right text-blue-700">{{ fmtNum(h.pass_qty) }}</td>
                                                <td class="px-2 py-1.5 text-right" :class="h.fail_qty > 0 && !h.is_canceled ? 'text-red-600 font-semibold' : ''">{{ fmtNum(h.fail_qty) }}</td>
                                                <td class="px-2 py-1.5 truncate" :title="defectText(h.defects)">{{ defectText(h.defects) || '—' }}</td>
                                                <td class="px-2 py-1.5 truncate" :title="h.spec_name">{{ h.spec_name || '—' }}</td>
                                                <td class="px-2 py-1.5 truncate" :title="h.remark">{{ h.remark || '' }}</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </section>

                            <!-- 진행 중 작업 ( 12-01 · 작업 시작 / 종료 ) — 카드마다 설비 · 경과 시간( 크게 ) · 작업자 · 시작 시각 · [작업 종료]( 실적 등록 창 · 시작 시각이 채워짐 ) · [취소]
                                 — 내 작업은 초록 테두리 · 종료 / 취소는 시작한 사람 · 그 작업자 · 관리자만 -->
                            <section v-if="kind === 'RUN' && (mySessions(op).length || ctx.start_stop)">
                                <div class="mb-1.5 flex items-center gap-2 text-xs font-semibold text-gray-500">
                                    <span class="inline-block w-2 h-2 rounded-full" :class="mySessions(op).length ? 'bg-green-500 animate-pulse' : 'bg-gray-300'"></span>
                                    진행 중 작업 <span class="font-normal text-gray-400">{{ mySessions(op).length }}건</span>
                                </div>
                                <p v-if="!mySessions(op).length" class="px-3 py-3 border border-dashed rounded text-center text-xs text-gray-400">진행 중인 작업이 없습니다. [작업 시작] 으로 시작하세요.</p>
                                <div v-else class="grid grid-cols-3 gap-2">
                                    <div v-for="sx in mySessions(op)" :key="sx.session_idx" class="rounded-lg border bg-white flex flex-col"
                                        :class="sx.mine ? 'border-green-400 ring-1 ring-green-200' : 'border-gray-200'">
                                        <div class="px-3 pt-2.5 flex items-start gap-2">
                                            <div class="min-w-0 flex-1">
                                                <p class="text-[11px] text-gray-400">설비</p>
                                                <p class="font-semibold text-gray-800 truncate" :title="sx.equipment_name ?? '설비 없음'">{{ sx.equipment_name ?? '설비 없음' }}</p>
                                            </div>
                                            <span v-if="sx.mine" class="shrink-0 px-1.5 py-0.5 rounded text-[11px] font-semibold bg-green-100 text-green-700">내 작업</span>
                                        </div>
                                        <div class="px-3 py-2 flex items-end justify-between gap-2">
                                            <div class="min-w-0 text-xs text-gray-600 space-y-0.5">
                                                <p class="truncate"><span class="text-gray-400">작업자</span> {{ sx.operator }}</p>
                                                <p class="tabular-nums"><span class="text-gray-400">시작</span> {{ sx.started_at }}</p>
                                            </div>
                                            <div class="text-right shrink-0">
                                                <p class="text-[11px] text-gray-400">경과</p>
                                                <p class="text-lg leading-6 font-bold text-green-600 tabular-nums">{{ elapsedMin(sx.started_at) }}</p>
                                            </div>
                                        </div>
                                        <!-- 유휴 ( 12-04 ) : 유휴 중이면 시작 시각 · 경과 / 지금까지 넣은 유휴 합 -->
                                        <div v-if="sx.idle_started_at || sx.idle_min" class="mx-3 mb-2 px-2 py-1 rounded text-xs flex items-center gap-2"
                                            :class="sx.idle_started_at ? 'bg-amber-50 text-amber-800' : 'bg-gray-50 text-gray-500'">
                                            <template v-if="sx.idle_started_at">
                                                <span class="inline-block w-1.5 h-1.5 rounded-full bg-amber-500 animate-pulse"></span>
                                                <span class="font-semibold">유휴 중 {{ elapsedMin(sx.idle_started_at) }}</span>
                                                <span class="tabular-nums text-amber-700/80">{{ sx.idle_started_at.slice(11) }} ~</span>
                                            </template>
                                            <span v-if="sx.idle_min" class="ml-auto tabular-nums">유휴 합 {{ minText(sx.idle_min) }}</span>
                                        </div>
                                        <div v-if="sx.can_handle && canWrite" class="mt-auto px-3 pb-2.5 flex gap-1.5">
                                            <BaseButton v-if="sx.idle_started_at" size="sm" variant="secondary" class="flex-1 !bg-amber-500 !text-white !border-amber-500 hover:!bg-amber-600" :disabled="busy" title="유휴를 끝내고 기록합니다 ( 사유 기타 )" @click="idleStop(sx)">유휴 중지</BaseButton>
                                            <BaseButton v-else size="sm" variant="secondary" class="flex-1 !bg-amber-200 !text-amber-900 !border-amber-200 hover:!bg-amber-300" :disabled="busy || !canRun" title="지금부터 유휴 시간을 잽니다 — [유휴 중지] 를 누르면 유휴( 사유 기타 )로 넣습니다" @click="idleStart(sx)">유휴 시작</BaseButton>
                                            <BaseButton size="sm" variant="primary" class="flex-1" :disabled="busy || !canRun" @click="endSession(sx)">작업 종료</BaseButton>
                                            <BaseButton size="sm" variant="secondary" :disabled="busy" @click="cancelSession(sx)">취소</BaseButton>
                                        </div>
                                        <p v-else class="mt-auto px-3 pb-2.5 text-[11px] text-gray-400">시작한 사람 · 작업자 · 관리자만 종료할 수 있습니다.</p>
                                    </div>
                                </div>
                            </section>

                            <!-- 생산 : 실적 이력 ( 11-30 개편 ) — 오래된 것부터 · # 순번 · 작업 시간 한 줄 [수정] · 소요 · 양품( + 불량 · 입고 ) · 누적 진행 막대 · 실적 LOT · 설비 · 작업자 -->
                            <section v-if="kind === 'RUN'">
                                <div class="mb-1 flex items-baseline gap-2 text-xs font-semibold text-gray-500">
                                    실적 이력 <span class="font-normal text-gray-400">{{ op.runs.length }}건</span>
                                    <span v-if="op.runs.length" class="font-normal">· 양품 합 <b class="text-blue-700">{{ fmtNum(runSum.qty) }}</b><template v-if="runSum.defect > 0"> · 불량 <b class="text-red-600">{{ fmtNum(runSum.defect) }}</b></template></span>
                                    <span v-if="op.runs.length" class="ml-auto font-normal text-gray-400">줄을 눌러 고른 뒤 위 [유휴] 로 유휴 시간을 넣습니다.</span>
                                </div>
                                <div class="border rounded overflow-auto">
                                    <table class="line-table-cols run-tbl w-full table-fixed text-xs" :class="runLot ? 'min-w-[1100px]' : 'min-w-[860px]'">
                                        <!-- # · 작업 시간( 한 줄 ) · 소요 · 양품 · 누적 진행 · [실적 LOT = 남는 폭] · 설비 · 작업자( LOT 없으면 남는 폭 ) · 비고 / 취소 -->
                                        <colgroup>
                                            <col class="w-10">
                                            <col class="w-64">
                                            <col class="w-28">
                                            <col class="w-24">
                                            <!-- <col class="w-48"> -->
                                            <col v-if="runLot">
                                            <col :class="runLot ? 'w-40' : ''">
                                            <col class="w-32">
                                        </colgroup>
                                        <thead class="text-gray-500 bg-gray-50">
                                            <tr>
                                                <th class="text-center">#</th>
                                                <th class="text-left">작업 시간</th>
                                                <th class="text-right">소요</th>
                                                <th class="text-right">양품</th>
                                                <!-- <th class="text-left">누적 진행</th> -->
                                                <th v-if="runLot" class="text-left">실적 LOT</th>
                                                <th class="text-left">설비 · 작업자</th>
                                                <th></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr v-if="!op.runs.length"><td :colspan="runLot ? 8 : 7" class="py-4 text-center text-gray-400">실적이 없습니다. {{ ctx.start_stop ? '[작업 시작] 후 [작업 종료] 로 넣으세요.' : '[실적 등록] 으로 넣으세요.' }}</td></tr>
                                            <tr v-for="r in runRows" :key="r.run_idx" class="border-t align-top cursor-pointer"
                                                :class="r.run_idx === selRunIdx ? 'bg-blue-50 shadow-[inset_3px_0_0_#3b82f6]' : 'even:bg-gray-50/70 hover:bg-gray-100/70'" data-run-row @click="toggleRunSel(r, $event)">
                                                <td class="text-center text-gray-400 tabular-nums">{{ r.no }}</td>
                                                <td class="whitespace-nowrap" :title="runTimeText(r.started_at, r.worked_at)">
                                                    <InlineDateEdit :display="runTimeText(r.started_at, r.worked_at)" label="작업 시간" :target="`${op.name} · ${r.no}번째 실적 · 양품 ${fmtNum(r.qty)}`"
                                                        :fields="[{ key: 'started_at', label: '작업 시작', mode: 'datetime', value: r.started_at ?? '', required: false }, { key: 'worked_at', label: '작업 종료', mode: 'datetime', value: r.worked_at ?? '' }]"
                                                        :url="route('production.opResult.run.editDate')" :payload="{ run_idx: r.run_idx }" :warning="runDateWarning(r)" :can-edit="canEditRunDate(r)" @saved="refresh()" />
                                                </td>
                                                <td class="text-right whitespace-nowrap tabular-nums text-gray-500" :title="r.idle_min ? `총 ${r.durAll} − 유휴 ${minText(r.idle_min)}` : '작업 시작 ~ 종료'">
                                                    {{ r.dur || '—' }}
                                                    <span v-if="r.idle_min" class="block text-[11px] text-amber-700">유휴 {{ minText(r.idle_min) }}</span>
                                                </td>
                                                <td class="text-right whitespace-nowrap">
                                                    <span class="qty font-semibold text-blue-700 tabular-nums">+{{ fmtNum(r.qty) }}</span>
                                                    <span v-if="r.defect_qty > 0" class="ml-1 text-red-600" title="이 실적에 넣은 불량 ( 양품에 들어가지 않음 )">불량 {{ fmtNum(r.defect_qty) }}</span>
                                                    <span v-if="r.received" class="ml-1 px-1 rounded bg-blue-50 text-blue-700" title="이 실적 수량만큼 제품 입고">입고</span>
                                                </td>
                                                <!-- <td class="whitespace-nowrap" :title="r.pct === null ? '누적 양품' : `누적 양품 ${fmtNum(r.acc)} / 기준 ${fmtNum(op.base_qty)}`">
                                                    <div class="flex items-center gap-2">
                                                        <div v-if="r.pct !== null" class="w-24 h-3 shrink-0 rounded-full bg-gray-200 overflow-hidden">
                                                            <div class="h-full rounded-full" :class="r.pct >= 100 ? 'bg-green-500' : 'bg-blue-500'" :style="{ width: `${r.pct}%` }"></div>
                                                        </div>
                                                        <span class="tabular-nums text-gray-600"><b class="text-gray-800">{{ fmtNum(r.acc) }}</b><template v-if="r.pct !== null"> / {{ fmtNum(op.base_qty) }}</template></span>
                                                    </div>
                                                </td> -->
                                                <td v-if="runLot">
                                                    <div class="flex items-center gap-1">
                                                        <span class="truncate font-medium text-gray-700" :title="r.lot_no ?? ''">{{ r.lot_no ?? '—' }}</span>
                                                        <button v-if="canWrite && r.lot_no" type="button" class="shrink-0 text-[11px] text-blue-600 hover:underline" :disabled="busy" @click="openAddInput(r)">+ 연결</button>
                                                    </div>
                                                    <div v-if="r.inputs?.length" class="mt-0.5 flex flex-wrap gap-1">
                                                        <span v-for="x in r.inputs" :key="x.run_input_idx" class="inline-flex items-center gap-1 px-1 rounded text-[11px]"
                                                            :class="x.input_type === 'MATERIAL' ? 'bg-amber-50 text-amber-800' : 'bg-gray-100 text-gray-600'">
                                                            ← {{ x.lot_no }}<template v-if="x.qty"> {{ fmtNum(x.qty) }}</template>
                                                            <button v-if="canWrite" type="button" class="text-gray-400 hover:text-red-500" :disabled="busy" title="연결 해제" @click="cancelInput(x)">✕</button>
                                                        </span>
                                                    </div>
                                                </td>
                                                <td class="whitespace-nowrap">
                                                    <p class="truncate" :title="`${r.equipment_name ?? '설비 없음'} · ${r.operator}`"><span :class="r.equipment_name ? '' : 'text-gray-400'">{{ r.equipment_name ?? '—' }}</span> · {{ r.operator }}</p>
                                                    <p v-if="r.is_proxy" class="truncate text-[11px] text-gray-400">입력 : {{ r.creator }}</p>
                                                </td>
                                                <td class="text-right whitespace-nowrap">
                                                    <button v-if="r.remark" type="button" class="text-gray-500 hover:text-blue-600" :title="r.remark" @click="showAlert('비고', r.remark, 'info')">비고</button>                                                    <button v-if="canDelete && op.status !== 'DONE'" type="button" class="ml-2 text-gray-400 hover:text-red-500" :disabled="busy" @click="cancelRun(r)">취소</button>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </section>

                            <!-- 외주 : 외주 이력 ( 출고 건마다 출고 중 · 일부 입고 · 입고 완료 ) -->
                            <!-- 외주 발주 ( 12-14 ) — 이 공정의 발주 줄 · 납기 지나면 빨강 -->
                            <section v-if="subcon">
                                <div class="mb-1 text-xs font-semibold text-gray-500">외주 발주 <span class="font-normal text-gray-400">{{ subcon.orders.length }}</span></div>
                                <p v-if="!subcon.orders.length" class="text-xs text-gray-400">발주 없이 출고한 공정입니다.</p>
                                <div v-for="o in subcon.orders" :key="o.order_no" class="mb-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 px-3 py-2 rounded border border-purple-100 bg-purple-50/40 text-xs">
                                    <span class="font-semibold text-gray-800">{{ o.order_no }}</span>
                                    <span class="text-gray-700">{{ o.partner_name || '—' }}</span>
                                    <span class="text-gray-500">수량 <b class="text-gray-800">{{ fmtNum(o.qty) }}</b></span>
                                    <span class="text-gray-500">단가 <b class="text-gray-800">{{ fmtNum(o.unit_price, 0) }}</b></span>
                                    <span class="text-gray-500">금액 <b class="text-gray-800">{{ fmtNum(o.amount, 0) }}</b></span>
                                    <span class="text-gray-500">납기 <b :class="isLate(o) ? 'text-red-600' : 'text-gray-800'">{{ o.due_date || '—' }}</b><span v-if="isLate(o)" class="ml-1 text-red-600">지남</span></span>
                                    <span class="ml-auto px-1.5 py-0.5 rounded" :class="ORDER_STATUS[o.status]?.cls">{{ ORDER_STATUS[o.status]?.label ?? o.status }}</span>
                                </div>
                            </section>

                            <section v-if="kind === 'SUBCON'">
                                <div class="mb-1 text-xs font-semibold text-gray-500">외주 이력 <span class="font-normal text-gray-400">{{ subconIssues.length }}</span></div>
                                <p v-if="!urls.receipt" class="text-xs text-gray-400">외주 입고 조회 권한이 없어 이력을 볼 수 없습니다.</p>
                                <div v-else class="border rounded overflow-auto">
                                    <table class="line-table-cols w-full table-fixed text-xs min-w-[720px]">
                                        <colgroup><col class="w-32"><col class="w-32"><col><col class="w-20"><col class="w-20"><col class="w-24"><col class="w-20"><col class="w-24"><col v-if="actCol" class="w-24"></colgroup>
                                        <thead class="text-gray-500 bg-gray-50"><tr>
                                            <th class="px-2 py-1.5 text-left">출고 번호</th><th class="px-2 py-1.5">출고 일시</th><th class="px-2 py-1.5 text-left">외주처</th>
                                            <th class="px-2 py-1.5 text-right">출고</th><th class="px-2 py-1.5 text-right">입고</th><th class="px-2 py-1.5 text-right">합격 / 불량</th><th class="px-2 py-1.5 text-right">남음</th><th class="px-2 py-1.5">상태</th><th v-if="actCol"></th>
                                        </tr></thead>
                                        <tbody>
                                            <tr v-if="subconLoading"><td :colspan="actCol ? 9 : 8" class="py-4 text-center text-gray-400">불러오는 중…</td></tr>
                                            <tr v-else-if="!subconIssues.length"><td :colspan="actCol ? 9 : 8" class="py-4 text-center text-gray-400">외주 출고 건이 없습니다. [외주 출고 / 입고] 로 내보내세요.</td></tr>
                                            <template v-for="s in subconIssues" :key="s.subcon_issue_idx">
                                            <tr class="border-t" :class="[s.is_canceled ? 'text-gray-400 line-through' : '', receiptsOf(s).length ? 'cursor-pointer hover:bg-blue-50' : '']" @click="toggleReceipts(s)">
                                                <td class="px-2 py-1.5 truncate">
                                                    <ChevronRightIcon v-if="receiptsOf(s).length" class="inline w-3 h-3 -mt-0.5 mr-1 text-gray-400 transition-transform" :class="receiptOpen.has(s.subcon_issue_idx) ? 'rotate-90' : ''" />{{ s.issue_no }}
                                                </td>
                                                <td class="px-2 py-1.5 text-center tabular-nums">{{ s.issued_at }}</td>
                                                <td class="px-2 py-1.5 truncate" :title="s.partner_name">{{ s.partner_name }}</td>
                                                <td class="px-2 py-1.5 text-right">{{ fmtNum(s.qty) }}</td>
                                                <td class="px-2 py-1.5 text-right">{{ fmtNum(s.received_qty) }}</td>
                                                <td class="px-2 py-1.5 text-right">{{ fmtNum(s.passed_qty) }} / <span :class="s.failed_qty ? 'text-red-600' : ''">{{ fmtNum(s.failed_qty) }}</span></td>
                                                <td class="px-2 py-1.5 text-right font-semibold">{{ fmtNum(s.left_qty) }}</td>
                                                <td class="px-2 py-1.5 text-center"><span class="inline-block px-1.5 py-0.5 rounded no-underline" :class="subconState(s).cls">{{ subconState(s).label }}</span></td>
                                                <!-- 출고 취소 ( 12-14 ) — 외주 출고 삭제 권한 · 입고가 없을 때만 -->
                                                <td v-if="actCol" class="px-2 py-1 text-center no-underline">
                                                    <button v-if="urls.cancel && canCancelIssue(s)" type="button" class="text-gray-400 hover:text-red-500 disabled:opacity-50" :disabled="cancellingIssue" @click.stop="cancelIssue(s)">출고 취소</button>
                                                </td>
                                            </tr>
                                            <!-- 입고 내역 ( 12-14 ) — 출고 한 건을 나눠 받은 것 · 12-30 위 열에 맞춰 한 건 = 한 줄 ( 번호 · 일시 · 비고 · 입고 · 합격 / 불량 · 상태 · 검사 ) -->
                                            <template v-if="receiptOpen.has(s.subcon_issue_idx)">
                                            <tr v-for="r in receiptsOf(s)" :key="r.receipt_no" class="bg-gray-50/70" :class="r.status === 'CANCELED' ? 'text-gray-400 line-through' : 'text-gray-700'">
                                                <td class="pl-6 pr-2 py-1 truncate" :title="r.receipt_no">{{ r.receipt_no }}</td>
                                                <td class="px-2 py-1 text-center tabular-nums">{{ r.received_at }}</td>
                                                <td class="px-2 py-1 truncate text-gray-500" :title="r.remark">{{ r.remark || '' }}</td>
                                                <td></td>
                                                <td class="px-2 py-1 text-right font-semibold">{{ fmtNum(r.qty) }}</td>
                                                <td class="px-2 py-1 text-right">{{ r.pass_qty === null ? '—' : fmtNum(r.pass_qty) }} / <span :class="r.fail_qty ? 'text-red-600' : ''">{{ r.fail_qty === null ? '—' : fmtNum(r.fail_qty) }}</span></td>
                                                <td></td>
                                                <td class="px-2 py-1 text-center"><span class="inline-block px-1.5 py-0.5 rounded no-underline" :class="RECEIPT_STATUS[r.status]?.cls">{{ RECEIPT_STATUS[r.status]?.label ?? r.status }}</span></td>
                                                <!-- 검사 대기 → [검사] ( 12-14 · 외주 검사 사용 + 품질검사 쓰기 권한 ) -->
                                                <td v-if="actCol" class="px-2 py-1 text-center no-underline">
                                                    <BaseButton v-if="urls.inspect && r.status === 'WAIT' && !s.is_canceled" size="sm" variant="primary" :disabled="inspecting" @click.stop="inspectReceipt(r)">검사</BaseButton>
                                                </td>
                                            </tr>
                                            </template>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                            </section>
                        </div>
                    </template>
                </div>
            </div>
        </template>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, onUnmounted, watch, getCurrentInstance } from 'vue';
import { route } from 'ziggy-js';
import Swal from 'sweetalert2';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import WarehouseSelect from '@core/Components/Common/WarehouseSelect.vue';
import WoFlowPreview from '@core/Components/Production/WoFlowPreview.vue';
import InlineDateEdit from '@core/Components/Common/InlineDateEdit.vue';
import MaterialIssuePanel from '@core/Components/Production/MaterialIssuePanel.vue';
import RunInputPickModal from '@core/Components/Production/RunInputPickModal.vue';
import ProcessInspectionForm from '@core/Components/Quality/ProcessInspectionForm.vue';
import OpRunFormModal from '@core/Components/Production/OpRunFormModal.vue';
import OpRunSimpleModal from '@core/Components/Production/OpRunSimpleModal.vue';
import OpSessionStartModal from '@core/Components/Production/OpSessionStartModal.vue';
import OpSessionPickModal from '@core/Components/Production/OpSessionPickModal.vue';
import { pushScanHandler } from '@core/Composables/useScanner';
import RunIdleModal from '@core/Components/Production/RunIdleModal.vue';
import SubconOpModal from '@core/Components/Outsourcing/SubconOpModal.vue';
import RepairWipModal from '@core/Components/Production/RepairWipModal.vue';
import { subconState, loadSubconIssues, openSubconInspection, canCancelIssue, cancelSubconIssue } from '@core/Components/Outsourcing/subconOpState';
import { woStatusLabel, woStatusColor } from '@core/Components/Production/productionCodes';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';
import { fmtNum, runTimeText } from '@core/Utils/format';
import { ChevronRightIcon } from '@heroicons/vue/24/outline';

const props = defineProps({
    woIdx:      { type: Number,   required: true },
    ctx:        { type: Object,   default: () => ({}) }, // opResult.formData
    canWrite:   { type: Boolean,  default: false },
    canDelete:  { type: Boolean,  default: false },
    onChanged:  { type: Function, default: null },       // 목록 다시 읽기
    focusOpIdx: { type: Number,   default: null },       // 처음 고를 공정 ( 11-26 · 공정 QR 스캔 )
    openRun:    { type: Boolean,  default: false },      // 그 공정의 실적 등록 창까지 연다
    scanAct:    { type: String,   default: null },       // 'start' · 'end' — 공정흐름표 시작 · 종료 코드 ( 12-01 )
    readOnly:   { type: Boolean,  default: false },      // 보기 전용 ( 12-30 · 외주 이력관리 ) — canWrite · canDelete 끔 + 외주 출고 · 입고 · 취소 · 검사 단추도 숨김
});
let focusDone = false;
const { showFlash } = useToast();
const modalStore = useModalStore();

const ISSUE_ROUTES = {
    extraAdd: 'production.opResult.issueExtraAdd', extraRemove: 'production.opResult.issueExtraRemove',
    scan: 'production.opResult.issueScan',
    plan: 'production.opResult.issuePlan', history: 'production.opResult.issueHistory',
    save: 'production.opResult.issueSave', cancel: 'production.opResult.issueCancel',
    returnPlan: 'production.opResult.returnPlan', returnSave: 'production.opResult.returnSave', returnCancel: 'production.opResult.returnCancel',
    leftoverSave: 'production.opResult.leftoverSave', leftoverCancel: 'production.opResult.leftoverCancel',
    editDate: 'production.opResult.issue.editDate',
};
// 보기 전용 ( 12-30 ) : receipt 는 외주 이력 조회 권한으로도 쓰므로 남기고 [외주 출고 / 입고] 단추만 숨긴다 · 검사 · 출고 취소는 끈다
const actCol = computed(() => urls.value.cancel || urls.value.inspect);   // 외주 이력 끝 열 ( 출고 취소 · 입고 검사 단추 )
const urls = computed(() => ({ issue: props.ctx.subcon_issue_url ?? null, receipt: props.ctx.subcon_receipt_url ?? null,
    inspect: !props.readOnly && !!props.ctx.subcon_inspect, cancel: !props.readOnly && !!props.ctx.subcon_cancel }));

// ---- 공정 종류 ----
const kindOf = (o) => o.is_rm_out ? 'RM_OUT' : o.is_subcon ? 'SUBCON' : o.is_inspection ? 'INSP' : o.is_qty ? 'RUN' : 'ETC';
const KIND_LABEL = { RM_OUT: '자재 출고', SUBCON: '외주', INSP: '검사', RUN: '생산', ETC: '완료만' };
const KIND_CLASS = { RM_OUT: 'bg-amber-50 text-amber-700', SUBCON: 'bg-purple-50 text-purple-700', INSP: 'bg-green-50 text-green-700', RUN: 'bg-blue-50 text-blue-700', ETC: 'bg-gray-100 text-gray-500' };
const IFL_CLASS  = { PASS: 'bg-green-50 text-green-700', FAIL: 'bg-red-50 text-red-600' };

// ---- 불러오기 ----
const line        = ref(null);
const loading     = ref(false);
const busy        = ref(false);
const selectedIdx = ref(null);
const op      = computed(() => line.value?.ops.find(o => o.work_order_op_idx === selectedIdx.value) ?? null);
const kind    = computed(() => op.value ? kindOf(op.value) : '');
const runLot  = computed(() => line.value?.lot_mode === 'RUN');
const leftQty = computed(() => Math.max(0, Number(op.value?.base_qty ?? 0) - Number(op.value?.qty ?? 0)));

// ---- 검사 · 외주 공정 오른쪽 ( 12-14 ) ----
const subcon   = computed(() => kind.value === 'SUBCON' ? (op.value?.subcon ?? null) : null);   // 외주 화면 권한이 없으면 null → 예전 카드
const inspRows = computed(() => op.value?.insp_history ?? []);
const INSP_RESULT    = { PASS: { label: '합격', cls: 'bg-green-50 text-green-700' }, PARTIAL: { label: '일부 합격', cls: 'bg-amber-50 text-amber-700' }, FAIL: { label: '불합격', cls: 'bg-red-50 text-red-700' } };
const ORDER_STATUS   = { ORDERED: { label: '발주', cls: 'bg-gray-100 text-gray-600' }, RUN: { label: '진행', cls: 'bg-blue-50 text-blue-700' }, DONE: { label: '완료', cls: 'bg-green-50 text-green-700' } };
const RECEIPT_STATUS = { WAIT: { label: '검사 대기', cls: 'bg-amber-50 text-amber-700' }, DONE: { label: '입고 완료', cls: 'bg-green-50 text-green-700' }, CANCELED: { label: '취소', cls: 'bg-red-50 text-red-600' } };
const defectText = (list) => (list ?? []).map(d => `${d.name} ${fmtNum(d.qty)}`).join(' · ');
const todayStr   = () => new Date().toLocaleDateString('sv');   // YYYY-MM-DD ( 현지 )
const isLate     = (o) => !!o.due_date && o.status !== 'DONE' && op.value?.status !== 'DONE' && o.due_date < todayStr();
const receiptsOf = (s) => subcon.value?.receipts?.[s.subcon_issue_idx] ?? [];
const receiptOpen = ref(new Set());   // 입고 내역을 펼친 출고
function toggleReceipts(s) {
    if (!receiptsOf(s).length) return;
    const next = new Set(receiptOpen.value);
    next.has(s.subcon_issue_idx) ? next.delete(s.subcon_issue_idx) : next.add(s.subcon_issue_idx);
    receiptOpen.value = next;
}
watch(selectedIdx, () => { receiptOpen.value = new Set(); });
// 검사 대기 입고 → 외주 품질검사 창 ( 12-14 ) — 검사완료하면 합격분이 실적으로 → 다시 읽기
// [출고 취소] ( 12-14 ) — 입고가 없는 출고만 · 취소하면 앞 공정으로 수량이 돌아간다 → 다시 읽기
const cancellingIssue = ref(false);
async function cancelIssue(s) {
    cancellingIssue.value = true;
    try {
        if (await cancelSubconIssue(s, showFlash)) { loadDetail(); loadSubcon(); }
    } finally {
        cancellingIssue.value = false;
    }
}
const inspecting = ref(false);
async function inspectReceipt(r) {
    inspecting.value = true;
    try {
        const ok = await openSubconInspection(modalStore, { woNo: line.value.wo_no, opIdx: op.value.work_order_op_idx, receiptIdx: r.subcon_receipt_idx },
            (msg) => { showFlash(msg); loadDetail(); loadSubcon(); });
        if (!ok) { showFlash('이미 검사했거나 취소된 입고입니다. 새로고침합니다.', true); loadDetail(); loadSubcon(); }
    } catch (e) {
        showFlash(e.response?.status === 403 ? '외주 품질검사 권한이 없습니다.' : '검사 창을 열지 못했습니다.', true);
    } finally {
        inspecting.value = false;
    }
}
// 진행 중 작업은 내 것만 ( 12-03 · 내가 시작했거나 작업자가 나 — 건수 · 카드 · 종료 코드 고르기 모두 )
//   관리자는 다른 사람 작업도 ( 서버 can_handle = 시작한 사람 · 그 작업자 · 관리자 → 일반 사용자는 mine 과 같다 )
const mySessions = (o) => (o?.sessions ?? []).filter(x => x.mine || x.can_handle);
const canRun  = computed(() => !!op.value && props.canWrite && op.value.is_qty && !op.value.is_subcon && op.value.status !== 'DONE' && line.value?.status !== 'DONE' && !op.value.block);
// ---- 실적 이력 줄 ( 11-30 ) — op.runs 는 작업 종료 순( 오래된 것부터 ) · 순번 · 누적 양품 · 기준 대비 % · 소요 시간 ----
const runRows = computed(() => {
    const base = op.value?.base_qty === null || op.value?.base_qty === undefined ? null : Number(op.value.base_qty);
    let acc = 0;
    return (op.value?.runs ?? []).map((r, i) => {
        acc += Number(r.qty) || 0;
        // 소요 = ( 종료 − 시작 ) − 유휴 ( 12-01 )
        const all = minutesOf(r.started_at, r.worked_at);
        return { ...r, no: i + 1, acc, pct: base > 0 ? Math.min(100, acc / base * 100) : null,
            durAll: all === null ? '' : minText(all), dur: all === null ? '' : minText(Math.max(0, all - (r.idle_min || 0))) };
    });
});
// 고른 실적 ( 12-01 · 위 [유휴] 대상 ) — 공정을 바꾸면 비움 · 다시 불러와도 남아 있으면 유지
const selRunIdx = ref(null);
const selRun = computed(() => runRows.value.find(r => r.run_idx === selRunIdx.value) ?? null);
watch(selectedIdx, () => { selRunIdx.value = null; });
// 같은 줄을 다시 누르면 풀림 · 줄 안의 단추( 수정 · 연결 · 취소 … )는 고르기만
function toggleRunSel(r, e) {
    const onControl = e.target.closest('button, a, input, select');
    selRunIdx.value = (!onControl && selRunIdx.value === r.run_idx) ? null : r.run_idx;
}
// 실적 이력 줄 · [유휴] 단추 밖을 누르면 풀림
function clearRunSel(e) {
    if (selRunIdx.value === null || e.target.closest('[data-run-row], [data-keep-run-sel]')) return;
    selRunIdx.value = null;
}
const runSum = computed(() => (op.value?.runs ?? []).reduce((s, r) => ({ qty: s.qty + (Number(r.qty) || 0), defect: s.defect + (Number(r.defect_qty) || 0) }), { qty: 0, defect: 0 }));
const minutesOf = (from, to) => {
    if (!from || !to) return null;
    const m = Math.round((new Date(to.replace(' ', 'T')) - new Date(from.replace(' ', 'T'))) / 60000);
    return m >= 0 ? m : null;
};
const minText = (m) => {
    const d = Math.floor(m / 1440), h = Math.floor((m % 1440) / 60), mm = m % 60;
    return d ? `${d}일 ${h}시간` : h ? (mm ? `${h}시간 ${mm}분` : `${h}시간`) : `${mm}분`;
};
function durText(from, to) {
    if (!from || !to) return '';
    const m = Math.round((new Date(to.replace(' ', 'T')) - new Date(from.replace(' ', 'T'))) / 60000);
    if (!(m >= 0)) return '';
    const d = Math.floor(m / 1440), h = Math.floor((m % 1440) / 60), mm = m % 60;
    return d ? `${d}일 ${h}시간` : h ? (mm ? `${h}시간 ${mm}분` : `${h}시간`) : `${mm}분`;
}

const canComplete = computed(() => !!op.value && props.canWrite && op.value.status !== 'DONE' && line.value?.status !== 'DONE' && !(op.value.is_inspection && line.value?.quality_on));

async function loadDetail() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('production.opResult.show', props.woIdx));
        line.value = data.line;
        // 공정 QR 스캔으로 들어왔으면 그 공정 ( 한 번만 )
        if (!focusDone && props.focusOpIdx && line.value.ops.some(o => o.work_order_op_idx === props.focusOpIdx)) selectedIdx.value = props.focusOpIdx;
        if (!line.value.ops.some(o => o.work_order_op_idx === selectedIdx.value)) {
            selectedIdx.value = (line.value.ops.find(o => o.status !== 'DONE') ?? line.value.ops[0])?.work_order_op_idx ?? null;
        }
        if (!focusDone && props.focusOpIdx) {
            focusDone = true;
            if (props.openRun) openRunByScan(props.focusOpIdx, props.scanAct);
        }
    } catch (e) {
        showFlash(e.response?.status === 404 ? '작업지시를 찾을 수 없습니다.' : '작업지시를 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
async function refresh() {
    await loadDetail();
    props.onChanged?.();
    if (kind.value === 'SUBCON') loadSubcon();
}
function pick(o) { selectedIdx.value = o.work_order_op_idx; }

// ---- 외주 이력 ----
const subconIssues  = ref([]);
const subconLoading = ref(false);
async function loadSubcon() {
    if (!urls.value.receipt || !op.value) return;
    subconLoading.value = true;
    try { subconIssues.value = await loadSubconIssues(line.value.wo_no, op.value.work_order_op_idx); }
    catch (e) { subconIssues.value = []; }
    finally { subconLoading.value = false; }
}
watch(() => [selectedIdx.value, kind.value], () => { subconIssues.value = []; if (kind.value === 'SUBCON') loadSubcon(); });

// ---- 모달들 ----
const okMsg = (base, warnings = []) => warnings.length ? `${base}\n⚠ ${warnings.join('\n⚠ ')}` : base;
const failMsg = (e) => {
    const s = e.response?.status;
    return s === 422 ? Object.values(e.response.data.errors ?? {}).flat().join('\n') : s === 403 ? '권한이 없습니다.' : '처리하지 못했습니다.';
};
// 실적 등록 — 시스템 설정 production.op_run_simple( 11-30 ) : 켜면 단순 화면( 키오스크 · 제목 = 품목 - 공정 ) / 끄면 지금 화면
//   session ( 12-01 ) : 진행 중 작업의 [종료] — 시작 시각 · 설비 · 작업자가 채워진 실적 등록 창 · 저장하면 그 작업이 종료된다
function openRunForm(session = null) {
    const simple = !!props.ctx.run_simple;
    modalStore.open(simple ? OpRunSimpleModal : OpRunFormModal, {
        modalTitle: simple ? `${line.value.item_label} - ${op.value.name}` : `${session ? '작업 종료' : '실적 등록'} [ ${line.value.wo_no} · ${op.value.name} ]`,
        line: line.value, op: op.value, ctx: props.ctx, session,
        onDone: (text, warnings) => { showFlash(okMsg(text, warnings)); refresh(); },
    }, { size: simple ? 'lg' : 'md', closeOnClickOutside: false });
}
// ---- 작업 시작 / 종료 · 유휴 ( 12-01 ) ----
function openStart() {
    modalStore.open(OpSessionStartModal, {
        modalTitle: `작업 시작 [ ${line.value.wo_no} · ${op.value.name} ]`, op: op.value, ctx: props.ctx,
        onDone: () => { showFlash(`${op.value.name} 작업을 시작했습니다.`); refresh(); },
    }, { size: 'md', closeOnClickOutside: false });
}
// 시작 코드 바로 시작 ( 12-01 · 설정 production.op_scan_start_instant ) — 설비 = 그 공정 설비 · 작업자 = 나 · 시각 = 지금 ( 서버 기본 )
async function startInstant() {
    const o = op.value;
    busy.value = true; 
    try {
        await window.axios.post(route('production.opResult.session.start'), {
            work_order_op_idx: o.work_order_op_idx, equipment_idx: o.equipment_idx ?? null, operator_idx: props.ctx.me ?? null, started_at: null,
        });
        showFlash(`${o.name} 작업을 시작했습니다.`);
        refresh();
    } catch (e) {
        showFlash(failMsg(e), true);
    } finally {
        busy.value = false;
    }
}
async function cancelSession(sx) {
    const r = await showAlert('작업 시작 취소', `${sx.equipment_name ?? '설비 없음'} · ${sx.operator} · ${sx.started_at} 시작을 취소합니다.\n실적은 남지 않습니다.${sx.idle_started_at || sx.idle_min ? '\n넣은 유휴도 같이 지웁니다.' : ''}`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true;
    try {
        await window.axios.post(route('production.opResult.session.cancel'), { session_idx: sx.session_idx });
        showFlash('작업 시작을 취소했습니다.');
        refresh();
    } catch (e) {
        showFlash(failMsg(e), true);
    } finally {
        busy.value = false;
    }
}
// 진행 중 작업의 유휴 ( 12-04 ) — [유휴 시작] 시각을 서버가 갖고 있다가 [유휴 중지] 때 유휴( 사유 기타 )로 넣는다 · [작업 종료] 때 실적으로 옮김
async function sessionPost(name, sx, done) {
    busy.value = true;
    try {
        const { data } = await window.axios.post(route(name), { session_idx: sx.session_idx });
        showFlash(done(data));
        refresh();
    } catch (e) {
        showFlash(failMsg(e), true);
        refresh();   // 다른 사람이 그 사이 종료 · 중지했을 수 있다
    } finally {
        busy.value = false;
    }
}
const idleStart = (sx) => sessionPost('production.opResult.session.idleStart', sx, () => `${sx.equipment_name ?? sx.operator} 유휴를 시작했습니다.`);
const idleStop  = (sx) => sessionPost('production.opResult.session.idleStop', sx,
    (d) => `유휴 ${minText(d.minutes)} 을 넣었습니다. ( 사유 기타 · 1분이 안 되면 1분 )`);
// [작업 종료] — 유휴 중이면 알리고 실적 창 ( 저장하면 작업 종료 시각에 유휴도 끝난다 )
async function endSession(sx) {
    if (sx.idle_started_at) {
        const r = await showAlert('유휴 중', `${sx.idle_started_at.slice(11)} 부터 유휴 중입니다.\n작업을 종료하면 유휴도 작업 종료 시각에 끝냅니다.`, 'info', 'confirm');
        if (!r.isConfirmed) return;
    }
    openRunForm(sx);
}
function openIdle() {
    const r = selRun.value;
    if (!op.value.runs.length) { showAlert('유휴', props.ctx.start_stop ? '아직 실적이 없습니다.\n진행 중 작업은 카드의 [유휴 시작] · [유휴 중지] 로 유휴를 넣으세요.' : '아직 실적이 없습니다. 실적을 넣은 뒤 실적 이력에서 골라 유휴를 넣으세요.', 'info'); return; }
    if (!r) { showAlert('유휴', '실적 이력에서 유휴 시간을 넣을 실적을 먼저 고르세요.', 'info'); return; }
    if (!r.started_at) { showAlert('유휴', `${r.no}번째 실적은 작업 시작 시각이 없어 유휴를 넣을 수 없습니다.\n작업 시간을 먼저 고치세요.`, 'info'); return; }
    modalStore.open(RunIdleModal, {
        modalTitle: `유휴 시간 [ ${op.value.name} · ${r.no}번째 실적 ]`, run: r, reasons: props.ctx.idle_reasons ?? [], canWrite: props.canWrite, users: props.ctx.users ?? [], me: props.ctx.me ?? null,
        onChange: refresh,
    }, { size: 'xl', closeOnClickOutside: false });
}
// 경과 시간 ( 30초마다 다시 그림 )
const nowTick = ref(Date.now());
const tickTimer = setInterval(() => { nowTick.value = Date.now(); }, 30000);
onUnmounted(() => clearInterval(tickTimer));
const elapsedMin = (from) => minText(Math.max(0, Math.round((nowTick.value - new Date(String(from).replace(' ', 'T')).getTime()) / 60000)));

function openFlowSheet() {
    modalStore.open(WoFlowPreview, { modalTitle: `공정흐름표 [ ${line.value.wo_no} ]`, routeName: 'production.opResult.flowSheets', ids: [props.woIdx] }, { size: 'xl' });
}
// 공정 QR 스캔 → 공정 종류에 맞는 창 ( 열 수 없으면 이유만 · 11-26 )
//   생산 = 실적 등록 / 외주 = 외주 출고 · 입고 / 검사 = 공정검사 — 각 단추가 보이는 조건 그대로
//   원자재출고 = 이 창 오른쪽이 곧 출고 화면 · 완료만 공정 = 안내만
function openRunByScan(opIdx, act = null) {
    const o = op.value;
    if (!o || o.work_order_op_idx !== opIdx) return;
    if (kind.value === 'SUBCON') {
        if (urls.value.issue || urls.value.receipt) openSubcon();
        else showFlash(`${o.name} : 외주 출고 / 입고 권한이 없습니다. 외주관리에서 처리하세요.`, true);
        return;
    }
    if (kind.value === 'INSP') {
        if (line.value?.quality_on) openInspection(o);
        else showFlash(`${o.name} 은( 는 ) 검사 공정입니다. 품질 모듈이 꺼져 있어 [완료] 로 처리합니다.`);
        return;
    }
    if (kind.value !== 'RUN') { showFlash(`${o.name} 은( 는 ) ${KIND_LABEL[kind.value]} 공정입니다. 이 창에서 처리하세요.`); return; }
    if (canRun.value) {
        // 작업 시작 / 종료 ( 12-01 )
        //   시작 코드( -S ) : 작업 시작 창 · 설정 production.op_scan_start_instant 켜면 창 없이 바로
        //   종료 코드( -E ) : 진행 중 작업( 내 것 · 관리자는 전부 ) 1 = 바로 종료 창 · 여럿 = 고르는 창( 12-03 ) · 0 = 안내만 ( 절대 시작하지 않음 )
        //   예전 코드( OP-{idx} ) : 내 진행 중이 없으면 시작 · 있으면 종료 코드와 같게
        //   설정이 꺼져 있으면 어느 코드든 실적 등록 창
        if (props.ctx.start_stop) {
            if (act === 'start') { props.ctx.scan_start_instant ? startInstant() : openStart(); return; }
            const can = mySessions(o).filter(x => x.can_handle);
            if (act !== 'end' && !can.some(x => x.mine)) { openStart(); return; }
            if (can.length === 1) endSession(can[0]);
            else if (can.length > 1) pickSessionToEnd(can);
            else showFlash(`${o.name} : 종료할 진행 중 작업이 없습니다. 먼저 시작 코드를 찍으세요.`, true);
            return;
        }
        openRunForm();
        return;
    }
    showFlash(!props.canWrite ? '실적 등록 권한이 없습니다.'
        : o.status === 'DONE' || line.value?.status === 'DONE' ? `${o.name} 은( 는 ) 완료된 공정입니다.`
        : o.block ? `${o.name} : ${o.block}` : `${o.name} 은( 는 ) 지금 실적을 넣을 수 없습니다.`, true);
}
// 종료할 작업 고르기 ( 12-03 ) — 종료 코드를 찍었는데 종료할 수 있는 진행 중 작업이 여럿일 때
function pickSessionToEnd(list) {
    modalStore.open(OpSessionPickModal, {
        modalTitle: `종료할 작업 [ ${line.value.wo_no} · ${op.value.name} ]`, sessions: list,
        onPick: (sx) => endSession(sx),
    }, { size: 'md' });
}

// 이 창이 떠 있을 때 찍은 공정흐름표 코드 ( 12-03 ) — 화면을 다시 열지 않고 이 창에서 바로 시작 · 종료
//   이 지시의 공정 코드( OP-{idx} · -S · -E · …/go/op/… )만 · 다른 지시 · 다른 코드는 원래대로( 서버 풀이 → 이동 )
//   이 지시 번호를 찍으면 「이미 열려 있음」 안내만
//   위에 다른 창( 실적 등록 · 작업 시작 … )이 떠 있으면 막고 안내 ( 쓰던 내용이 날아가지 않게 )
const selfType = getCurrentInstance()?.type;
const isMe = (m) => !!m && (m.component?.value ?? m.component) === selfType && m.props?.woIdx === props.woIdx;
const isTopModal = () => isMe(modalStore.top);
const decode = (s) => { try { return decodeURIComponent(s); } catch { return s; } };
let lastScan = { code: '', at: 0 };
async function onScan(raw) {
    if (!line.value) return false;
    let code = raw;
    const url = raw.match(/\/go\/op\/([^/?#\s]+)/i);
    if (url) code = `OP-${decode(url[1])}`;
    const m = code.match(/^OP-(\d+)(?:-([SE]))?$/i);
    const mineWo = !m && (code === line.value.wo_no || decode(raw.match(/\/go\/wo\/([^/?#\s]+)/i)?.[1] ?? '') === line.value.wo_no);
    if (!mineWo && !(m && line.value.ops.some(o => o.work_order_op_idx === Number(m[1])))) return false;
    if (lastScan.code === code && Date.now() - lastScan.at < 2000) return true;   // 같은 코드 연달아
    lastScan = { code, at: Date.now() };
    if (!modalStore.top) modalStore.restore(modalStore.modals.find(m => m.min && isMe(m))?.min);   // 최소화해 둔 창이면 올린다 ( 12-07 )
    if (!isTopModal()) { showFlash('열려 있는 창을 먼저 닫고 찍으세요.', true); return true; }
    if (mineWo) { showFlash(`${line.value.wo_no} : 이미 열려 있습니다.`); return true; }
    if (busy.value || loading.value) return true;
    const opIdx = Number(m[1]);
    const act = { S: 'start', E: 'end' }[(m[2] ?? '').toUpperCase()] ?? null;
    selectedIdx.value = opIdx;
    await loadDetail();   // 진행 중 작업 · 실적을 새로 ( 다른 사람이 그 사이 시작 · 종료했을 수 있다 )
    if (op.value?.work_order_op_idx === opIdx && isTopModal()) openRunByScan(opIdx, act);
    return true;
}
const offScan = pushScanHandler(onScan);
onUnmounted(offScan);

function openInspection(o) {
    modalStore.open(ProcessInspectionForm, {
        opIdx: o.work_order_op_idx,
        onDone: (text, warnings = []) => { showFlash(okMsg(text, warnings)); refresh(); },
        modalTitle: `공정검사 [ ${line.value.wo_no} · ${o.name} ]`,
    }, { size: 'lg', closeOnClickOutside: false });
}
function openSubcon() {
    modalStore.open(SubconOpModal, {
        modalTitle: `외주 출고 / 입고 [ ${line.value.wo_no} · ${op.value.name} ]`,
        woNo: line.value.wo_no, op: op.value, urls: urls.value,
        onDone: refresh,
    }, { size: 'lg', closeOnClickOutside: false });
}
// 현물 전환 ( 12-09 )
function openRepairWip() {
    modalStore.open(RepairWipModal, {
        modalTitle: `현물 전환 [ ${line.value.wo_no} ]`,
        line: line.value, warehouses: props.ctx.warehouses ?? [],
        onSaved: async (no, warnings) => { showFlash(okMsg(`현물 전환했습니다. ( ${no} )`, warnings)); await refresh(); },
    }, { size: 'lg', closeOnClickOutside: false });
}
function openAddInput(r) {
    modalStore.open(RunInputPickModal, {
        modalTitle: `투입 LOT 더하기 [ ${r.lot_no} ]`,
        note: '나중에 출고한 자재 · 빠뜨린 앞 공정 LOT 를 이 실적에 더합니다.',
        opIdx: op.value.work_order_op_idx, value: [],
        exclude: r.inputs.map(x => `${x.input_type}:${x.lot_idx}`),
        needAny: true, applyLabel: '연결 추가',
        onApply: async (inputs) => {
            try {
                const { data } = await window.axios.post(route('production.opResult.addInputs'), { run_idx: r.run_idx, inputs });
                showFlash(okMsg(`${r.lot_no} 에 투입 LOT 를 더했습니다.`, data.warnings));
                await refresh();
                return true;
            } catch (e) { return failMsg(e); }
        },
    }, { size: 'lg', closeOnClickOutside: false });
}

// ---- 실적 작업 시간 수정 ( 기존과 같음 ) ----
const canEditRunDate = (r) => props.canWrite && !r.via_subcon;

const runDateWarning = (r) => `작업 시간을 바꾸면 재공 이력${r.received ? '과 제품 입고 원장' : ''}의 일시도 함께 바뀝니다. 날짜별 조회 결과가 달라질 수 있습니다. ( 수량은 그대로 )`;

// ---- 확인 뒤 처리 ----
async function confirmAnd(title, text, fn, done) {
    const r = await showAlert(title, text, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true;
    try { await fn(); showFlash(done); await refresh(); }
    catch (e) { showFlash(failMsg(e), true); }
    finally { busy.value = false; }
}
const cancelRun = (r) => confirmAnd('실적 취소', `${r.worked_at} · ${r.operator} · ${fmtNum(r.qty)} 실적을 취소합니다.${r.received ? '\n이 실적으로 입고한 제품도 재고에서 되돌립니다.' : ''}`,
    () => window.axios.post(route('production.opResult.cancelRun'), { run_idx: r.run_idx }), '실적을 취소했습니다.');
const cancelInput = (x) => confirmAnd('연결 해제', `← ${x.lot_no}${x.qty ? ' ' + fmtNum(x.qty) : ''} 연결을 해제합니다.\n기록은 남고 추적에서만 빠집니다.`,
    () => window.axios.post(route('production.opResult.cancelInput'), { run_input_idx: x.run_input_idx }), '연결을 해제했습니다.');
const cancelComplete = (o) => confirmAnd('완료 취소', `${o.name} 의 완료를 취소합니다.${o.short_qty ? '\n미달 사유도 지워집니다.' : ''}`,
    () => window.axios.post(route('production.opResult.cancelComplete'), { work_order_op_idx: o.work_order_op_idx }), `${o.name} 완료를 취소했습니다.`);
const cancelLineDone = () => confirmAnd('완료 취소', `${line.value.wo_no} 의 완료를 취소합니다.\n완료할 때 입고한 제품을 재고에서 되돌리고 마지막 공정을 다시 엽니다.`,
    () => window.axios.post(route('production.opResult.cancelLineDone'), { work_order_idx: line.value.work_order_idx }), `${line.value.wo_no} 완료를 취소했습니다.`);

// ---- 공정 완료 확인창 ( 기존과 같음 — 미달 사유 · 입고 창고 ) ----
const WH_KEY = 'mes.opResult.warehouse';
const defaultWarehouse = () => { try { const v = localStorage.getItem(WH_KEY); if (v) return Number(v); } catch (e) { /* 무시 */ } return props.ctx.warehouses?.[0]?.warehouse_idx ?? ''; };
const rememberWarehouse = (v) => { try { localStorage.setItem(WH_KEY, String(v)); } catch (e) { /* 무시 */ } };
const escHtml = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const selectHtml = (id, opts, value, placeholder) => `<select id="${id}" class="base-select w-full">`
    + (placeholder ? `<option value="">${escHtml(placeholder)}</option>` : '')
    + opts.map(x => `<option value="${escHtml(x.value)}"${String(x.value) === String(value) ? ' selected' : ''}>${escHtml(x.label)}</option>`).join('') + '</select>';
const reasonOptions = computed(() => (props.ctx.reasons ?? []).map(r => ({ value: r.system_code_key, label: r.system_code_name })));
async function confirmComplete(o) {
    const num = (v) => Number(v) || 0;
    const short = o.is_qty && num(o.base_qty) - num(o.qty) > 1e-6;
    const wh    = !!o.needs_warehouse;
    const notes = [
        o.is_qty ? `실적 ${fmtNum(o.qty)} / 기준 ${fmtNum(o.base_qty)} 으로 완료합니다.` : `${o.name} 을 완료합니다.`,
        o.is_rm_out ? '덜 나간 자재가 있으면 한 번 더 묻습니다.' : '',
        short ? `<b style="color:#b45309">${fmtNum(num(o.base_qty) - num(o.qty))} 미달</b> — 사유를 고르세요.` : '',
        wh ? '마지막 공정이라 남은 수량을 제품 입고하고 작업지시를 완료합니다.' : o.is_last_open ? '마지막 공정이라 공정실적등록을 완료합니다.' : '',
    ].filter(Boolean);
    const field = (label, html) => `<label style="display:block;text-align:left;font-size:13px;color:#6b7280;margin:12px 0 4px">${label} <span style="color:#ef4444">*</span></label>${html}`;
    const html = `<div style="font-size:14px;line-height:1.6">${notes.map(t => `<div>${t}</div>`).join('')}</div>`
        + (short ? field('미달 사유', selectHtml('op-done-reason', reasonOptions.value, '', '사유 선택')) : '')
        + (wh ? field('입고 창고', selectHtml('op-done-wh', (props.ctx.warehouses ?? []).map(w => ({ value: w.warehouse_idx, label: w.label ?? w.name })), defaultWarehouse(), '창고 선택')) : '');
    const r = await showAlert(`${o.name} 완료`, '', 'question', 'confirm', {
        html, confirmButtonText: '완료', focusConfirm: false,
        preConfirm: () => {
            const reason = short ? document.getElementById('op-done-reason')?.value ?? '' : '';
            const whIdx  = wh ? document.getElementById('op-done-wh')?.value ?? '' : '';
            if (short && !reason) { Swal.showValidationMessage('미달 사유를 고르세요.'); return false; }
            if (wh && !whIdx)     { Swal.showValidationMessage('입고 창고를 고르세요.'); return false; }
            return { reason, whIdx };
        },
    });
    if (!r.isConfirmed) return;
    await complete(o, r.value.reason, r.value.whIdx === '' ? '' : Number(r.value.whIdx));
}
async function complete(o, reason, whIdx, forceIssue = false) {
    busy.value = true;
    try {
        const { data } = await window.axios.post(route('production.opResult.complete'), {
            work_order_op_idx: o.work_order_op_idx, short_reason: reason || null,
            warehouse_idx: o.needs_warehouse && whIdx !== '' ? whIdx : null, force_issue: forceIssue,
        });
        if (o.needs_warehouse && whIdx !== '') rememberWarehouse(whIdx);
        showFlash(okMsg(data.line_status === 'DONE' ? `${line.value.wo_no} 를 완료했습니다.` : `${o.name} 을 완료했습니다.`, data.warnings));
        await refresh();
    } catch (e) {
        const short = e.response?.status === 422 ? e.response.data.errors?.issue_short : null;
        if (short && !forceIssue) {
            busy.value = false;
            const r = await showAlert('원자재출고 완료', `${short.join('\n')}\n\n그래도 완료할까요?`, 'warning', 'confirm');
            if (r.isConfirmed) await complete(o, reason, whIdx, true);
            return;
        }
        showFlash(failMsg(e), true);
    } finally {
        busy.value = false;
    }
}

// ---- 모든 공정 완료 ----
const allWarehouse = ref('');
async function completeAll() {
    const st   = line.value.complete_all;
    const left = line.value.ops.filter(o => o.status !== 'DONE');
    if (st.needs_warehouse && allWarehouse.value === '') allWarehouse.value = defaultWarehouse();
    if (st.needs_warehouse && allWarehouse.value === '') { showFlash('제품을 넣을 창고를 고르세요.', true); return; }
    const r = await showAlert('모든 공정 완료', `${line.value.wo_no} 의 남은 공정 ${left.length}개를 순서대로 완료합니다.\n${left.map(o => o.name).join(' → ')}`
        + (st.needs_warehouse ? '\n\n남은 수량을 제품 입고하고 작업지시를 완료합니다.' : ''), 'question', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true;
    try {
        const { data } = await window.axios.post(route('production.opResult.completeAll'), {
            work_order_idx: line.value.work_order_idx, warehouse_idx: st.needs_warehouse ? Number(allWarehouse.value) : null,
        });
        if (st.needs_warehouse) rememberWarehouse(allWarehouse.value);
        showFlash(okMsg(data.line_status === 'DONE' ? `${line.value.wo_no} 를 완료했습니다. ( 공정 ${data.done.length}개 )` : `공정 ${data.done.length}개를 완료했습니다.`,
            [data.stopped, ...(data.warnings ?? [])].filter(Boolean)));
        await refresh();
    } catch (e) {
        showFlash(failMsg(e), true);
    } finally {
        busy.value = false;
    }
}

onMounted(loadDetail);
</script>

<style scoped>
.card   { padding: 8px 12px; border: 1px solid theme('colors.gray.200'); border-radius: 6px; background: theme('colors.white'); }
.card-l { font-size: 11px; color: theme('colors.gray.500'); }
.card-v { font-size: 18px; font-weight: 600; font-variant-numeric: tabular-nums; }
.run-tbl th, .run-tbl td { padding: 6px 8px; }
.run-tbl .qty { font-size: 13px; }

</style>
