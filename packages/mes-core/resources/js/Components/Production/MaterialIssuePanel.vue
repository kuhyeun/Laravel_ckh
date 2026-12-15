<!-- 작업지시 하나의 자재출고 패널 — docs/screens/50-생산.md §12
     - 자재 줄마다 계산 소요( ⓘ 계산 과정 ) · 규격 묶음 · 후보 LOT( 선입선출 ) 채움 → 자재 목록 아래 파란 출고 바 [출고 ( n )]( 출고일시 · 비고 같이 · 12-14 강조 )
     - 아래 : 이 지시의 출고 이력 — 체크 → 제목줄 오른쪽 [출고 취소 ( n )] ( 보유분 안에서만 · 12-14 · 제목줄을 눌러 접기 )
               출고일시 옆 [수정] ( 11-25 · routes.editDate · 칸에서 그 자리에서 — InlineDateEdit ) : 그 전표의 일시만 고친다 — 같은 전표의 다른 줄도 같이 ( 외주 건 출고 · 취소 줄은 없음 )
     - 쓰는 곳 : 자재출고 화면( Production/MaterialIssue ) · 공정실적 화면의 [출고] ( Production/OpResult — 그 화면 권한으로 부르는 주소 )
               · 재고관리 LOT 창의 [출고] ( preferBalanceIdx — 그 LOT 을 먼저 채운다 )
     - routes : { plan, history, save, cancel, returnPlan, returnSave, returnCancel } route name. 처리 후 changed, 알림은 flash( text, error )
     - 탭 [출고] / [반납]( MaterialReturnPanel — §15-1 ). 완료 · 취소된 줄은 출고를 끄고 반납 탭으로 연다
     - 대체 자재 ( docs/대체자재-수주자재-설계.md §5.4 ) : 주 자재 카드 바로 뒤 "대체" 카드 — 후보만 보이고 채우지 않는다( 사람이 고른다 ) · 12-14 : 접어 두고 주 자재 이름 옆 [대체재 보기 ( n )] 로 편다 ( 대체재로 낸 적 · 채움이 있으면 펼침 )
       주 자재의 남음 · 부족은 대체 자재 출고 · 이번 채움을 주 자재 기준으로 환산해 함께 본다 ( 대체 1 = 주 ratio_to_main )
     - BOM 외 자재 ( 11-13 ) : 머리줄 [BOM 외 자재 추가] 창( MaterialExtraAddModal · 12-14 — 전에는 자재 목록 아래 줄 )으로 그 지시의 BOM 에 없는 자재 줄을 더한다 ( 정책 material.issue_extra · routes.extraAdd 가 있을 때 )
       'BOM 외' 카드 — 소요 · 남음 계산 없이 후보 LOT 만 · 출고한 적이 없으면 ✕ 로 지운다 · 출고 이력에도 'BOM 외' 표시
     - 입력 방식 ( 11-18 · 정책 material.issue_scan + routes.scan ) : 머리줄의 알약 모양 단추 [ BOM 입력 | 바코드 스캔 ] — 출고 / 반납 탭과 다른 모양
       BOM 입력    : 지금까지의 화면 ( 자재 카드 · 자동 채움 · 손으로 수량 )
       바코드 스캔 : 스캔 칸에 찍으면( 번호 + Enter ) 그 LOT 이 「스캔한 LOT」 표에 1 로 올라가고, 다시 찍을 때마다 1 씩 — 수량은 손으로 고칠 수 있다
                     자동 채움 없음 · 위에 BOM 자재의 이름 · 필요 · 출고 · 남음 · 이번 스캔을 같이 본다 · 지시에 없는 자재면 BOM 외 줄로 더한 뒤 1
       방식을 바꾸면 넣어 둔 수량은 버리고 다시 불러온다 · 고른 방식은 브라우저에 기억
       스캔 칸 포커스 지키기 : 빈 곳 · 단추를 눌러 포커스가 빠지면 스캔 칸으로 되돌린다 ( 다른 입력 칸에 있을 때 · 알림창이 떠 있을 때는 그대로 ) -->
<template>
    <div ref="rootEl" class="flex flex-col min-h-0">
        <div v-if="!order" class="flex-1 flex items-center justify-center text-sm text-gray-400 py-6">
            {{ planLoading ? '불러오는 중…' : '출고 정보를 불러오지 못했습니다.' }}
        </div>
        <template v-else>
            <div class="flex items-center gap-1 px-2 border-b shrink-0">
                <button v-for="t in MODE_TABS" :key="t.key" type="button"
                    class="px-3 py-1.5 -mb-px border-b-2 text-sm transition-colors"
                    :class="mode === t.key ? 'border-blue-600 text-blue-700 font-semibold' : 'border-transparent text-gray-500 hover:text-gray-700'"
                    @click="mode = t.key">{{ t.label }}</button>
                <span v-if="!isOpen" class="ml-2 text-xs text-gray-400">{{ order.status === 'DONE' ? '완료' : '취소' }}된 작업지시는 출고할 수 없고 남은 자재를 반납만 합니다</span>
            </div>
            <MaterialReturnPanel v-if="mode === 'return'" class="flex-1" :wo-idx="woIdx" :can-write="canWrite" :can-cancel="canCancel" :routes="routes"
                @changed="onReturnChanged" @flash="(t, e) => emit('flash', t, e)" />
            <template v-else>
            <div class="px-3 py-2 bg-gray-50/70 shrink-0 flex items-center gap-3 flex-wrap">
                <span class="text-sm font-semibold">{{ order.wo_no }}</span>
                <span class="text-sm text-gray-600">{{ order.item_code }} {{ order.item_name }} · 지시 {{ fmtNum(order.target_qty) }} {{ order.spec_unit }}</span>
                <span v-if="order.lot_no" class="text-xs text-gray-400">LOT {{ order.lot_no }}</span>
                <div class="flex-1"></div>
                <!-- 입력 방식 ( 11-18 ) — 출고 / 반납 탭과 헷갈리지 않게 알약 모양 -->
                <div v-if="canScan" class="inline-flex items-center p-0.5 rounded-full bg-gray-200/80" title="출고 수량을 넣는 방식">
                    <button v-for="t in INPUT_MODES" :key="t.key" type="button" :disabled="planLoading"
                        class="inline-flex items-center gap-1 px-3 py-1 rounded-full text-xs transition-colors"
                        :class="inputMode === t.key ? 'bg-white text-gray-900 font-semibold shadow-sm' : 'text-gray-500 hover:text-gray-700'"
                        @click="setInputMode(t.key)">
                        <svg v-if="t.key === 'scan'" viewBox="0 0 20 20" fill="currentColor" class="w-3.5 h-3.5"><path d="M2 4h1.5v12H2zM5 4h1v12H5zM7.5 4h2v12h-2zM11 4h1v12h-1zM13.5 4h1.5v12h-1.5zM16.5 4H18v12h-1.5z" /></svg>
                        <svg v-else viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" class="w-3.5 h-3.5"><path d="M4 5h12M4 10h12M4 15h12" stroke-linecap="round" /></svg>
                        {{ t.label }}
                    </button>
                </div>
                <BaseButton v-if="canAddExtra" size="sm" variant="secondary" :disabled="planLoading || extra.busy" title="이 작업지시의 BOM 에 없는 자재를 출고 목록에 더합니다" @click="openExtra">BOM 외 자재 추가</BaseButton>
                <BaseButton size="sm" variant="secondary" :disabled="planLoading" @click="reloadPlan">{{ inputMode === 'scan' ? '새로고침' : '계산 다시' }}</BaseButton>
            </div>

            <!-- 바코드 스캔 방식 ( 11-18 ) -->
            <div v-if="inputMode === 'scan'" class="flex-1 min-h-0 overflow-auto px-3 py-2 space-y-3">
                <div class="flex items-center gap-3 px-3 py-2.5 rounded-md border-2 border-blue-200 bg-blue-50/50">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="w-6 h-6 shrink-0 text-blue-500"><path d="M2 4h1.5v12H2zM5 4h1v12H5zM7.5 4h2v12h-2zM11 4h1v12h-1zM13.5 4h1.5v12h-1.5zM16.5 4H18v12h-1.5z" /></svg>
                    <BaseInput ref="scanEl" v-scan-input v-model="scan.text" size="lg" class="w-80 shrink-0" placeholder="바코드 · QR 을 찍으세요" :select-on-focus="true" @keydown.enter.prevent="onScanEnter" />
                    <span v-if="scan.msg" class="text-sm min-w-0 truncate" :class="scan.error ? 'text-red-600 font-semibold' : 'text-green-700'" :title="scan.msg">{{ scan.msg }}</span>
                    <span v-else class="text-xs text-gray-500 min-w-0 truncate">자재 라벨을 찍을 때마다 그 LOT 의 수량이 1 씩 오릅니다 · LOT 번호를 직접 넣고 Enter 도 됩니다</span>
                </div>

                <!-- BOM 자재 : 이름 · 필요 수량 ( 보기만 ) -->
                <div>
                    <p class="mb-1 text-xs font-semibold text-gray-600">이 지시의 자재 <span class="font-normal text-gray-400">{{ materials.length }}개</span></p>
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[720px] table-fixed text-xs border">
                            <colgroup><col><col class="w-24"><col class="w-24"><col class="w-24"><col class="w-28"><col class="w-8"></colgroup>
                            <thead class="bg-gray-50 text-gray-500">
                                <tr><th class="text-left px-2 py-1.5">자재</th><th class="text-right px-2 py-1.5">필요</th><th class="text-right px-2 py-1.5">출고</th><th class="text-right px-2 py-1.5">남은 수량</th><th class="text-right px-2 py-1.5">이번 스캔</th><th></th></tr>
                            </thead>
                            <tbody>
                                <tr v-if="!materials.length"><td colspan="6" class="px-2 py-2 text-center text-gray-400">이 지시에 자재가 없습니다 ( 사용 중 BOM 없음 ). 찍은 자재는 BOM 외로 더해집니다.</td></tr>
                                <tr v-for="m in materials" :key="m.work_order_material_idx" class="border-t border-gray-100" :class="filled(m) > 1e-9 ? 'bg-blue-50/40' : ''">
                                    <td class="px-2 py-1.5 truncate" :class="m.substitute_of_idx ? 'pl-6' : ''" :title="`${m.item_code} ${m.item_name}`">
                                        <span v-if="m.substitute_of_idx" class="shrink-0 whitespace-nowrap mr-1 px-1 rounded bg-gray-100 text-gray-600" :title="`${m.main_item_code} 대신 낼 수 있습니다`">대체</span>
                                        <span v-if="m.is_extra" class="shrink-0 whitespace-nowrap mr-1 px-1 rounded bg-purple-50 text-purple-700" :title="m.extra_reason || 'BOM 에 없는 자재'">BOM 외</span>
                                        <span v-if="m.repair_auto" class="shrink-0 whitespace-nowrap mr-1 px-1 rounded bg-teal-50 text-teal-700" title="현물 입고에 연결된 현물을 공정 종료 때 자동으로 출고합니다">현물</span>
                                        <b>{{ m.item_code }}</b> <span class="text-gray-600">{{ m.item_name }}</span>
                                    </td>
                                    <td class="px-2 py-1.5 text-right">{{ m.is_extra || m.substitute_of_idx || m.calc_qty === null ? '—' : `${fmtNum(m.calc_qty)} ${unitOf(m)}` }}</td>
                                    <td class="px-2 py-1.5 text-right text-gray-500">{{ fmtNum(m.issued_qty) }}</td>
                                    <td class="px-2 py-1.5 text-right" :class="m.need_qty > 0 ? 'text-blue-700 font-semibold' : 'text-green-600'">{{ m.is_extra ? '—' : fmtNum(m.need_qty) }}</td>
                                    <td v-if="m.repair_auto" class="px-2 py-1.5 text-right text-teal-700" title="현물 입고에 연결된 현물을 공정 종료 때 자동으로 출고합니다">종료 때 자동 출고</td>
                                    <td v-else class="px-2 py-1.5 text-right font-semibold" :class="!m.is_extra && filled(m) > m.need_qty + 1e-9 ? 'text-amber-600' : ''" :title="!m.is_extra && filled(m) > m.need_qty + 1e-9 ? '남은 소요보다 많습니다' : ''">{{ filled(m) > 1e-9 ? fmtNum(filled(m)) : '' }}</td>
                                    <td class="text-center"><button v-if="m.is_extra && m.removable && canIssue" type="button" class="px-1 text-gray-400 hover:text-red-500" title="이 자재 지우기 ( 출고한 적이 없는 자재만 )" @click="removeExtra(m)">✕</button></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- 스캔한 LOT : 수량은 손으로 고칠 수 있다 -->
                <div>
                    <p class="mb-1 flex items-center gap-2 text-xs font-semibold text-gray-600">
                        <span>스캔한 LOT <span class="font-normal text-gray-400">{{ scannedRows.length }}건</span></span>
                        <span v-if="overScanned.length" class="ml-auto min-w-0 truncate text-red-600" :title="overScanned.map(o => `${o.code} +${fmtNum(o.over)}`).join(' · ')">
                            필요 수량보다 더 많이 스캔되었습니다 ( {{ overScanned.map(o => `${o.code} +${fmtNum(o.over)}`).join(' · ') }} )
                        </span>
                    </p>
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[720px] table-fixed text-xs border">
                            <colgroup><col><col class="w-56"><col class="w-28"><col class="w-24"><col class="w-32"><col class="w-8"></colgroup>
                            <thead class="bg-gray-50 text-gray-500">
                                <tr><th class="text-left px-2 py-1.5">자재</th><th class="text-left px-2 py-1.5">LOT</th><th class="text-left px-2 py-1.5">창고</th><th class="text-right px-2 py-1.5">잔고</th><th class="text-right px-2 py-1.5">출고</th><th></th></tr>
                            </thead>
                            <tbody>
                                <tr v-if="!scannedRows.length"><td colspan="6" class="px-2 py-4 text-center text-gray-400">아직 찍은 자재가 없습니다.</td></tr>
                                <tr v-for="{ m, l } in scannedRows" :key="`${m.work_order_material_idx}:${l.stock_balance_idx}`" class="border-t border-gray-100 transition-colors" :class="l._hit ? 'bg-yellow-100' : ''" :data-scan-row="`${m.work_order_material_idx}:${l.stock_balance_idx}`">
                                    <td class="px-2 py-1.5 truncate" :title="`${m.item_code} ${m.item_name}`"><span v-if="m.is_extra" class="shrink-0 whitespace-nowrap mr-1 px-1 rounded bg-purple-50 text-purple-700">BOM 외</span>{{ m.item_code }} {{ m.item_name }}</td>
                                    <td class="px-2 py-1.5 truncate" :title="l.lot_no">{{ l.lot_no }}<span v-if="l.remnant" class="shrink-0 whitespace-nowrap ml-1 px-1 rounded bg-amber-50 text-amber-700">잔재</span></td>
                                    <td class="px-2 py-1.5 truncate" :title="l.warehouse_name">{{ l.warehouse_name }}</td>
                                    <td class="px-2 py-1.5 text-right">{{ fmtNum(l.qty) }}</td>
                                    <td class="px-1.5 py-1"><BaseInput v-model="l.fill" type="number" min="0" size="md" class="w-full text-right" :class="over(l) ? '!border-red-400 !text-red-600' : ''" /></td>
                                    <td class="text-center"><button type="button" class="px-1 text-gray-400 hover:text-red-500" title="이 LOT 빼기" @click="unscan(l)">✕</button></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div v-else class="flex-1 min-h-0 overflow-auto px-3 py-2 space-y-3">
                <p v-if="!materials.length" class="py-6 text-center text-sm text-gray-400">이 지시에 자재가 없습니다 ( 사용 중 BOM 없음 ).</p>

                <div v-for="m in cardMaterials" :key="m.work_order_material_idx" class="border rounded" :class="m.substitute_of_idx ? 'ml-6 border-dashed border-gray-300' : 'border-gray-200'">
                    <!-- 자재 머리 -->
                    <div class="flex items-center gap-2 px-2 py-1.5 cursor-pointer select-none" :class="m.substitute_of_idx ? 'bg-white' : 'bg-gray-50'" @click="m._open = !m._open">
                        <span class="text-gray-400 text-xs w-3">{{ m._open ? '▾' : '▸' }}</span>
                        <span v-if="m.substitute_of_idx" class="shrink-0 whitespace-nowrap text-[10px] px-1 rounded bg-gray-100 text-gray-600" :title="`${m.main_item_code} 대신 낼 수 있습니다 · 대체 1 = 주 자재 ${fmtNum(m.ratio_to_main)}`">대체 · {{ m.main_item_code }} 대신</span>
                        <span v-if="m.is_extra" class="shrink-0 whitespace-nowrap text-[10px] px-1 rounded bg-purple-50 text-purple-700 font-semibold" :title="m.extra_reason ? `BOM 에 없는 자재 — ${m.extra_reason}` : '이 작업지시의 BOM 에 없는 자재입니다 ( 출고 창에서 추가 )'">BOM 외</span>
                        <span v-if="m.repair_auto" class="shrink-0 whitespace-nowrap text-[10px] px-1 rounded bg-teal-50 text-teal-700 font-semibold" title="현물 입고에 연결된 현물을 공정 종료 때 자동으로 출고합니다">종료 때 자동 출고</span>
                        <span class="text-sm font-semibold">{{ m.item_code }}</span>
                        <span class="text-sm text-gray-600 truncate">{{ m.item_name }}</span>
                        <!-- 대체재 보기 ( 12-14 ) : 대체 카드는 접어 두고 누르면 바로 아래에 — 같이 보이면 뭘 더 넣어야 하나 헷갈렸다 -->
                        <button v-if="subCount[m.work_order_material_idx]" type="button"
                            class="shrink-0 inline-flex items-center gap-1 px-1.5 py-0.5 rounded border text-[11px] whitespace-nowrap transition-colors"
                            :class="subsOpen.has(m.work_order_material_idx) ? 'border-blue-300 bg-blue-50 text-blue-700' : 'border-gray-300 bg-white text-gray-600 hover:border-blue-300 hover:text-blue-700'"
                            title="이 자재 대신 낼 수 있는 대체재" @click.stop="toggleSubs(m.work_order_material_idx)">
                            대체재 {{ subsOpen.has(m.work_order_material_idx) ? '접기' : '보기' }} ( {{ subCount[m.work_order_material_idx] }} )
                            <span v-if="subFilled(m.work_order_material_idx)" class="w-1.5 h-1.5 rounded-full bg-blue-500" title="대체재에 넣은 수량이 있습니다"></span>
                        </button>
                        <!-- <span v-if="!m.is_extra" class="text-xs px-1.5 py-0.5 rounded bg-blue-50 text-blue-700" :title="m.calc_code === 'YIELD' ? '자재 1개로 만드는 제품 수 기준 — 소요 = 올림( 지시 수량 ÷ 생산 가능 수량 )' : m.calc_name">{{ m.calc_code === 'YIELD' ? '생산 가능 수량' : m.calc_code }}</span> -->
                        <span v-if="m.op_label && !m.is_extra" class="text-xs text-gray-400">투입 {{ m.op_label }}</span>
                        <span v-if="m.is_extra && m.extra_reason" class="text-xs text-gray-400 truncate">{{ m.extra_reason }}</span>
                        <div class="flex-1"></div>
                        <span v-if="m.is_extra" class="text-xs text-gray-500">
                            소요 없음 · 출고 <b class="text-gray-800">{{ fmtNum(m.issued_qty) }}</b> · 보유 {{ fmtNum(m.held_qty) }} {{ unitOf(m) }}
                        </span>
                        <button v-if="m.is_extra && m.removable && canIssue" type="button" class="shrink-0 px-1 text-gray-400 hover:text-red-500" title="이 자재 지우기 ( 출고한 적이 없는 자재만 )" @click.stop="removeExtra(m)">✕</button>
                        <span v-if="!m.is_extra" class="text-xs text-gray-500">
                            계산 <b class="text-gray-800">{{ m.calc_qty === null ? '—' : fmtNum(m.calc_qty) }}</b>
                            · 출고 {{ fmtNum(m.issued_qty) }}<span v-if="m.substitute_issued_equiv > 1e-9" class="text-gray-400" title="대체 자재 출고를 주 자재 기준으로 바꾼 몫"> ( 대체 환산 {{ fmtNum(m.substitute_issued_equiv) }} 포함 )</span>
                            · 보유 {{ fmtNum(m.held_qty) }}
                            · 남음 <b :class="m.need_qty > 0 ? 'text-blue-700' : 'text-green-600'">{{ fmtNum(m.need_qty) }}</b>
                            {{ unitOf(m) }}<template v-if="m.substitute_of_idx"> ( 주 자재 남음을 이 자재 기준으로 )</template>
                        </span>
                        <button v-if="!m.is_extra && !m.uses_spec && m.groups[0]?.trace" type="button" class="inline-flex items-center justify-center w-5 h-5 shrink-0 text-gray-400 hover:text-blue-600" title="계산 과정" @click.stop="toggleTrace(m.groups[0])"><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="w-4 h-4"><circle cx="10" cy="10" r="7.5" /><path d="M10 9v5" stroke-linecap="round" /><circle cx="10" cy="6.3" r="0.9" fill="currentColor" stroke="none" /></svg></button>
                    </div>

                    <!-- 현물수정 지시의 현물 ( 12-15 ) : 출고 칸 없이 안내만 — 종료 때 연결 현물을 자동 출고 -->
                    <p v-if="m._open && m.repair_auto" class="px-2 py-2 text-xs text-teal-700">현물 입고에 연결된 현물은 공정 종료 때 실적 수량만큼 자동으로 출고됩니다 ( 먼저 입고된 현물부터 ). 여기서 따로 출고하지 않습니다.</p>
                    <div v-else-if="m._open" class="px-2 py-1.5">
                        <p v-for="(w, i) in m.warnings" :key="i" class="text-xs text-amber-600">⚠ {{ w }}</p>
                        <TracePanel v-if="!m.uses_spec && m.groups[0]?._trace" :trace="m.groups[0].trace" :unit="unitOf(m)" />

                        <div v-for="g in m.groups" :key="g.key" class="mt-1">
                            <div v-if="m.uses_spec" class="flex items-center gap-2 text-xs py-1" :class="g.excluded ? 'text-gray-400' : 'text-gray-700'">
                                <span class="font-semibold">규격 {{ g.spec === null ? '없음' : fmtNum(g.spec) }}</span>
                                <span>재고 {{ fmtNum(g.stock) }}</span>
                                <span v-if="g.excluded">· {{ g.reason }} — 후보 제외</span>
                                <span v-else>· 계산 <b>{{ fmtNum(g.value) }}</b> {{ unitOf(m) }}</span>
                                <span v-if="g.key === m.default_key" class="shrink-0 whitespace-nowrap px-1 rounded bg-green-50 text-green-700">기본</span>
                                <button v-if="g.trace && g.spec !== null" type="button" class="inline-flex items-center justify-center w-5 h-5 shrink-0 text-gray-400 hover:text-blue-600" title="계산 과정" @click="toggleTrace(g)"><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="w-4 h-4"><circle cx="10" cy="10" r="7.5" /><path d="M10 9v5" stroke-linecap="round" /><circle cx="10" cy="6.3" r="0.9" fill="currentColor" stroke="none" /></svg></button>
                            </div>
                            <TracePanel v-if="m.uses_spec && g._trace" :trace="g.trace" :unit="unitOf(m)" />

                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[704px] table-fixed text-xs">
                                    <colgroup>
                                        <col><col class="w-40"><col class="w-24"><col class="w-24"><col class="w-32">
                                    </colgroup>
                                    <thead class="bg-gray-50 text-gray-500">
                                        <tr><th class="text-left px-2 py-1.5">LOT</th><th class="text-left px-2 py-1.5">창고</th><th class="text-center px-2 py-1.5">입고일</th><th class="text-right px-2 py-1.5">잔고</th><th class="text-right px-2 py-1.5">출고</th></tr>
                                    </thead>
                                    <tbody>
                                        <tr v-if="!g.lots.length"><td colspan="5" class="text-gray-400 px-2 py-1.5">출고할 수 있는 재고가 없습니다.</td></tr>
                                        <tr v-for="l in g.lots" :key="l.stock_balance_idx" class="border-t border-gray-100">
                                            <td class="px-2 py-1.5">
                                                {{ l.lot_no || '( LOT 미사용 )' }}
                                                <span v-if="l.remnant" class="shrink-0 whitespace-nowrap ml-1 px-1 rounded bg-amber-50 text-amber-700">잔재</span>
                                            </td>
                                            <td class="truncate px-2 py-1.5" :title="l.warehouse_name">{{ l.warehouse_name }}</td>
                                            <td class="text-center text-gray-500 px-2 py-1.5">{{ l.in_at }}</td>
                                            <td class="text-right px-2 py-1.5">{{ fmtNum(l.qty) }}</td>
                                            <td class="px-1.5 py-1">
                                                <BaseInput v-model="l.fill" type="number" min="0" size="md" class="w-full text-right"
                                                    :class="over(l) ? '!border-red-400 !text-red-600' : ''" :disabled="!canIssue" />
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- 대체 카드 : 이번 채움이 주 자재 몇 개분인지 -->
                        <p v-if="m.substitute_of_idx" class="text-right text-xs mt-1 text-gray-500">
                            이번 출고 <b>{{ fmtNum(filled(m)) }}</b> {{ unitOf(m) }} · 주 자재 {{ fmtNum(filled(m) * m.ratio_to_main) }} 몫
                        </p>
                        <!-- BOM 외 카드 : 소요가 없다 — 이번 출고만 -->
                        <p v-else-if="m.is_extra" class="text-right text-xs mt-1 text-gray-500">이번 출고 <b>{{ fmtNum(filled(m)) }}</b> {{ unitOf(m) }}</p>
                        <!-- 주 자재 카드 : 대체 자재 채움을 환산해 함께 본다 -->
                        <p v-else class="text-right text-xs mt-1" :class="covered(m) > m.need_qty + 1e-9 ? 'text-amber-600' : 'text-gray-500'">
                            이번 출고 <b>{{ fmtNum(filled(m)) }}</b> {{ unitOf(m) }}<span v-if="covered(m) - filled(m) > 1e-9" class="text-gray-400"> + 대체 환산 {{ fmtNum(covered(m) - filled(m)) }}</span>
                            <span v-if="m.need_qty - covered(m) > 1e-9" class="text-red-500"> · 부족 {{ fmtNum(m.need_qty - covered(m)) }}</span>
                            <span v-else-if="covered(m) > m.need_qty + 1e-9"> · 남은 소요보다 {{ fmtNum(covered(m) - m.need_qty) }} 많음</span>
                        </p>
                    </div>
                </div>

            </div>

            <!-- 출고 실행 : 자재 목록 바로 아래 오른쪽 ( 11-05 — 위에 있으면 헷갈림 ) · 12-14 : 파란 바로 강조 · 이번 출고 자재 수를 단추에도 -->
            <div v-if="canIssue" class="shrink-0 flex items-center justify-end gap-2 px-3 py-2.5 border-t-2 border-b-2 border-blue-200 bg-blue-50">
                <span class="mr-auto text-sm" :class="fillTotal ? 'text-blue-800 font-semibold' : 'text-gray-500'">
                    {{ fillTotal ? `이번 출고 ${fillCount} 자재` : (inputMode === 'scan' ? '자재 라벨을 찍으면 출고할 수 있습니다' : '위 자재의 [출고] 칸에 수량을 채우면 출고할 수 있습니다') }}
                    <span v-if="fillTotal && shortCount" class="ml-1 text-xs font-normal text-red-500">· 부족 {{ shortCount }} 자재</span>
                </span>
                <label class="text-xs text-gray-600">출고일시</label>
                <BaseDatePicker v-model="form.occurred_at" mode="datetime" size="md" class="w-44" />
                <BaseInput v-model="form.remark" size="md" class="w-40" placeholder="비고" maxlength="200" />
                <BaseButton variant="primary" class="min-w-[6rem]" :disabled="saving || planLoading || !fillTotal" @click="save">{{ fillTotal ? `출고 ( ${fillCount} )` : '출고' }}</BaseButton>
            </div>

            <!-- 출고 이력 -->
            <!-- 12-14 : 제목줄을 눌러 접기 · [출고 취소] 는 제목줄 오른쪽 ( 이력 아래 끝에 있어 안 보였다 ) -->
            <div class="shrink-0 mt-3 border-t border-gray-200 max-h-72 flex flex-col">
                <div class="flex items-center gap-2 px-3 py-1.5 bg-gray-50/70 cursor-pointer select-none" @click="historyOpen = !historyOpen">
                    <span class="text-gray-400 text-xs w-3">{{ historyOpen ? '▾' : '▸' }}</span>
                    <span class="text-sm font-semibold text-gray-600">출고 이력 <span class="text-xs text-gray-400">{{ history.length }}건</span></span>
                    <span v-if="canCancel && isOpen && historyOpen && history.length" class="text-xs text-gray-400">· 취소할 줄을 체크하세요</span>
                    <div class="flex-1"></div>
                    <BaseButton v-if="canCancel && isOpen && history.length" size="sm" variant="danger" :disabled="!checked.length || saving" @click.stop="cancelChecked">
                        출고 취소{{ checked.length ? ` ( ${checked.length} )` : '' }}
                    </BaseButton>
                </div>
                <div v-show="historyOpen" class="overflow-auto">
                    <table class="w-full min-w-[1100px] table-fixed text-xs">
                        <colgroup>
                            <col class="w-8"><col class="w-32"><col class="w-48">
                            <col><col class="w-64"><col class="w-28">
                            <col class="w-20"><col class="w-28"><col class="w-24">
                        </colgroup>
                        <thead class="bg-gray-50 text-gray-500 sticky top-0">
                            <tr>
                                <th class="px-2 py-1.5"></th><th class="text-left px-2 py-1.5">전표</th><th class="text-left px-2 py-1.5">출고일시</th>
                                <th class="text-left px-2 py-1.5">자재</th><th class="text-left px-2 py-1.5">LOT</th><th class="text-left px-2 py-1.5">창고</th>
                                <th class="text-right px-2 py-1.5">수량</th><th class="text-center px-2 py-1.5">상태</th><th class="text-left px-2 py-1.5">등록자</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!history.length"><td colspan="9" class="px-2 py-2 text-center text-gray-400">출고 이력이 없습니다.</td></tr>
                            <!-- 12-14 : 반납된 줄은 흐리게 · 상태 「반납 / 일부 반납」 · 취소할 수 없는 줄은 체크를 막고 이유를 마우스 올리면 -->
                            <tr v-for="h in history" :key="h.stock_txn_line_idx" class="border-t border-gray-100"
                                :class="h.status === 'CANCELED' ? 'text-gray-400 line-through' : (isReturned(h) ? 'text-gray-400' : '')"
                                :title="h.status === 'DONE' && !h.can_cancel && h.cancel_block ? h.cancel_block : ''">
                                <td class="text-center px-2 py-1.5"><input v-if="canCancel && isOpen && h.status === 'DONE'" type="checkbox" class="row-check" :value="h.stock_txn_line_idx" v-model="checked" :disabled="!h.can_cancel" /></td>
                                <td class="px-2 py-1.5">{{ h.txn_no }}</td>
                                <td class="px-2 py-1.5 whitespace-nowrap">
                                    <InlineDateEdit :value="h.occurred_at.replace('T', ' ')" mode="datetime" field="occurred_at" label="출고일시"
                                                    :url="dateUrl" :payload="{ stock_txn_idx: h.stock_txn_idx, work_order_idx: woIdx }"
                                                    :warning="dateWarning(h)" :can-edit="canEditDate && h.status === 'DONE' && !h.is_subcon" @saved="onDateSaved" />
                                </td>
                                <td class="truncate px-2 py-1.5" :title="`${h.item_code} ${h.item_name}${h.is_extra ? ' — BOM 외 자재' + (h.extra_reason ? ' ( ' + h.extra_reason + ' )' : '') : ''}`"><span v-if="h.is_extra" class="shrink-0 whitespace-nowrap mr-1 px-1 rounded bg-purple-50 text-purple-700 no-underline">BOM 외</span>{{ h.item_code }} {{ h.item_name }}</td>
                                <td class="truncate px-2 py-1.5" :title="h.lot_no">{{ h.lot_no }}</td>
                                <td class="truncate px-2 py-1.5" :title="h.warehouse_name">{{ h.warehouse_name }}</td>
                                <td class="text-right px-2 py-1.5">{{ qtyText(h.qty, h.spec_unit, h.spec_value) }}<span v-if="h.consumed_qty" class="text-gray-400"> ( 사용 {{ fmtNum(h.consumed_qty) }} )</span></td>
                                <td class="text-center px-2 py-1.5 whitespace-nowrap">
                                    <span v-if="h.status === 'CANCELED'" class="inline-block px-1.5 rounded bg-red-50 text-red-600 no-underline">취소</span>
                                    <span v-else-if="isReturned(h)" class="px-1 rounded bg-gray-100 text-gray-600">반납</span>
                                    <span v-else-if="h.returned_qty > 1e-9" class="px-1 rounded bg-amber-50 text-amber-700" :title="`출고 ${fmtNum(h.qty)} 중 ${fmtNum(h.returned_qty)} 반납`">일부 반납 {{ fmtNum(h.returned_qty) }}</span>
                                    <template v-else>출고</template>
                                </td>
                                <td class="px-2 py-1.5">{{ h.user_name }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            </template>
        </template>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, h, nextTick, onBeforeUnmount } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import { vScanInput } from '@core/Composables/scanInput';
import { useScanFocusGuard } from '@core/Composables/useScanFocusGuard';   // 스캔 칸 : 한글 → 영문 ( 11-26 )
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import MaterialExtraAddModal from '@core/Components/Production/MaterialExtraAddModal.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { qtyText } from '@core/Components/Stock/stockCodes';
import InlineDateEdit from '@core/Components/Common/InlineDateEdit.vue';
import { stockTxnDateWarning } from '@core/Components/Stock/stockTxnDateEdit';
import MaterialReturnPanel from '@core/Components/Production/MaterialReturnPanel.vue';
import { useLatest } from '@core/Composables/useLatest';
import { fmtNum } from '@core/Utils/format';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    woIdx:     { type: Number, required: true },
    canWrite:  { type: Boolean, default: false },
    canCancel: { type: Boolean, default: false },
    preferBalanceIdx: { type: Number, default: null },   // 이 잔고 행을 선입선출보다 먼저 채운다 ( 같은 규격 묶음 안에서 )
    initialMode: { type: String, default: 'issue' },     // 처음 탭 : issue 출고 · return 반납 ( 공정실적의 [출고] · [반납] — 11-12 )
    routes:    { type: Object, default: () => ({
        plan: 'production.materialIssue.plan', history: 'production.materialIssue.history',
        save: 'production.materialIssue.save', cancel: 'production.materialIssue.cancel',
        returnPlan: 'production.materialIssue.returnPlan', returnSave: 'production.materialIssue.returnSave', returnCancel: 'production.materialIssue.returnCancel',
        leftoverSave: 'production.materialIssue.leftoverSave', leftoverCancel: 'production.materialIssue.leftoverCancel',   // 잔재 입고 ( 11-12 )
        extraAdd: 'production.materialIssue.extraAdd', extraRemove: 'production.materialIssue.extraRemove',                 // BOM 외 자재 줄 ( 11-13 )
        scan: 'production.materialIssue.scan',                                                                              // 바코드 · QR 스캔 ( 11-18 )
        editDate: 'production.materialIssue.editDate',                                                                      // 출고 · 반납 · 잔재 입고 일시만 수정 ( 11-25 )
    }) },
});
const emit = defineEmits(['changed', 'flash']);

const unitOf = (m) => m.result_kind === 'SPEC_COUNT' ? '개' : (m.spec_unit ?? '');

// 계산 과정 ( 설계 §9 ⓘ ) — 식 · 대입 · 결과 · 변수마다 출처
const TracePanel = (p) => h('div', { class: 'my-1 px-2 py-1.5 rounded bg-slate-50 border border-slate-200 text-xs text-slate-700 space-y-0.5' }, [
    h('div', p.trace.expr),
    h('div', p.trace.subst),
    h('div', { class: 'font-semibold' }, `= ${p.trace.value === null ? '—' : fmtNum(p.trace.value)} ${p.unit}` + (p.trace.value !== null && p.trace.raw !== p.trace.value ? `  ( 계산값 ${fmtNum(p.trace.raw)} )` : '')),
    h('table', { class: 'mt-1 font-sans' }, p.trace.vars.map(v => h('tr', [
        h('td', { class: 'pr-3' }, v.name),
        h('td', { class: 'pr-3 text-right' }, v.value === null ? '( 없음 )' : fmtNum(v.value)),
        h('td', { class: 'text-slate-500' }, v.source),
    ]))),
]);
TracePanel.props = ['trace', 'unit'];

const order       = ref(null);
const materials   = ref([]);
const history     = ref([]);
const checked     = ref([]);
const isReturned  = (h) => h.status === 'DONE' && h.returned_qty > 1e-9 && h.returned_qty + 1e-9 >= h.qty;   // 다 반납한 출고 줄 ( 12-14 )
const historyOpen = ref(true);   // 출고 이력 펼침 ( 12-14 · 제목줄을 눌러 접기 )
const planLoading = ref(false);
const saving      = ref(false);
const errorText   = ref('');
toastErrors(errorText);   // 오류 문구는 Toast ( 12-11 )
const form        = reactive({ occurred_at: '', remark: '' });

// 출고 / 반납 — 출고는 대기 · 진행인 줄만
const MODE_TABS = [{ key: 'issue', label: '출고' }, { key: 'return', label: '반납' }];
const mode      = ref(props.initialMode === 'return' ? 'return' : 'issue');
const isOpen    = computed(() => ['WAIT', 'RUN'].includes(order.value?.status));
const canIssue  = computed(() => props.canWrite && isOpen.value);
async function onReturnChanged() {
    await loadPlan();
    emit('changed');
}

const num = (v) => { const n = Number(v); return Number.isFinite(n) && n > 0 ? n : 0; };
const filled = (m) => m.groups.reduce((s, g) => s + g.lots.reduce((t, l) => t + num(l.fill), 0), 0);
const over = (l) => num(l.fill) > l.qty + 1e-9;
const fillTotal = computed(() => materials.value.reduce((s, m) => s + filled(m), 0));
const fillCount = computed(() => materials.value.filter(m => filled(m) > 1e-9).length);   // 이번 출고 자재 수 ( 12-14 · 출고 바 · 단추 )
// 이번에 채웠는데도 남은 소요에 못 미치는 주 자재 수 ( 대체 채움 환산 포함 · BOM 외 · 대체 카드는 빼고 )
const shortCount = computed(() => materials.value.filter(m => !m.is_extra && !m.substitute_of_idx && m.need_qty > 1e-9 && m.need_qty - covered(m) > 1e-9).length);
// 주 자재 카드의 이번 채움 ( 주 자재 기준 ) = 자기 채움 + 그 대체 카드 채움 × 환산
const covered = (m) => filled(m) + materials.value
    .filter(x => x.substitute_of_idx === m.work_order_material_idx)
    .reduce((s, x) => s + filled(x) * num(x.ratio_to_main), 0);

function toggleTrace(g) { g._trace = !g._trace; }

// ---- 대체재 보기 ( 12-14 ) — 대체 카드는 주 자재의 [대체재 보기] 를 눌렀을 때만 그 아래에 ----
//   펼친 주 자재( work_order_material_idx )는 같은 지시를 다시 불러와도 남긴다 · 대체재로 낸 적이 있거나 채운 수량이 있으면 펼쳐 둔다
const subsOpen = ref(new Set());
let   subsWo   = null;   // 펼침을 기억하는 지시 ( 다른 지시를 열면 비운다 )
const subCount = computed(() => materials.value.reduce((o, m) => { if (m.substitute_of_idx) o[m.substitute_of_idx] = (o[m.substitute_of_idx] ?? 0) + 1; return o; }, {}));
const cardMaterials = computed(() => materials.value.filter(m => !m.substitute_of_idx || subsOpen.value.has(m.substitute_of_idx)));
const subFilled = (mainIdx) => materials.value.some(m => m.substitute_of_idx === mainIdx && filled(m) > 1e-9);
function toggleSubs(mainIdx) {
    const s = new Set(subsOpen.value);
    s.has(mainIdx) ? s.delete(mainIdx) : s.add(mainIdx);
    subsOpen.value = s;
}
function openSubsOf(m) {
    if (!m.substitute_of_idx || subsOpen.value.has(m.substitute_of_idx)) return;
    subsOpen.value = new Set([...subsOpen.value, m.substitute_of_idx]);
}

// ---- BOM 외 자재 ( 11-13 ) — 고르면 그 지시에 자재 줄이 생긴다 ( 서버 ) → 다시 불러와 후보 LOT 을 보여 준다 ----
//   12-14 : 자재 목록 아래 줄 → 머리줄 [BOM 외 자재 추가] 창 ( MaterialExtraAddModal ) · 창에서 [추가] 하면 출고 목록에 'BOM 외' 카드
const modalStore   = useModalStore();
const extraAllowed = ref(false);
const extra        = reactive({ reason: '', busy: false });   // reason : 바코드 스캔으로 BOM 외 자재가 더해질 때의 사유 ( 지금은 비어 있음 )
const canAddExtra  = computed(() => canIssue.value && extraAllowed.value && !!props.routes.extraAdd);
const materialItemIdxs = computed(() => materials.value.map(m => m.item_idx));
// 다시 불러와도 이미 넣어 둔 출고 수량은 남긴다 ( 잔고 행 기준 )
const keepFills = () => Object.fromEntries(materials.value.flatMap(m => m.groups.flatMap(g => g.lots.filter(l => num(l.fill) > 0).map(l => [`${m.work_order_material_idx}:${l.stock_balance_idx}`, l.fill]))));
function restoreFills(saved) {
    materials.value.forEach(m => m.groups.forEach(g => g.lots.forEach(l => {
        const v = saved[`${m.work_order_material_idx}:${l.stock_balance_idx}`];
        if (v === undefined) return;
        l.fill   = v;
        m._open  = true;                          // 채운 칸이 있는 자재는 펼쳐 둔다 ( 접히면 채운 수량이 안 보인다 )
        openSubsOf(m);                            // 대체재에 채웠으면 주 자재의 대체재도 펼친다 ( 12-14 )
        l._scanned = inputMode.value === 'scan';  // 바코드 스캔 방식 : 「스캔한 LOT」 표에 남긴다
    })));
}

// ---- 입력 방식 ( 11-18 ) : BOM 입력( 자재 카드 · 자동 채움 ) / 바코드 스캔( 찍은 만큼만 ) ----
const INPUT_MODES = [{ key: 'bom', label: 'BOM 입력' }, { key: 'scan', label: '바코드 스캔' }];
const MODE_KEY    = 'mes.materialIssue.inputMode';
const readPref    = () => { try { return localStorage.getItem(MODE_KEY) === 'scan' ? 'scan' : 'bom'; } catch { return 'bom'; } };
const scanAllowed = ref(false);
const modePref    = ref(readPref());
const inputMode   = computed(() => canScan.value && modePref.value === 'scan' ? 'scan' : 'bom');
async function setInputMode(key) {
    if (key === modePref.value || planLoading.value) return;
    if (fillTotal.value > 1e-9) {
        const r = await showAlert('입력 방식 바꾸기', '넣어 둔 출고 수량은 지워집니다. 바꿀까요?', 'warning', 'confirm');
        if (!r.isConfirmed) return;
    }
    modePref.value = key;
    try { localStorage.setItem(MODE_KEY, key); } catch { /* 저장 못 해도 그대로 */ }
    resetScan();
    await loadPlan();
    focusScan();
}
const focusScan = () => nextTick(() => { if (inputMode.value === 'scan') scanEl.value?.focus(); });

// 스캔 칸 포커스 지키기 — 스캐너는 포커스가 있는 곳에 글자를 넣는다. 포커스가 빠져 있으면 찍어도 아무 일이 없다
//   되돌리는 때 : 포커스가 아무 데도 없거나( 빈 곳을 누름 ) 이 창 안의 입력 칸이 아닌 것( 단추 · ✕ 등 )에 있을 때
//   그대로 두는 때 : 다른 입력 칸( 수량 · 비고 · 출고일시 … )에 있을 때 · 알림창이 떠 있을 때 · 이 창 밖의 것( 달력 펼침 등 )에 있을 때
const rootEl = ref(null);
// ( 켜는 곳은 맨 아래 — canScan · scanEl 이 선언된 뒤 · 12-03 공통 useScanFocusGuard )
// [새로고침] / [계산 다시] : 스캔 방식은 찍어 둔 수량을 남긴다
function reloadPlan() { return inputMode.value === 'scan' ? reloadKeeping() : loadPlan(); }
const scannedRows = computed(() => materials.value.flatMap(m => m.groups.flatMap(g => g.lots.filter(l => l._scanned).map(l => ({ m, l })))));
function unscan(l) { l.fill = ''; l._scanned = false; }
// 필요( 남은 수량 )보다 많이 찍은 자재 ( 12-03 ) — 「스캔한 LOT」 머리 오른쪽 끝에 빨간 글로 표시만 ( 막지는 않는다 · BOM 외 자재는 필요가 없어 빼고 )
const overScanned = computed(() => materials.value
    .filter(m => !m.is_extra && filled(m) > m.need_qty + 1e-9)
    .map(m => ({ code: m.item_code, over: filled(m) - m.need_qty })));

// ---- 바코드 · QR 스캔 ( 11-18 ) — 찍을 때마다 그 LOT 의 출고 칸 + 1 ( 번호 = 라벨의 바코드 번호 = LOT 번호 ) ----
const scanEl      = ref(null);
const scan        = reactive({ text: '', msg: '', error: false });
const canScan     = computed(() => canIssue.value && scanAllowed.value && !!props.routes.scan && route().has(props.routes.scan));
const scanCache   = new Map();   // 번호 → 서버 답 ( 같은 라벨을 이어 찍을 때 다시 묻지 않는다 )
const scanQueue   = [];          // 스캐너가 빠르게 이어 찍어도 순서대로
let   scanRunning = false;
function resetScan() { scanCache.clear(); scanQueue.length = 0; scan.text = ''; scan.msg = ''; scan.error = false; }
function scanSay(msg, error = false) { scan.msg = msg; scan.error = error; }

function onScanEnter() {
    const no = String(scan.text ?? '').trim();
    scan.text = '';
    if (!no) return;
    scanQueue.push(no);
    runScans();
}
async function runScans() {
    if (scanRunning) return;
    scanRunning = true;
    try {
        while (scanQueue.length) await scanOne(scanQueue.shift());
    } finally {
        scanRunning = false;
    }
}
// 그 LOT 의 잔고 줄 — 아직 잔고가 남은 줄 먼저 ( 같은 LOT 이 창고 둘에 있을 수 있다 )
function scanRows(lotIdx) {
    const rows = [];
    for (const m of materials.value) if (!m.repair_auto) for (const g of m.groups) for (const l of g.lots) if (l.lot_idx === lotIdx) rows.push({ m, l });
    return rows;
}
async function scanOne(no) {
    const woIdx = props.woIdx;
    try {
        let r = scanCache.get(no);
        if (!r) {
            r = (await window.axios.post(route(props.routes.scan), { work_order_idx: woIdx, barcode_no: no, reason: extra.reason?.trim() || null })).data;
            if (woIdx !== props.woIdx) return;   // 그 사이 다른 지시로 바꿨다
            scanCache.set(no, r);
            if (r.added) {
                await reloadKeeping();
                emit('changed');
            }
        }
        let rows = scanRows(r.lot_idx);
        if (!rows.length) {   // 화면이 낡았다 ( 그 사이 입고 등 ) — 한 번 다시 불러와 본다
            await reloadKeeping();
            rows = scanRows(r.lot_idx);
        }
        if (!rows.length) return scanSay(`${r.lot_no} : 이 창에서 낼 수 있는 재고가 없습니다.`, true);
        const hit = rows.find(x => num(x.l.fill) + 1 <= x.l.qty + 1e-9);
        if (!hit) return scanSay(`${r.lot_no} : 잔고( ${fmtNum(rows.reduce((s, x) => s + x.l.qty, 0))} )를 다 채웠습니다.`, true);
        bumpScan(hit.m, hit.l);
        scanSay(`${r.item_code} · ${r.lot_no} → ${fmtNum(num(hit.l.fill))}${r.added ? ' ( BOM 외 자재로 추가 )' : ''}`);
        r.added = false;   // 추가 알림은 처음 한 번만
    } catch (e) {
        scanSay(e.response?.status === 422 ? errorsOf(e) : `${no} : ${errorsOf(e)}`, true);
    }
}
function bumpScan(m, l) {
    l.fill     = String(+(num(l.fill) + 1).toFixed(6));
    l._scanned = true;
    l._hit     = true;
    setTimeout(() => { l._hit = false; }, 700);
    nextTick(() => document.querySelector(`[data-scan-row="${m.work_order_material_idx}:${l.stock_balance_idx}"]`)?.scrollIntoView({ block: 'nearest' }));
}
// 채운 수량을 남기고 다시 불러온다
async function reloadKeeping() {
    const saved = keepFills();
    await loadPlan();
    restoreFills(saved);
}
function openExtra() {
    modalStore.open(MaterialExtraAddModal, {
        modalTitle: `BOM 외 자재 추가 [ ${order.value?.wo_no ?? ''} ]`,
        exclude: materialItemIdxs.value,
        onAdd: addExtra,
    }, { size: 'sm', closeOnClickOutside: false });
}
// 창의 [추가] — 성공하면 '' · 실패하면 오류 문구 ( 창이 Toast 로 보이고 열린 채 )
async function addExtra(it, reason) {
    if (!it || extra.busy) return '';
    extra.busy = true;
    const saved = keepFills();
    try {
        await window.axios.post(route(props.routes.extraAdd), { work_order_idx: props.woIdx, item_idx: it.item_idx, reason });
        await loadPlan();
        restoreFills(saved);
        emit('flash', `${it.item_code} 를 BOM 외 자재로 더했습니다. 수량을 넣고 [출고] 하세요.`, false);
        emit('changed');
        return '';
    } catch (e) {
        return errorsOf(e);
    } finally {
        extra.busy = false;
    }
}
async function removeExtra(m) {
    if (extra.busy || !props.routes.extraRemove) return;
    extra.busy = true;
    const saved = keepFills();
    try {
        await window.axios.post(route(props.routes.extraRemove), { work_order_idx: props.woIdx, work_order_material_idx: m.work_order_material_idx });
        await loadPlan();
        restoreFills(saved);
        emit('changed');
    } catch (e) {
        errorText.value = errorsOf(e);
    } finally {
        extra.busy = false;
    }
}

const planLatest = useLatest();   // 지시를 빠르게 바꿀 때 앞 지시의 늦은 응답이 화면을 덮지 않게 ( 덮이면 앞 지시 자재를 뒤 지시로 출고했다 )
async function loadPlan() {
    const isLatest = planLatest.begin();
    planLoading.value = true;
    errorText.value = '';
    try {
        const [{ data }, hist] = await Promise.all([
            window.axios.get(route(props.routes.plan, props.woIdx)),
            window.axios.get(route(props.routes.history, props.woIdx)),
        ]);
        if (!isLatest()) return;
        order.value     = data.order;
        extraAllowed.value = data.extra_allowed === true;
        scanAllowed.value  = data.scan_allowed === true;
        const scanOn = inputMode.value === 'scan';   // 바코드 스캔 방식 : 자동 채움 없이 빈 칸에서
        if (!['WAIT', 'RUN'].includes(data.order.status)) mode.value = 'return';
        materials.value = (data.materials ?? []).map(m => reactive({
            ...m,
            // 대체 카드 : 12-14 부터 [대체재 보기] 로 보일 때 펼쳐 둔다 ( 자동 채움은 여전히 없음 )
            _open: m.is_extra || m.substitute_of_idx ? true : (m.need_qty > 0 || !m.issued_qty),
            groups: m.groups.map(g => ({ ...g, _trace: false, lots: g.lots.map(l => ({ ...l, fill: l.fill && !scanOn ? String(l.fill) : '', _scanned: false, _hit: false })) })),
        }));
        // 대체재 펼침 ( 12-14 ) : 다른 지시면 비우고 · 대체재로 낸 적이 있는 주 자재는 펼친다
        if (subsWo !== props.woIdx) { subsOpen.value = new Set(); subsWo = props.woIdx; }
        materials.value.filter(m => m.substitute_of_idx && m.issued_qty > 0).forEach(openSubsOf);
        if (props.preferBalanceIdx) preferLot(props.preferBalanceIdx);
        history.value   = hist.data.rows ?? [];
        checked.value   = [];
        form.occurred_at = data.now;
    } catch (e) {
        if (!isLatest()) return;
        order.value = null;
        emit('flash', e.response?.status === 403 ? '권한이 없습니다.' : '출고 정보를 불러오지 못했습니다.', true);
    } finally {
        if (isLatest()) planLoading.value = false;
    }
}

// 고른 LOT 을 먼저 : 그 묶음의 채운 합은 그대로 두고, 그 LOT → 나머지( 원래 순서 ) 로 다시 나눈다
function preferLot(balanceIdx) {
    for (const m of materials.value) {
        for (const g of m.groups) {
            const first = g.lots.find(l => l.stock_balance_idx === balanceIdx);
            if (!first) continue;
            let left = g.lots.reduce((s, l) => s + num(l.fill), 0);
            for (const l of [first, ...g.lots.filter(x => x !== first)]) {
                const take = Math.min(l.qty, left);
                l.fill = take > 1e-9 ? String(+take.toFixed(6)) : '';
                left -= take;
            }
            m._open = true;
            openSubsOf(m);
        }
    }
}

function errorsOf(e) {
    const s = e.response?.status;
    return s === 422 ? Object.values(e.response.data.errors ?? {}).flat().join(' / ') : s === 403 ? '권한이 없습니다.' : '처리하지 못했습니다.';
}

async function save() {
    const lines = [];
    for (const m of materials.value) {
        for (const g of m.groups) {
            for (const l of g.lots) {
                if (num(l.fill) > 0) lines.push({ work_order_material_idx: m.work_order_material_idx, stock_balance_idx: l.stock_balance_idx, qty: String(l.fill) });
            }
        }
    }
    if (!lines.length || planLoading.value || order.value?.work_order_idx !== props.woIdx) return;   // 화면의 지시 = 고른 지시일 때만
    if (materials.value.some(m => m.groups.some(g => g.lots.some(over)))) {
        errorText.value = 'LOT 잔고보다 많이 낼 수 없습니다. ( 빨간 칸 )';
        return;
    }
    saving.value = true;
    errorText.value = '';
    try {
        const { data } = await window.axios.post(route(props.routes.save), {
            work_order_idx: props.woIdx, occurred_at: form.occurred_at, remark: form.remark || null, lines,
        });
        const base = `${data.txn_no} 출고했습니다.`;
        emit('flash', data.warnings?.length ? `${base} ⚠ ${data.warnings.join(' / ')}` : base, false);
        form.remark = '';
        resetScan();
        await loadPlan();
        emit('changed');
        focusScan();
    } catch (e) {
        errorText.value = errorsOf(e);
    } finally {
        saving.value = false;
    }
}

async function cancelChecked() {
    const target = history.value.filter(r => checked.value.includes(r.stock_txn_line_idx));
    if (!target.length) return;
    const names = target.slice(0, 3).map(r => `${r.item_code} ${r.lot_no ?? ''}`).join(', ') + (target.length > 3 ? ` 외 ${target.length - 3}건` : '');
    const r = await showAlert('출고 취소', `${target.length}건( ${names} )의 출고를 취소합니다.\n자재는 출고한 창고로 돌아갑니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    saving.value = true;
    try {
        const { data } = await window.axios.post(route(props.routes.cancel), {
            work_order_idx: props.woIdx, stock_txn_line_idxs: target.map(x => x.stock_txn_line_idx),
        });
        emit('flash', `${data.canceled}건의 출고를 취소했습니다.`, false);
        await loadPlan();
        emit('changed');
    } catch (e) {
        emit('flash', errorsOf(e), true);
    } finally {
        saving.value = false;
    }
}

// 출고일시 수정 ( 11-25 · 이력 표의 일시 칸에서 그 자리에서 — InlineDateEdit ) — 전표 단위 ( 같은 전표의 다른 줄도 같이 옮겨진다 )
const canEditDate = computed(() => props.canWrite && !!props.routes.editDate && route().has(props.routes.editDate));
const dateUrl     = computed(() => canEditDate.value ? route(props.routes.editDate) : '');
const dateWarning = (h) => stockTxnDateWarning({ row: h, rows: history.value });
async function onDateSaved() { await loadPlan(); emit('changed'); }

watch(() => props.woIdx, async () => { order.value = null; form.remark = ''; resetScan(); await loadPlan(); focusScan(); }, { immediate: true });


defineExpose({ reload: loadPlan });
// 스캔 칸 포커스 지키기 : 바코드 스캔 방식 + 출고 탭일 때만 ( 12-03 · 공통 useScanFocusGuard — 외주 출고 자재와 같이 )
useScanFocusGuard(scanEl, () => rootEl.value, () => inputMode.value === 'scan' && mode.value === 'issue');
</script>
