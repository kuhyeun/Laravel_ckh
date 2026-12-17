<!-- 스타일 가이드 ( 개발 메뉴 · 권한 레벨 0 ) — 규칙 원본 : packages/mes-core/docs/style-guide.md
     - 이 화면은 규칙을 **살아 있는 예시**로 보여 주고 코드를 복사하게 한다. 규칙 글은 md 에만 ( 두 군데 쓰지 않는다 )
     - 구역 : 화면 틀 · 좌우 분할 · 모달 · 알림 · 상태 색 · 색 팔레트 · 숫자 · 부품( 예전 UI Kit ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <!-- 버튼 줄 -->
        <div class="flex items-center gap-1 pb-2 shrink-0">
            <code class="text-xs text-gray-400 hidden md:inline">규칙 : packages/mes-core/docs/style-guide.md</code>
        </div>

        <nav class="flex flex-wrap gap-1 text-sm pb-2 mb-1 border-b shrink-0">
            <a v-for="s in SECTIONS" :key="s.id" :href="'#' + s.id" class="px-3 py-1 rounded-md text-gray-600 hover:bg-gray-100 transition-colors">{{ s.label }}</a>
        </nav>

        <!-- 본문 ( 내부 스크롤 ) -->
        <div class="flex-1 min-h-0 overflow-y-auto pt-4 pr-1 space-y-12">

            <!-- 1. 화면 틀 -->
            <section id="layout" class="scroll-mt-4">
                <SectionHead title="화면 틀 — 3단" note="버튼 줄 → 검색바 → 본문 ( 제목은 상단 ). 본문만 늘어나고 넘치면 본문 안에서 스크롤 ( md §1 ~ §3 )" />
                <ShowcaseCard title="목록 + 모달 ( 가장 흔한 화면 )" :code="code.layout">
                    <div class="w-full h-[440px] flex flex-col border border-dashed border-gray-300 p-3 bg-white">
                        <div class="flex items-center gap-1 pb-2 shrink-0">
                            <BaseButton variant="primary" @click="openDemoModal('lg')">+ 등록</BaseButton>
                            <BaseButton variant="danger" :disabled="!checked.length" @click="showFlash(`${checked.length}건을 미사용 처리했습니다. ( 예시 )`)">삭제</BaseButton>
                        </div>

                        <SearchBar :model-value="search" :fields="DEMO_FIELDS" :date-bases="[{ value: 'created', label: '등록일' }]" :blank="() => ({ kind: '' })" @search="runSearch">
                            <BaseSelect v-model="search.kind" :options="KIND_FILTER" class="w-32" />
                        </SearchBar>

                        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                                <span class="text-sm font-semibold text-gray-600">품목 목록 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                                <div class="flex items-center gap-1.5">
                                    <GridSettingButton :grid="demoGrid" />
                                    <ExcelExportButton :rows="found" :columns="columns" :grid="demoGrid" filename="스타일가이드_예시" />
                                </div>
                            </div>
                            <div class="flex-1 min-h-0 flex flex-col">
                                <DataGrid ref="demoGrid" setting-key="demo" class="flex-1" :data="pageRows" :columns="columns" :options="{ rowHeaders: 'checkbox' }" :pagination="paging"
                                    empty-text="조건에 맞는 품목이 없습니다." @row-click="() => openDemoModal('lg')" @select="sel => checked = sel" @page="onPage" />
                            </div>
                        </div>
                    </div>
                </ShowcaseCard>
            </section>

            <!-- 2. 좌우 분할 -->
            <section id="split" class="scroll-mt-4">
                <SectionHead title="좌우 분할" note="왼쪽에서 고르고 오른쪽에서 처리 — 왼쪽 1 : 오른쪽 3 ( flex-[1] · flex-[3] — 모든 목록 · 상세 화면 같게 · 11-12 )" />
                <ShowcaseCard title="목록 + 상세" :code="code.split">
                    <div class="w-full h-[320px] flex gap-3 border border-dashed border-gray-300 p-3 bg-white">
                        <div class="flex-[1] min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                            <div class="px-3 py-2 bg-gray-50/70 shrink-0 text-sm font-semibold text-gray-600">작업지시 · <span class="text-xs text-gray-400">{{ SPLIT_ROWS.length }} 건</span></div>
                            <div class="flex-1 min-h-0 overflow-y-auto">
                                <button v-for="r in SPLIT_ROWS" :key="r.no" type="button" class="w-full text-left px-3 py-2 border-b text-sm"
                                    :class="picked?.no === r.no ? 'bg-blue-50' : 'hover:bg-gray-50'" @click="picked = r">
                                    {{ r.no }} <span class="text-xs text-gray-400">{{ r.item }}</span>
                                </button>
                            </div>
                        </div>
                        <div class="flex-[3] min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                            <div v-if="!picked" class="flex-1 flex items-center justify-center text-sm text-gray-400">왼쪽에서 작업지시를 고르세요.</div>
                            <template v-else>
                                <div class="px-3 py-2 bg-gray-50/70 shrink-0 flex items-center gap-3">
                                    <span class="text-sm font-semibold">{{ picked.no }}</span>
                                    <span class="text-sm text-gray-600">{{ picked.item }} · 지시 {{ fmtQty(picked.qty, 'EA') }}</span>
                                    <div class="flex-1"></div>
                                    <BaseButton variant="secondary" @click="picked = null">닫기</BaseButton>
                                </div>
                                <div class="flex-1 min-h-0 overflow-y-auto p-3 space-y-2 text-sm text-gray-600">
                                    <p v-for="n in 12" :key="n">상세 내용 {{ n }} — 넘치면 이 칸만 스크롤</p>
                                </div>
                            </template>
                        </div>
                    </div>
                </ShowcaseCard>
            </section>

            <!-- 2-1. 얇은 목록 -->
            <section id="thin" class="scroll-mt-4">
                <SectionHead title="얇은 표 목록" note="패널 · 모달 안의 짧은 목록 ( 이력 · 줄 ) — 주인공 목록 · 페이징 · 정렬이 필요하면 DataGrid ( md §5-1 ) · 너비를 정하는 표는 table-fixed + colgroup" />
                <ShowcaseCard title="반납 이력 모양 — 체크 · 취소 줄 · 빈 목록 · 강조" :code="code.thin">
                    <div class="w-full border border-dashed border-gray-300 bg-white">
                        <div class="border-t border-gray-200 max-h-56 flex flex-col">
                            <div class="flex items-center gap-2 px-3 py-1.5 bg-gray-50/70">
                                <span class="text-sm font-semibold text-gray-600">반납 이력 <span class="text-xs text-gray-400">{{ THIN_ROWS.length }} 줄</span></span>
                                <div class="flex-1"></div>
                                <BaseButton variant="danger" :disabled="!thinChecked.length" @click="showFlash(`${thinChecked.length}줄의 반납을 취소했습니다. ( 예시 )`)">반납 취소</BaseButton>
                            </div>
                            <div class="overflow-auto">
                                <table class="w-full min-w-[752px] table-fixed text-xs">
                                    <colgroup>
                                        <col class="w-8"><col class="w-32"><col class="w-36">
                                        <col><col class="w-32">
                                        <col class="w-28"><col class="w-12">
                                    </colgroup>
                                    <thead class="text-gray-400 sticky top-0 bg-white">
                                        <tr>
                                            <th></th><th class="text-left font-normal px-1">전표</th><th class="text-left font-normal px-1">반납일시</th>
                                            <th class="text-left font-normal px-1">자재</th><th class="text-left font-normal px-1">LOT</th>
                                            <th class="text-right font-normal px-1">수량</th><th class="text-center font-normal px-1">상태</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="r in THIN_ROWS" :key="r.id" class="border-t border-gray-100"
                                            :class="[r.status === 'CANCELED' ? 'text-gray-400 line-through' : '', r.focus ? 'bg-amber-50' : '']">
                                            <td><input v-if="r.status === 'DONE'" type="checkbox" class="row-check" :value="r.id" v-model="thinChecked" /></td>
                                            <td class="px-1 py-0.5">{{ r.txn_no }}</td>
                                            <td class="px-1">{{ r.at }}</td>
                                            <td class="px-1 truncate" :title="r.item">{{ r.item }}</td>
                                            <td class="px-1">{{ r.lot }}</td>
                                            <td class="px-1 text-right">{{ fmtQty(r.qty, 'EA') }}</td>
                                            <td class="px-1 text-center"><span v-if="r.status === 'CANCELED'" class="inline-block px-1.5 rounded bg-red-50 text-red-600 no-underline">취소</span><template v-else>반납</template></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <table class="w-full text-xs border-t border-gray-200">
                            <tbody><tr><td class="px-2 py-2 text-center text-gray-400">반납 이력이 없습니다. ( 빈 목록일 때 )</td></tr></tbody>
                        </table>
                    </div>
                </ShowcaseCard>
                <ShowcaseCard title="PickTable · PickedList — 고르는 얇은 표 ( 줄 누르기 · 오른쪽 선택 목록 · 더 불러오기 — 체크박스 없음 ) · 12-11" :code="code.pickTable" class="mt-4">
                    <div class="w-full grid md:grid-cols-2 gap-3">
                        <div>
                            <p class="mb-1 text-xs text-gray-500">하나 고르기 / 작은 표 : 줄 누르기 = 고르기 · 바로 넣기 ( activeKey 강조 ) · 흐린 줄 = 고를 수 없음 ( rowDisabled )</p>
                            <div class="border rounded max-h-56 overflow-auto bg-white">
                                <PickTable :columns="PICK_COLUMNS" :rows="PICK_ROWS.slice(0, 6)" row-key="id" :active-key="pickActive" :row-disabled="r => r.qty <= 0"
                                    @row-click="r => pickActive = r.id" />
                            </div>
                        </div>
                        <div>
                            <p class="mb-1 text-xs text-gray-500">큰 창 여러 개 : 줄 누르기 → 오른쪽 PickedList ( 체크박스 없음 · 다시 누르면 빼기 ) · 10 개씩 [더 불러오기]</p>
                            <div class="flex gap-2">
                                <div class="flex-1 min-w-0 border rounded max-h-56 overflow-auto bg-white">
                                    <PickTable :columns="PICK_COLUMNS" :rows="PICK_ROWS.slice(0, pickShown)" row-key="id" :picked="pickSel.map(r => r.id)"
                                        :row-disabled="r => r.qty <= 0" :has-more="pickShown < PICK_ROWS.length" :total="PICK_ROWS.length"
                                        @row-click="r => pickSel.push(r)" @unpick="r => pickSel = pickSel.filter(x => x.id !== r.id)" @load-more="pickShown += 10" />
                                </div>
                                <PickedList class="w-44 shrink-0 max-h-56" :items="pickSel" item-key="id" :title="r => r.lot" :sub="r => `${r.item} · ${fmtQty(r.qty, 'EA')}`"
                                    @remove="r => pickSel = pickSel.filter(x => x.id !== r.id)" @clear="pickSel = []" />
                            </div>
                            <div class="mt-1 flex justify-end"><BaseButton variant="primary" :disabled="!pickSel.length" @click="showFlash(`${pickSel.length} 개를 넣었습니다. ( 예시 )`); pickSel = []">선택한 것 넣기{{ pickSel.length ? ` ( ${pickSel.length} )` : '' }}</BaseButton></div>
                        </div>
                    </div>
                </ShowcaseCard>
            </section>

            <!-- 3. 모달 -->
            <section id="modal" class="scroll-mt-4">
                <SectionHead title="등록 · 수정 모달" note="칸 grid 4열 · 라벨 위 · 필수 * · 오류는 칸 밑 · 아래 버튼 줄 고정 ( md §6 )" />
                <div class="grid gap-4 md:grid-cols-2">
                    <ShowcaseCard title="크기 — md 칸 몇 개 / lg 보통 / xl 탭 · 줄 목록" :code="code.modal">
                        <BaseButton variant="secondary" @click="openDemoModal('md')">md 600</BaseButton>
                        <BaseButton variant="secondary" @click="openDemoModal('lg')">lg 800</BaseButton>
                        <BaseButton variant="secondary" @click="openDemoModal('xl')">xl 1140</BaseButton>
                    </ShowcaseCard>
                    <ShowcaseCard title="칸 · 라벨 · 필수 · 오류 — FormField · FieldError · UserSelect · ModalFooter · useFormErrors ( 11-23 · 오류는 Toast + 포커스 12-11 )" :code="code.field">
                        <div class="w-full text-sm">
                            <div class="grid grid-cols-3 gap-x-4 gap-y-3">
                                <FormField label="품번" required :error="fieldErr">
                                    <BaseInput v-model="fieldDemo" class="w-full" />
                                </FormField>
                                <FormField label="검사자" required>
                                    <UserSelect v-model="userDemo" :users="DEMO_USERS" placeholder="검사자 선택" class="w-full" />
                                </FormField>
                                <FormField label="비고" hint="읽기 전용이면 끈다">
                                    <BaseInput class="w-full" disabled />
                                </FormField>
                            </div>
                            <ModalFooter>
                                <template #left><BaseButton size="sm" variant="danger">삭제</BaseButton></template>
                                <BaseButton size="sm" variant="secondary">닫기</BaseButton>
                                <BaseButton size="sm" variant="primary" @click="fieldErr = ['이미 있는 품번입니다.']">저장 ( 오류 보기 )</BaseButton>
                            </ModalFooter>
                        </div>
                    </ShowcaseCard>
                </div>
            </section>

            <!-- 4. 알림 · 확인 -->
            <section id="feedback" class="scroll-mt-4">
                <SectionHead title="알림 · 확인" note="처리 결과는 Toast ( useToast — 모달 안은 그 자리 문구 useFlash ), 되돌리기 어려운 동작 전에는 확인창 ( md §7 )" />
                <div class="grid gap-4 md:grid-cols-2">
                    <ShowcaseCard title="Toast 알림 — 오른쪽 위에 뜬다 ( 마우스를 올리면 멈춤 · 누르면 닫힘 )" :code="code.flash">
                        <BaseButton variant="secondary" @click="showFlash('저장했습니다.')">성공</BaseButton>
                        <BaseButton variant="secondary" @click="showFlash('출고했습니다.', false, ['재고가 계산 소요보다 적습니다.'])">성공 + 경고</BaseButton>
                        <BaseButton variant="secondary" @click="showFlash('권한이 없습니다.', true)">오류</BaseButton>
                    </ShowcaseCard>
                    <ShowcaseCard title="확인창 — 무엇이 어떻게 되는지 쓴다" :code="code.confirm">
                        <BaseButton variant="danger" @click="confirmDemo">출고 취소</BaseButton>
                    </ShowcaseCard>
                </div>
            </section>

            <!-- 5. 상태 색 -->
            <section id="status" class="scroll-mt-4">
                <SectionHead title="상태 색" note="값 · 이름 · 색은 모듈의 *Codes.js 한 곳에 — 화면에 색을 직접 쓰지 않는다 ( md §7 )" />
                <ShowcaseCard title="뜻별 색" :code="code.status">
                    <div v-for="t in STATUS_TONES" :key="t.color" class="flex items-center gap-2 pr-4">
                        <span class="font-semibold text-sm" :style="{ color: t.color }">{{ t.label }}</span>
                        <span class="text-xs text-gray-400">{{ t.meaning }} · {{ t.color }}</span>
                    </div>
                </ShowcaseCard>
            </section>

            <!-- 5-1. 색 팔레트 -->
            <section id="palette" class="scroll-mt-4">
                <SectionHead title="색 팔레트" note="Tailwind 기본 5계열만 · HEX 를 손으로 치지 않는다 — 클래스 / theme() / @core/Utils/colors ( md §7-1 ) · 칸을 누르면 이름 복사" />
                <ShowcaseCard title="쓰는 색 전부" :code="code.palette">
                    <div class="w-full space-y-4">
                        <div v-for="f in PALETTE" :key="f.family">
                            <p class="text-xs text-gray-500 mb-1.5"><b class="text-gray-700">{{ f.label }}</b> · {{ f.note }}</p>
                            <div class="flex flex-wrap gap-2">
                                <button v-for="c in f.colors" :key="c.key" type="button" :title="`${c.key} 복사`"
                                    class="w-[112px] text-left rounded-md border border-gray-200 overflow-hidden hover:border-gray-400 transition-colors"
                                    @click="copyColor(c.key)">
                                    <span class="block h-10 border-b border-gray-200" :style="{ background: c.hex }"></span>
                                    <span class="block px-2 py-1 leading-tight">
                                        <span class="block text-xs font-semibold text-gray-700">{{ c.tw }}</span>
                                        <span class="block text-[11px] text-gray-400">{{ c.hex }}</span>
                                        <span class="block text-[11px] text-blue-700">{{ c.key }}</span>
                                    </span>
                                </button>
                            </div>
                        </div>
                    </div>
                </ShowcaseCard>
            </section>

            <!-- 6. 숫자 · 날짜 -->
            <section id="format" class="scroll-mt-4">
                <SectionHead title="숫자 · 날짜" note="천 단위 · 소수 최대 6 자리 · 오른쪽 정렬 / 해당 없음은 — ( md §8 )" />
                <ShowcaseCard title="@core/Utils/format" :code="code.format">
                    <table class="text-sm">
                        <tbody>
                            <tr v-for="f in FORMAT_DEMO" :key="f.call" class="border-b last:border-b-0">
                                <td class="pr-6 py-1 text-xs text-gray-500">{{ f.call }}</td>
                                <td class="py-1 text-right font-semibold">{{ f.value }}</td>
                            </tr>
                        </tbody>
                    </table>
                </ShowcaseCard>
            </section>

            <!-- 6-1. 날짜 · 일시 선택 -->
            <section id="picker" class="scroll-mt-4">
                <SectionHead title="날짜 · 일시 선택" note="BaseDatePicker — 모든 날짜 · 일시 입력. 값은 문자열 2026-10-29 / 2026-10-29T15:00 ( md §8 )" />
                <div class="grid gap-4 md:grid-cols-2">
                    <ShowcaseCard title="날짜 · 일시" :code="code.picker">
                        <div class="w-full grid grid-cols-2 gap-3 text-sm">
                            <div><label class="block text-[13px] text-black font-medium mb-1">날짜</label><BaseDatePicker v-model="pick.d" /></div>
                            <div><label class="block text-[13px] text-black font-medium mb-1">일시</label><BaseDatePicker v-model="pick.dt" mode="datetime" /></div>
                            <p class="col-span-2 text-xs text-gray-400">값 : {{ pick.d || '( 빈 값 )' }} · {{ pick.dt || '( 빈 값 )' }}</p>
                        </div>
                    </ShowcaseCard>
                    <ShowcaseCard title="검색바 · 패널 머리 ( 입력 · 선택은 모두 md 32px — 11-25 )" :code="code.pickerSm">
                        <BaseDatePicker v-model="pick.from" size="md" />
                        <span class="text-gray-400">~</span>
                        <BaseDatePicker v-model="pick.to" size="md" />
                        <BaseDatePicker v-model="pick.dt2" mode="datetime" size="md" />
                    </ShowcaseCard>
                    <ShowcaseCard title="지우기 · 빈 값 안내 · 비활성" :code="code.pickerMore">
                        <div class="w-full grid grid-cols-3 gap-3">
                            <BaseDatePicker v-model="pick.empty" clearable placeholder="날짜 선택" />
                            <BaseDatePicker v-model="pick.emptyDt" mode="datetime" clearable placeholder="일시 선택" />
                            <BaseDatePicker v-model="pick.d" disabled />
                        </div>
                    </ShowcaseCard>
                </div>
            </section>

            <!-- 6-1. 월 달력 ( MonthCalendar ) -->
            <section id="calendar" class="scroll-mt-4">
                <SectionHead title="월 달력" note="MonthCalendar — 기간 막대 · 끌어 날짜 옮기기 · 체크 · 빈 날짜 누르기 ( 생산계획 ) · 그 달 1일 ~ 마지막 날이 든 주 ( md §5-2 )" />
                <ShowcaseCard title="기간 막대 — 막대를 끌어 보세요 ( 예시 · 저장 안 함 / 파란색 - 이동 가능, 초록색 - 이동 불가 )" :code="code.calendar">
                    <div class="w-full flex flex-col gap-2">
                        <div class="flex items-center gap-2">
                            <BaseButton variant="secondary" @click="cal.month = shiftOf(cal.month, -1)">◀</BaseButton>
                            <span class="w-28 text-center font-semibold">{{ monthLabelOf(cal.month) }}</span>
                            <BaseButton variant="secondary" @click="cal.month = shiftOf(cal.month, 1)">▶</BaseButton>
                            <span class="text-xs text-gray-400">고른 막대 {{ cal.checked.size }}</span>
                        </div>
                        <MonthCalendar class="h-[420px] border border-gray-200" :month="cal.month" :items="cal.items"
                            :bar-style="it => ({ background: it.done ? STATUS_COLOR.done : COLORS.blue300, color: it.done ? COLORS.white : COLORS.gray800 })"
                            :bar-text="it => it.text" :bar-title="it => `${it.text}\n${it.start_date} ~ ${it.end_date}`"
                            :movable="it => !it.done" :selectable="() => true" :checked="cal.checked" day-clickable
                            @item-click="it => showFlash(`${it.text} 을 눌렀습니다. ( 예시 — 화면은 수정 창을 연다 )`)"
                            @day-click="d => showFlash(`${d} 를 눌렀습니다. ( 예시 — 화면은 그 날로 등록 )`)"
                            @move="(it, start, end) => { Object.assign(it, { start_date: start, end_date: end }); showFlash(`${it.text} : ${start} ~ ${end} ( 예시 )`); }"
                            @toggle="it => cal.checked.has(it.id) ? cal.checked.delete(it.id) : cal.checked.add(it.id)" />
                    </div>
                </ShowcaseCard>
            </section>

            <!-- 6-2. 고르기 ( 공통 — 12-01 추가 ) -->
            <section id="choose" class="scroll-mt-4">
                <SectionHead title="고르기" note="거래처 · 창고 · 단위 · 품목 · 공정 · 여러 개 · 긴 목록 — 고르는 곳은 모두 이것을 쓴다 ( 선택지는 서버가 거른 목록을 넘긴다 · 예시는 화면 안 데이터 )" />
                <div class="grid gap-4 md:grid-cols-2">
                    <ShowcaseCard title="PartnerSelect · WarehouseSelect · UnitSelect" :code="code.choose">
                        <div class="w-full grid grid-cols-3 gap-3 text-sm">
                            <div><label class="block text-[13px] text-black font-medium mb-1">거래처 ( [🔍] 큰 찾기 )</label><PartnerSelect v-model="ch.partner" :options="DEMO_PARTNERS" placeholder="거래처 선택" class="w-full" /></div>
                            <div><label class="block text-[13px] text-black font-medium mb-1">창고</label><WarehouseSelect v-model="ch.wh" :options="DEMO_WAREHOUSES" placeholder="창고 선택" /></div>
                            <div><label class="block text-[13px] text-black font-medium mb-1">단위 ( 코드관리 UNIT )</label><UnitSelect v-model="ch.unit" /></div>
                            <div><label class="block text-[13px] text-black font-medium mb-1">조회 조건 ( 전체 )</label><PartnerSelect v-model="ch.partnerAll" :options="DEMO_PARTNERS" all-label="고객사 전체" class="w-full" /></div>
                            <div class="col-span-2"><label class="block text-[13px] text-black font-medium mb-1">선택지에 없는 지금 값 ( 미사용 )</label><PartnerSelect v-model="ch.partnerOld" :options="DEMO_PARTNERS" :current="{ partner_name: '옛 거래처' }" class="w-full" /></div>
                        </div>
                    </ShowcaseCard>
                    <ShowcaseCard title="ItemPicker · ProcessPicker — 칸을 누르면 찾기 · [🔍] 큰 찾기 창" :code="code.itemPicker">
                        <div class="w-full grid grid-cols-2 gap-3 text-sm">
                            <div><label class="block text-[13px] text-black font-medium mb-1">품목 ( 목록 모드 · 대분류 배지 )</label><ItemPicker v-model="ch.item" :options="DEMO_ITEMS" show-type /></div>
                            <div><label class="block text-[13px] text-black font-medium mb-1">공정</label><ProcessPicker v-model="ch.process" :processes="DEMO_PROCESSES" /></div>
                            <p class="col-span-2 text-xs text-gray-400">찾기 : 띄어 쓴 낱말이 모두 품번 · 품명 · 재질 · 규격 어딘가에 ( 규격은 공백 · 대소문자 · x / × 무시 ) · 실제 화면은 서버 모드 <code>:remote="{ types: ['PRODUCT'] }"</code></p>
                        </div>
                    </ShowcaseCard>
                    <ShowcaseCard title="MultiSelect ( 여러 개 · 첫 값 = 대표 ) · ListSelect ( 펼친 목록 높이 )" :code="code.multi">
                        <div class="w-full grid grid-cols-2 gap-3 text-sm">
                            <div><label class="block text-[13px] text-black font-medium mb-1">작업자 ( 여러 명 )</label><MultiSelect v-model="ch.workers" :options="DEMO_WORKERS" first-tag="대표" placeholder="작업자" /></div>
                            <div><label class="block text-[13px] text-black font-medium mb-1">날 ( 15줄씩 )</label><ListSelect v-model="ch.day" :options="DEMO_DAYS" :visible="8" placeholder="날 선택" /></div>
                            <p class="col-span-2 text-xs text-gray-400">고른 값 : {{ ch.workers.join(', ') || '( 없음 )' }} · {{ ch.day || '( 없음 )' }}</p>
                        </div>
                    </ShowcaseCard>
                    <ShowcaseCard title="KeywordField — 검색바 밖( 패널 · 창 안 목록 )의 검색 조건 + 검색어 ( placeholder 는 늘 「검색어를 입력하세요」 )" :code="code.keywordField">
                        <KeywordField v-model="ch.kw" v-model:field="ch.kwField" :fields="[{ value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }]" @enter="showFlash(`${ch.kwField || '통합검색'} : ${ch.kw} ( 예시 )`)" />
                    </ShowcaseCard>
                    <ShowcaseCard title="SpecField — 규격 칸 한 덩어리 ( 라벨 + Φ 복사 + 규격 찾기 · plain 이면 글자 칸 ) — 규격 입력은 이것으로" :code="code.specField">
                        <div class="grid grid-cols-2 gap-3 w-[560px]">
                            <SpecField v-model="ch.spec" />
                            <SpecField v-model="ch.spec2" plain placeholder="예: D6 x 50L" />
                        </div>
                    </ShowcaseCard>
                    <ShowcaseCard title="SymbolInsert — 규격 라벨 옆 Φ 넣기 + 복사 ( 누르면 그 칸의 커서 자리에 · 규격 찾기 칸은 목록도 열림 )" :code="code.symbolCopy">
                        <FormField label="규격" class="w-72"><template #label-extra><SymbolInsert /></template><BaseInput class="w-full" placeholder="예: Φ10×1000" /></FormField>
                    </ShowcaseCard>
                    <ShowcaseCard title="큰 찾기 창 — 단추에서 바로 열 때 ( ItemSearchModal · PartnerSearchModal · ProcessSearchModal )" :code="code.searchModal">
                        <BaseButton variant="secondary" @click="openItemSearch">품목 찾기</BaseButton>
                        <BaseButton variant="secondary" @click="openItemSearch(true)">품목 여러 개</BaseButton>
                        <BaseButton variant="secondary" @click="openPartnerSearch">거래처 찾기</BaseButton>
                        <BaseButton variant="secondary" @click="openProcessSearch">공정 찾기</BaseButton>
                    </ShowcaseCard>
                </div>
            </section>

            <!-- 6-3. 입력 · 파일 · 일정 ( 공통 — 12-01 추가 ) -->
            <section id="extra" class="scroll-mt-4">
                <SectionHead title="입력 · 파일 · 일정" note="날짜 고치기 · 날짜 + 적용 · 점검 주기 · 첨부 · 엑셀 일괄 등록 · 간트" />
                <div class="grid gap-4 md:grid-cols-2">
                    <ShowcaseCard title="InlineDateEdit — 등록한 기록의 날짜 [수정] ( 작은 창 DateEditDialog )" :code="code.inlineDate">
                        <div class="w-full space-y-2 text-sm">
                            <p>입고일시 · <InlineDateEdit value="2026-11-24 14:58" label="입고일시" target="RC-261124-001 · 예시" url="/__styleguide_demo" :can-edit="true" /></p>
                            <p>작업 시간 · <InlineDateEdit display="2026-11-24 14:58 ~ 16:58" label="작업 시간" target="예시 실적" url="/__styleguide_demo"
                                :fields="[{ key: 'started_at', label: '작업 시작', mode: 'datetime', value: '2026-11-24 14:58', required: false }, { key: 'worked_at', label: '작업 종료', mode: 'datetime', value: '2026-11-24 16:58' }]" /></p>
                            <p>권한 없음 · <InlineDateEdit value="2026-11-24" mode="date" url="/__styleguide_demo" :can-edit="false" /></p>
                            <p class="text-xs text-gray-400">예시라 [저장]은 실패합니다 ( 실제 화면은 url · payload 로 저장 → 토스트 + saved ) · warning 을 주면 저장 전 확인 창</p>
                        </div>
                    </ShowcaseCard>
                    <ShowcaseCard title="DateApplyInput — 날짜 + 적용 단추 한 덩어리 ( 납품일 일괄 )" :code="code.dateApply">
                        <DateApplyInput v-model="ex.applyDate" button-text="빈 칸에 적용" @apply="v => showFlash(`${v} 을 빈 칸에 적용했습니다. ( 예시 )`)" />
                        <DateApplyInput v-model="ex.applyDt" mode="datetime" button-text="적용" variant="primary" @apply="v => showFlash(`${v} ( 예시 )`)" />
                    </ShowcaseCard>
                    <ShowcaseCard title="CheckCycleField — 점검 기준 · 기준날짜 · 다음 점검일 ( 설비 · 계측기 )" :code="code.checkCycle">
                        <div class="w-full max-w-md"><CheckCycleField v-model:cycle="ex.cycle" v-model:base="ex.base" /></div>
                    </ShowcaseCard>
                    <ShowcaseCard title="AttachFiles — 첨부 ( 끌어다 놓기 · 구분 · 받기 · 삭제 / 저장 전 deferred )" :code="code.attach">
                        <div class="w-full"><AttachFiles deferred ref-type="item" :ref-id="null" category="CERT" /></div>
                        <p class="w-full text-xs text-gray-400">예시는 저장 전( deferred ) 모양 — 파일을 골라도 화면에만 담긴다 · 실제 화면은 저장 뒤 flush( 번호 ) 로 올린다 · fixed-category · only-category · readonly</p>
                    </ShowcaseCard>
                    <ShowcaseCard title="ExcelImportButton — 엑셀 일괄 등록 ( 양식 받기 → 올리기 → 검사 → 반영 )" :code="code.excelImport">
                        <ExcelImportButton layout="item.import" validate-route="config.item.import.validate" commit-route="config.item.import.commit" filename="품목_일괄등록" />
                        <span class="text-xs text-gray-400">예시는 품목관리 양식 그대로 — [반영] 까지 누르면 실제로 등록됩니다</span>
                    </ShowcaseCard>
                    <ShowcaseCard title="GanttTimeline — 행 × 날짜 기간 막대 ( 생산일정 ) · 막대를 끌어 보세요" :code="code.gantt" class="md:col-span-2">
                        <GanttTimeline class="w-full h-[260px] border border-gray-200" :rows="GANTT_ROWS" :items="gantt.items" :from="gantt.from" :days="10" :day-width="70" :label-width="120" row-title="설비"
                            :bar-text="it => it.text" :bar-title="it => `${it.text}\n${it.start_date} ~ ${it.end_date}`" :progress="it => it.pct" :flagged="it => it.late"
                            :movable="() => true" @move="(it, m) => { Object.assign(it, { row_id: m.rowId, start_date: m.start, end_date: m.end }); showFlash(`${it.text} → ${m.rowId} · ${m.start} ~ ${m.end} ( 예시 )`); }"
                            @item-click="it => showFlash(`${it.text} 을 눌렀습니다. ( 예시 )`)" />
                    </ShowcaseCard>
                </div>
            </section>

            <!-- 7. 부품 ( 예전 UI Kit ) -->
            <section id="parts" class="scroll-mt-4">
                <SectionHead title="부품" note="Select · Input · Checkbox · Button — props 는 docs/screens/01-공통컴포넌트.md" />
                <div class="grid gap-4 md:grid-cols-2">
                    <ShowcaseCard title="Select" :code="code.select">
                        <BaseSelect v-model="demoVal" :options="DEMO_OPTIONS" class="w-40" />
                        <BaseSelect v-model="emptyVal" :options="DEMO_OPTIONS" placeholder="선택하세요" class="w-40" />
                        <BaseSelect v-model="demoVal" :options="DEMO_OPTIONS" disabled class="w-40" />
                    </ShowcaseCard>
                    <ShowcaseCard title="Input" :code="code.input">
                        <BaseInput v-model="text" placeholder="값을 입력하세요" class="w-48" />
                        <BaseInput type="number" v-model="num" class="w-28 text-right" :select-on-focus="true" />
                        <BaseInput size="md" v-model="text" placeholder="검색바" class="w-36" />
                        <BaseInput v-model="text" placeholder="비활성" disabled class="w-36" />
                    </ShowcaseCard>
                    <ShowcaseCard title="Checkbox · Toggle" :code="code.checkbox">
                        <BaseCheckbox variant="checkbox" true-value="Y" false-value="N">사용</BaseCheckbox>
                        <BaseCheckbox variant="switch" true-value="Y" false-value="N">사용</BaseCheckbox>
                    </ShowcaseCard>
                    <ShowcaseCard title="Button — 보조 · + 등록 · 위험한 동작은 맨 오른쪽" :code="code.button">
                        <BaseButton variant="secondary">엑셀 올리기</BaseButton>
                        <BaseButton variant="primary">+ 등록</BaseButton>
                        <BaseButton variant="danger">삭제</BaseButton>
                        <BaseButton variant="primary" disabled>비활성</BaseButton>
                    </ShowcaseCard>
                </div>
            </section>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, h } from 'vue';
import AppLayout from '@core/Layouts/AppLayout.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import FormField from '@core/Components/Common/FormField.vue';
import UserSelect from '@core/Components/Common/UserSelect.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import BaseCheckbox from '@core/Components/Base/BaseCheckbox.vue';
import ShowcaseCard from '@core/Components/Base/ShowcaseCard.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import MonthCalendar from '@core/Components/Common/MonthCalendar.vue';
import PartnerSelect from '@core/Components/Common/PartnerSelect.vue';
import WarehouseSelect from '@core/Components/Common/WarehouseSelect.vue';
import UnitSelect from '@core/Components/Common/UnitSelect.vue';
import ItemPicker from '@core/Components/Common/ItemPicker.vue';
import ProcessPicker from '@core/Components/Common/ProcessPicker.vue';
import MultiSelect from '@core/Components/Common/MultiSelect.vue';
import ListSelect from '@core/Components/Common/ListSelect.vue';
import ItemSearchModal from '@core/Components/Common/ItemSearchModal.vue';
import PartnerSearchModal from '@core/Components/Common/PartnerSearchModal.vue';
import ProcessSearchModal from '@core/Components/Common/ProcessSearchModal.vue';
import InlineDateEdit from '@core/Components/Common/InlineDateEdit.vue';
import DateApplyInput from '@core/Components/Common/DateApplyInput.vue';
import CheckCycleField from '@core/Components/Common/CheckCycleField.vue';
import AttachFiles from '@core/Components/Common/AttachFiles.vue';
import ExcelImportButton from '@core/Components/Common/ExcelImportButton.vue';
import GanttTimeline from '@core/Components/Common/GanttTimeline.vue';
import KeywordField from '@core/Components/Common/KeywordField.vue';
import SymbolInsert from '@core/Components/Common/SymbolInsert.vue';
import SpecField from '@core/Components/Common/SpecField.vue';
import PickTable from '@core/Components/Common/PickTable.vue';
import PickedList from '@core/Components/Common/PickedList.vue';
import { thisMonth, addDays, monthLabel as monthLabelOf, shiftMonth as shiftOf } from '@core/Utils/calendar';
import StyleGuideDemoForm from '@core/Components/Dev/StyleGuideDemoForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { useToast } from '@core/Composables/useToast';
import { fmtNum, fmtQty, dash } from '@core/Utils/format';
import { STATUS_COLOR, COLORS, CHART } from '@core/Utils/colors';

defineOptions({ layout: AppLayout });

const fieldErr = ref('');      // 칸 오류 예시 — [저장] 을 누르면 Toast + 포커스 ( 12-11 )
const demoGrid = ref(null);   // 예시 목록 그리드 — 열 설정 · 엑셀

const SECTIONS = [
    { id: 'layout',   label: '화면 틀' },
    { id: 'split',    label: '좌우 분할' },
    { id: 'thin',     label: '얇은 목록' },
    { id: 'modal',    label: '모달' },
    { id: 'feedback', label: '알림 · 확인' },
    { id: 'status',   label: '상태 색' },
    { id: 'palette',  label: '색 팔레트' },
    { id: 'format',   label: '숫자 · 날짜' },
    { id: 'picker',   label: '날짜 선택' },
    { id: 'calendar', label: '월 달력' },
    { id: 'choose',   label: '고르기' },
    { id: 'extra',    label: '입력 · 파일 · 일정' },
    { id: 'parts',    label: '부품' },
];

// 구역 머리
const SectionHead = (p) => h('div', { class: 'flex items-baseline gap-3 mb-3' }, [
    h('h3', { class: 'text-base font-bold text-gray-800 tracking-tight' }, p.title),
    h('span', { class: 'text-xs text-gray-400' }, p.note),
]);
SectionHead.props = ['title', 'note'];

const modalStore = useModalStore();
const { showFlash } = useToast();

// ---- 6-1. 월 달력 ( 예시 — 이번 달 기준으로 막대 몇 개 · 끌면 화면 안에서만 옮긴다 ) ----
const calBase = `${thisMonth()}-01`;
const cal = reactive({
    month: thisMonth(),
    checked: new Set(),
    items: [
        { id: 1, text: '예시 제품 A 150 EA · A사 외 1', start_date: addDays(calBase, 2),  end_date: addDays(calBase, 4) },
        { id: 2, text: '예시 제품 B 80 EA · B사',      start_date: addDays(calBase, 3),  end_date: addDays(calBase, 9) },
        { id: 3, text: '예시 제품 C 40 EA · 지시 완료',  start_date: addDays(calBase, 12), end_date: addDays(calBase, 13), done: true },
        { id: 4, text: '예시 제품 D 200 EA · C사',     start_date: addDays(calBase, 20), end_date: addDays(calBase, 26) },
    ],
});

// ---- 1. 화면 틀 ( 예시 데이터 · 서버 대신 여기서 거르고 자른다 ) ----
const KINDS = { RAW: '원자재', FINISHED: '완제품' };
const KIND_FILTER = [{ value: '', label: '구분 전체' }, ...Object.entries(KINDS).map(([value, label]) => ({ value, label }))];
const ALL_ROWS = Array.from({ length: 37 }, (_, i) => ({
    code: `IT-${String(i + 1).padStart(3, '0')}`,
    name: `예시 품목 ${i + 1}`,
    kind: i % 3 ? 'RAW' : 'FINISHED',
    qty: (i + 1) * 125.5,
    unit: 'EA',
    status: ['WAIT', 'RUN', 'DONE', 'CANCELED'][i % 4],
}));
const columns = [
    { header: '품번', name: 'code', width: 100, sortable: true, className: 'cursor-pointer' },
    { header: '품명', name: 'name', minWidth: 160, className: 'cursor-pointer', escapeHTML: true },
    { header: '구분', name: 'kind', width: 80, align: 'center', className: 'cursor-pointer', formatter: ({ value }) => KINDS[value] ?? '' },
    { header: '수량', name: 'qty', width: 110, align: 'right', className: 'cursor-pointer', formatter: ({ row }) => fmtQty(row.qty, row.unit) },
    { header: '상태', name: 'status', width: 70, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => { const t = STATUS_BY_VALUE[value]; return t ? `<span style="color:${t.color};font-weight:600">${t.label}</span>` : ''; } },
];
const DEMO_FIELDS = [{ value: 'code', label: '품번' }, { value: 'name', label: '품명' }];   // 검색 조건 ( 통합검색은 SearchBar 가 붙인다 )
const search  = reactive({ date_basis: 'created', from: '', to: '', keyword: '', kind: '' });
const paging  = reactive({ page: 1, perPage: 20, total: 0 });
const found   = ref([]);
const checked = ref([]);
const pageRows = computed(() => found.value.slice((paging.page - 1) * paging.perPage, paging.page * paging.perPage));
function runSearch() {
    const kw = search.keyword.trim();
    const keys   = search.search_field ? [search.search_field] : ['code', 'name'];
    found.value  = ALL_ROWS.filter(r => (!kw || keys.some(k => r[k].includes(kw))) && (!search.kind || r.kind === search.kind));
    paging.page  = 1;
    paging.total = found.value.length;
}
function onPage({ page, perPage }) { paging.page = page; paging.perPage = perPage; }

function openDemoModal(size) {
    modalStore.open(StyleGuideDemoForm, { modalTitle: `품목 등록 ( 예시 · ${size} )` }, { size });
}

// ---- 2. 좌우 분할 ----
const SPLIT_ROWS = Array.from({ length: 14 }, (_, i) => ({ no: `WO-261028-${String(i + 1).padStart(3, '0')}`, item: `PN-${i + 1}`, qty: (i + 1) * 10 }));
const picked = ref(null);

// ---- 2-1. 얇은 목록 ----
const THIN_ROWS = [
    { id: 3, txn_no: 'RT-261029-003', at: '2026-10-29 15:40', item: 'MIT-01 자재-1', lot: 'L-001', qty: 5,  status: 'DONE', focus: true },
    { id: 2, txn_no: 'RT-261029-002', at: '2026-10-29 14:20', item: 'MIT-01 자재-1', lot: 'L-001', qty: 15, status: 'DONE' },
    { id: 1, txn_no: 'RT-261029-001', at: '2026-10-29 10:10', item: 'MIT-02 자재-2', lot: 'L-007', qty: 10, status: 'CANCELED' },
];
const thinChecked = ref([]);

// ---- 3. 모달 ----
const fieldDemo = ref('IT-001');
const userDemo  = ref(2);
const DEMO_USERS = [{ account_idx: 2, user_id: 'admin', user_name: '관리자' }, { account_idx: 4, user_id: 'user2', user_name: '' }];   // 이름이 없으면 아이디로

// ---- 4. 확인 ----
async function confirmDemo() {
    const r = await showAlert('출고 취소', '3줄( MIT-01, MIT-02, MIT-03 )의 출고를 취소합니다.\n자재는 출고한 창고로 돌아갑니다.', 'warning', 'confirm');
    showFlash(r.isConfirmed ? '3줄의 출고를 취소했습니다. ( 예시 )' : '취소하지 않았습니다.');
}

// ---- 5. 상태 색 ( md §7 표 ) ----
const STATUS_TONES = [
    { value: 'WAIT',     label: '대기',     meaning: '시작 전',       color: STATUS_COLOR.idle },
    { value: 'RUN',      label: '진행',     meaning: '진행 · 확정',   color: STATUS_COLOR.active },
    { value: 'DONE',     label: '완료',     meaning: '끝남',          color: STATUS_COLOR.done },
    { value: 'HOLD',     label: '검사대기', meaning: '손이 필요함',   color: STATUS_COLOR.attention },
    { value: 'CANCELED', label: '취소',     meaning: '취소 · 미사용', color: STATUS_COLOR.off },
];
const STATUS_BY_VALUE = Object.fromEntries(STATUS_TONES.map(t => [t.value, t]));

// ---- 5-1. 색 팔레트 ( 값은 @core/Utils/colors 그대로 — 여기서 HEX 를 다시 쓰지 않는다 ) ----
const FAMILIES = [
    { family: 'gray',  label: '회색 gray',   note: '글자 · 배경 · 테두리 · 시작 전( 500 ) · 취소( 400 )' },
    { family: 'blue',  label: '파랑 blue',   note: '주색 · 진행 · 확정( 600 ) · 선택 · 강조 수치( 700 )' },
    { family: 'red',   label: '빨강 red',    note: '오류 · 필수 *( 500 ) · 불합격 · 불량 수치( 600 )' },
    { family: 'amber', label: '주황 amber',  note: '손이 필요함 · 검사대기 · 경고( 600 )' },
    { family: 'green', label: '초록 green',  note: '끝남 · 완료 · 성공 알림( 600 )' },
    { family: 'sky',   label: '예외 sky',    note: '그리드 고른 행( row-selected ) 하나만' },
];
const PALETTE = [
    ...FAMILIES.map(f => ({
        ...f,
        colors: Object.entries(COLORS)
            .map(([key, hex]) => ({ key, hex, m: key.match(/^([a-z]+)(\d+)$/) }))
            .filter(c => c.m && c.m[1] === f.family)
            .map(c => ({ key: `COLORS.${c.key}`, hex: c.hex, tw: `${c.m[1]}-${c.m[2]}` })),
    })),
    { family: 'chart', label: '차트 CHART', note: '차트 계열색 — 화면 상태색과 섞지 않는다 ( 일부러 팔레트 밖 )',
      colors: Object.entries(CHART).map(([key, hex]) => ({ key: `CHART.${key}`, hex, tw: key })) },
];
async function copyColor(key) {
    try {
        await navigator.clipboard.writeText(key);
        showFlash(`${key} 복사했습니다.`);
    } catch (e) {
        showFlash('복사하지 못했습니다.', true);
    }
}

// ---- 6. 숫자 ----
const FORMAT_DEMO = [
    { call: 'fmtNum(1234567.5)',       value: fmtNum(1234567.5) },
    { call: 'fmtNum(0.1234567)',       value: fmtNum(0.1234567) },
    { call: "fmtQty(1200, 'EA')",      value: fmtQty(1200, 'EA') },
    { call: 'dash(null)',              value: dash(null) },
    { call: 'dash(0)',                 value: dash(0) },
];

// ---- 6-1. 날짜 선택 ----
const today = new Date();
const p2 = (n) => String(n).padStart(2, '0');
const ymd = `${today.getFullYear()}-${p2(today.getMonth() + 1)}-${p2(today.getDate())}`;
const pick = reactive({ d: ymd, dt: `${ymd}T${p2(today.getHours())}:${p2(today.getMinutes())}`, from: ymd, to: ymd, dt2: `${ymd}T09:00`, empty: '', emptyDt: '' });

// ---- 6-2. 고르기 ( 예시 데이터 — 실제 화면은 서버 forPicker · options 를 넘긴다 ) ----
const DEMO_PARTNERS = [
    { partner_idx: 1, partner_code: 'CT-01', partner_name: '(주) 예시 고객사', biz_no: '123-45-67890', ceo_name: '홍길동', tel: '02-123-4567' },
    { partner_idx: 2, partner_code: 'SP-01', partner_name: '(주) 예시 구매처', biz_no: '234-56-78901', ceo_name: '김철수', tel: '031-234-5678' },
    { partner_idx: 3, partner_code: '',      partner_name: '코드 없는 거래처' },
];
const DEMO_WAREHOUSES = [{ warehouse_idx: 1, label: '제1 창고', name: '제1 창고' }, { warehouse_idx: 2, label: 'A동', name: 'A동' }, { warehouse_idx: 3, label: '　A동 / 1구역', name: '1구역' }];
const DEMO_ITEMS = [
    { item_idx: 1, item_code: 'PD-01', item_name: '예시 완제품', spec: '100x50x20', spec_unit: 'EA', item_type: 'PRODUCT' },
    { item_idx: 2, item_code: 'MT-01', item_name: '예시 원자재', spec: 'Φ50x500', spec_unit: 'KG', item_type: 'MATERIAL' },
    { item_idx: 3, item_code: 'TL-01', item_name: '예시 엔드밀', spec: 'Φ10', spec_unit: 'EA', item_type: 'TOOL' },
];
const DEMO_PROCESSES = [
    { process_idx: 1, process_code: 'P010', process_name: '절단', process_type: 'PRODUCTION', is_system: 'N' },
    { process_idx: 2, process_code: 'P020', process_name: '가공', process_type: 'EQUIPMENT', is_system: 'N' },
    { process_idx: 3, process_code: 'P030', process_name: '도금', process_type: 'SUBCON', is_system: 'N' },
    { process_idx: 4, process_code: 'P040', process_name: '출하검사', process_type: 'INSPECTION', is_system: 'N' },
];
const DEMO_WORKERS = [{ value: 1, label: '관리자' }, { value: 2, label: '구건호' }, { value: 3, label: '방지예' }, { value: 4, label: '전준혁' }];
const DEMO_DAYS = Array.from({ length: 31 }, (_, i) => ({ value: String(i + 1), label: `${i + 1}일` }));
const ch = reactive({ partner: 1, partnerAll: '', partnerOld: 99, wh: '', unit: '', item: '', process: '', workers: [2, 3], day: '', kw: '', kwField: '', spec: '', spec2: '' });
function openItemSearch(multiple = false) {
    modalStore.open(ItemSearchModal, {
        modalTitle: multiple === true ? '품목 여러 개 ( 예시 )' : '품목 찾기 ( 예시 )', options: DEMO_ITEMS, showType: true, multiple: multiple === true,
        onPick: (it) => showFlash(`${it.item_code} ${it.item_name} 을 골랐습니다. ( 예시 )`),
        onPickMany: (list) => showFlash(`${list.length}개를 골랐습니다. ( 예시 )`),
    }, { size: 'xl' });
}
function openPartnerSearch() {
    modalStore.open(PartnerSearchModal, { modalTitle: '거래처 찾기 ( 예시 )', options: DEMO_PARTNERS, onPick: (p) => showFlash(`${p.partner_name} 을 골랐습니다. ( 예시 )`) }, { size: 'lg' });
}
function openProcessSearch() {
    modalStore.open(ProcessSearchModal, { modalTitle: '공정 찾기 ( 예시 )', processes: DEMO_PROCESSES, onPick: (p) => showFlash(`${p.process_name} 을 골랐습니다. ( 예시 )`) }, { size: 'lg' });
}

// ---- 6-3. 입력 · 파일 · 일정 ----
const ex = reactive({ applyDate: ymd, applyDt: '', cycle: 'MONTHLY', base: '15' });
const GANTT_ROWS = [{ id: 'EQ1', label: 'CNC-1', sub: '가공' }, { id: 'EQ2', label: 'CNC-2', sub: '가공' }, { id: 'EQ3', label: '절단기', sub: '절단' }];
const gantt = reactive({
    from: ymd,
    items: [
        { id: 1, row_id: 'EQ1', text: 'WO-001 · 예시 A 100 EA', start_date: ymd, end_date: addDays(ymd, 2), pct: 0.6 },
        { id: 2, row_id: 'EQ1', text: 'WO-002 · 예시 B 50 EA', start_date: addDays(ymd, 1), end_date: addDays(ymd, 4), pct: 0 },
        { id: 3, row_id: 'EQ2', text: 'WO-003 · 지연 예시', start_date: addDays(ymd, 3), end_date: addDays(ymd, 5), pct: 0.2, late: true },
        { id: 4, row_id: 'EQ3', text: 'WO-004 · 예시 C 30 EA', start_date: addDays(ymd, 5), end_date: addDays(ymd, 8), pct: 1 },
    ],
});

// ---- 7. 부품 ----
const DEMO_OPTIONS = [{ value: 'a', label: '옵션 A' }, { value: 'b', label: '옵션 B' }, { value: 'c', label: '옵션 C' }];
const demoVal  = ref('a');
const emptyVal = ref('');
const text     = ref('');
const num      = ref(0);

// ---- 복사용 코드 ----
// PickTable 예시 ( 12-11 )
const PICK_ROWS = Array.from({ length: 23 }, (_, i) => ({
    id: i + 1, lot: `L2612${String(23 - i).padStart(3, '0')}`, item: `예시 자재 ${(i % 5) + 1}`, wh: i % 2 ? 'A동' : '제1 창고',
    qty: i % 7 === 3 ? 0 : (i * 13) % 90 + 5, in_at: `2026-12-${String(Math.max(1, 23 - i)).padStart(2, '0')}`, new: i < 2,
}));
const PICK_COLUMNS = [
    { key: 'lot', label: 'LOT', width: 'w-32' },
    { key: 'item', label: '품목' },
    { key: 'wh', label: '창고', width: 'w-20' },
    { key: 'qty', label: '재고', width: 'w-16', align: 'right', format: r => fmtQty(r.qty, 'EA'), cellClass: r => r.qty <= 0 ? '' : 'font-semibold' },
    { key: 'in_at', label: '입고일', width: 'w-24', align: 'center', cellClass: 'text-gray-500' },
];
const pickActive = ref(null);
const pickSel    = ref([]);   // 오른쪽 PickedList ( 줄 그대로 )
const pickShown  = ref(10);

const code = {
    // ---- 고르기 · 입력 · 파일 · 일정 ( 12-01 ) ----
    choose: `<PartnerSelect v-model="form.partner_idx" :options="ctx.partners" placeholder="거래처 선택" class="w-full"
    :current="{ partner_name: form.partner_name }" />            <!-- 선택지에 없는 지금 값 → 「이름 ( 현재 선택 불가 )」 -->
<PartnerSelect v-model="search.partner_idx" :options="partners" all-label="고객사 전체" />   <!-- 조회 조건 -->
<WarehouseSelect v-model="form.warehouse_idx" :options="ctx.warehouses" placeholder="창고 선택" />
<UnitSelect v-model="form.spec_unit" />                          <!-- 코드관리 UNIT 을 스스로 읽는다 -->`,
    itemPicker: `<!-- 서버 모드 ( 대부분 ) : 30개씩 찾기 · [더 보기] · [🔍] 큰 찾기 -->
<ItemPicker v-model="l.item_idx" :remote="{ types: ['PRODUCT'], use: 'SALE' }" :current="l.item" @select="it => onItem(l, it)" />
<!-- 목록 모드 : 여는 쪽이 준 목록 안에서 -->
<ItemPicker v-model="form.item_idx" :options="ctx.items" show-type :exclude="[form.parent_idx]" />
<ProcessPicker v-model="r.process_idx" :processes="ctx.processes" :current="r.process" />`,
    multi: `<MultiSelect v-model="c.worker_idxs" :options="workerOptions" first-tag="대표" placeholder="작업자" />   <!-- 값 = 배열 · 첫 값 = 대표 -->
<ListSelect v-model="form.check_base" :options="MONTH_DAYS" :visible="15" placeholder="날 선택" />            <!-- 펼친 목록 줄 수 -->`,
    keywordField: `<!-- 서버 목록 : keyword + search_field 를 보낸다 ( 서버 SearchesKeyword::applyKeyword 의 조건 키와 같게 ) -->
<KeywordField v-model="keyword" v-model:field="keywordField" :fields="[{ value: 'wo_no', label: '지시번호' }, { value: 'item_code', label: '품번' }]" @enter="load" />
params: { keyword: keyword.value || undefined, search_field: keywordField.value || undefined }
<!-- 화면 목록 : matchKeyword( 줄, 검색어, 조건, { 조건: 줄 → 글자 } ) ( @core/Utils/keyword ) -->
const shown = computed(() => rows.value.filter(r => matchKeyword(r, q.value, qField.value, { item_code: r => r.item_code, item_name: r => r.item_name })));`,
    specField: `<!-- 코드관리 규격에서 찾기 ( SpecPicker ) — 그 밖의 속성은 입력 칸에 -->
<SpecField v-model="form.spec" :error="errors.spec" :can-create="canWrite" :disabled="!canWrite" />
<!-- 그냥 글자 칸 ( BaseInput ) · 바깥 class 는 칸에 -->
<SpecField v-model="form.spec" :error="errors.spec" plain placeholder="예: D6 x 50L" class="col-span-2" />
<!-- 라벨 · 기호 바꾸기 -->
<SpecField v-model="o.cut_spec" label="절단 치수" plain symbol="Φ" />`,
    symbolCopy: `<!-- 라벨 칸 : FormField 의 label-extra 슬롯 / 표 머리 : 글자 옆에 그대로 -->
<FormField label="규격"><template #label-extra><SymbolInsert /></template><SpecPicker v-model="form.spec" /></FormField>
<th>규격 <SymbolInsert /></th>   <!-- 넣을 칸에 data-symbol-input -->
<SymbolInsert symbol="×" />   <!-- 다른 기호도 -->`,
    searchModal: `modalStore.open(ItemSearchModal, {
    modalTitle: '품목 여러 개 추가', remote: { use: 'SALE' }, showType: true, multiple: true,
    onPick: (it) => addLine(it), onPickMany: (list) => list.forEach(addLine),
}, { size: 'xl' });
modalStore.open(PartnerSearchModal, { modalTitle: '거래처 찾기', options: ctx.partners, onPick: p => (form.partner_idx = p.partner_idx) }, { size: 'lg' });
modalStore.open(ProcessSearchModal, { modalTitle: '공정 찾기', processes: ctx.processes, onPick: p => (r.process_idx = p.process_idx) }, { size: 'lg' });`,
    inlineDate: `<InlineDateEdit :value="r.received_at" label="입고일시" :target="\`\${r.txn_no} · \${r.item_label}\`"
    :url="route('purchase.receipt.editDate')" :payload="{ line_idx: r.line_idx }" :can-edit="canWrite"
    warning="재고 원장의 날짜도 같이 바뀝니다." @saved="load" />
<!-- 여러 칸을 한 창에서 -->
<InlineDateEdit :display="runTimeText(r)" label="작업 시간" :url="route('production.opResult.run.editDate')" :payload="{ run_idx: r.run_idx }"
    :fields="[{ key: 'started_at', label: '작업 시작', mode: 'datetime', value: r.started_at, required: false },
              { key: 'worked_at',  label: '작업 종료', mode: 'datetime', value: r.worked_at }]" />`,
    dateApply: `<DateApplyInput v-model="bulkDue" button-text="빈 칸에 적용" @apply="d => lines.forEach(l => l.due_date ||= d)" />`,
    checkCycle: `<CheckCycleField v-model:cycle="form.check_cycle" v-model:base="form.check_base" :errors="{ cycle: errors.check_cycle, base: errors.check_base }" />`,
    attach: `<!-- 저장된 대상 : 올리기 · 삭제는 바로 저장 -->
<AttachFiles ref-type="sales_order" :ref-id="form.sales_order_idx" category="CERT" :readonly="!canWrite" @change="n => fileCount = n" />
<!-- 신규 : 골라 두었다가 저장 뒤 attachRef.flush( 새 번호 ) -->
<AttachFiles ref="attachRef" deferred ref-type="item" :ref-id="form.item_idx" category="DRAWING" />
<!-- 한 구분만 ( CAD · NC DATA · 성적서 관리 ) -->
<AttachFiles ref-type="item_cad" :ref-id="picked.item_idx" category="CAD" fixed-category only-category />`,
    excelImport: `<ExcelImportButton v-if="canWrite" layout="item.import"
    validate-route="config.item.import.validate" commit-route="config.item.import.commit"
    filename="품목_일괄등록" :on-done="loadFirstPage" />`,
    gantt: `<GanttTimeline class="flex-1 min-h-0 border border-gray-200" :rows="rows" :items="items" :from="from" :days="7" row-title="설비"
    :bar-style="it => ({ background: STATUS_COLOR.active, color: COLORS.white })" :bar-text="it => it.text"
    :progress="it => it.done / it.qty" :flagged="it => it.late" :movable="it => it.status !== 'DONE'"
    @move="(it, m) => save(it, m.rowId, m.start, m.end)" @item-click="open" />`,

    layout: `<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <!-- ① 버튼 줄 ( 화면 제목은 상단 TopFrame 이 메뉴 이름으로 띄운다 — 여기에 두지 않는다 ) -->
        <div class="flex items-center gap-1 pb-2 shrink-0">
            <BaseButton v-if="canWrite" variant="primary" @click="openModal(null)">+ 등록</BaseButton>
            <BaseButton v-if="canDelete" variant="danger" :disabled="!checkedRows.length" @click="deleteChecked">삭제</BaseButton>
        </div>

        <!-- ② 검색바 -->
        <SearchBar :model-value="search" :fields="SEARCH_FIELDS" :loading="loading" @search="loadFirstPage">
            <BaseSelect v-model="search.kind" :options="KIND_FILTER" class="w-32" />
        </SearchBar>

        <!-- ③ 본문 : 목록 박스 -->
        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">품목 목록 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                <!-- 목록 머리 오른쪽 : 열 설정 + 엑셀 ( 메인 목록 그리드는 기본으로 둘 다 ) -->
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="mainGrid" />
                    <ExcelExportButton :rows="exportRows" :columns="columns" :grid="mainGrid" filename="품목목록" />
                </div>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <DataGrid ref="mainGrid" setting-key="main" class="flex-1" :data="rows" :columns="columns" :options="{ rowHeaders: 'checkbox' }" :pagination="paging"
                    empty-text="조건에 맞는 품목이 없습니다."
                    @row-click="openModal" @select="sel => checkedRows = sel" @page="onPage" @sort="onSort" />
            </div>
        </div>
    </div>
</template>

<script setup>
import { useToast, failMsg } from '@core/Composables/useToast';
import { fmtQty } from '@core/Utils/format';
const { showFlash } = useToast();   // 화면 알림 = Toast
const page      = usePage();
const menuCode  = page.props.menuCode;
const canWrite  = computed(() => page.props.permissions?.[menuCode]?.can_write === true);
const canDelete = computed(() => page.props.permissions?.[menuCode]?.can_delete === true);
<\/script>`,

    split: `<div class="flex-1 min-h-0 flex gap-3">
    <!-- 왼쪽 : 고르는 목록 ( 왼쪽 1 : 오른쪽 3 ) -->
    <div class="flex-[1] min-w-0 flex flex-col border border-gray-200 overflow-hidden">
        <div class="px-3 py-2 bg-gray-50/70 shrink-0 text-sm font-semibold text-gray-600">작업지시 · <span class="text-xs text-gray-400">{{ n }} 건</span></div>
        <div class="flex-1 min-h-0 flex flex-col"><DataGrid class="flex-1" ... @row-click="select" /></div>
    </div>
    <!-- 오른쪽 : 고른 것의 상세 -->
    <div class="flex-[3] min-w-0 flex flex-col border border-gray-200 overflow-hidden">
        <div v-if="!current" class="flex-1 flex items-center justify-center text-sm text-gray-400">왼쪽에서 작업지시를 고르세요.</div>
        <template v-else>
            <div class="px-3 py-2 bg-gray-50/70 shrink-0 flex items-center gap-3"> 이름 · 요약 · 버튼 </div>
            <div class="flex-1 min-h-0 overflow-y-auto p-3 space-y-4"> 내용 </div>
        </template>
    </div>
</div>`,

    pickTable: `<!-- 고르는 얇은 표 : 칸은 columns 로만 · 특별한 칸은 슬롯 #cell-{key} · 스크롤 · 높이 · 테두리는 감싼 div 가 -->
<div class="border rounded max-h-64 overflow-auto">
    <PickTable :columns="COLUMNS" :rows="rows" row-key="stock_balance_idx" min-width="min-w-[860px]"
        :loading="loading" empty-text="고를 재고가 없습니다."
        :active-key="form.stock_balance_idx" :row-disabled="r => r.qty <= 0" @row-click="pick" />
</div>

<!-- 큰 창에서 여러 개 : 줄 누르기 → 오른쪽 PickedList ( 체크박스 · [선택한 것 넣기] 표 버튼 없음 ) + 10 개씩 더 불러오기 ( 서버 : offset · limit → rows · total · has_more ) -->
<div class="flex gap-3 min-h-0">
    <div class="flex-1 min-w-0 border rounded h-[60vh] overflow-auto">
        <PickTable :columns="COLUMNS" :rows="rows" row-key="id" :picked="picked.map(r => r.id)" :row-disabled="r => r.added"
            :has-more="hasMore" :loading-more="loadingMore" :total="total" @row-click="r => picked.push(r)" @unpick="r => picked = picked.filter(x => x.id !== r.id)" @load-more="load(false)" />
    </div>
    <PickedList class="w-72 shrink-0 h-[60vh]" :items="picked" item-key="id" :title="r => r.item_code" :sub="r => r.item_name"
        @remove="r => picked = picked.filter(x => x.id !== r.id)" @clear="picked = []" />
</div>
<!-- ModalFooter : [선택한 것 줄에 넣기 ( n )] → 한 번에 넣고 닫기 -->

// script
const COLUMNS = [
    { key: 'lot_no', label: 'LOT', width: 'w-40', format: r => r.lot_no || '-' },
    { key: 'item_name', label: '품명', format: r => withSpec(r.item_name, r.item_spec) },   // 너비 없음 = 남는 폭
    { key: 'qty', label: '재고', width: 'w-24', align: 'right', format: r => fmtQty(r.qty, r.spec_unit),
      cellClass: r => r.qty < 0 ? 'text-red-500' : '', title: '모든 창고 합' },
];`,
    thin: `<!-- 패널 아래에 붙는 짧은 목록 : 머리( 제목 · 건수 · 동작 ) + 표( text-xs · 머리줄 sticky ) -->
<!-- 너비를 정하는 표는 table-fixed + colgroup — 너비는 <col> 에만, 남는 폭을 받는 칸 하나는 너비 없음,
     표에 min-w 를 두고 감싼 div 는 overflow-x-auto. 너비 지정이 없는 단순 표는 자동 배치 그대로 -->
<div class="shrink-0 border-t border-gray-200 max-h-56 flex flex-col">
    <div class="flex items-center gap-2 px-3 py-1.5 bg-gray-50/70">
        <span class="text-sm font-semibold text-gray-600">반납 이력 <span class="text-xs text-gray-400">{{ rows.length }} 줄</span></span>
        <div class="flex-1"></div>
        <BaseButton v-if="canCancel" variant="danger" :disabled="!checked.length" @click="cancelChecked">반납 취소</BaseButton>
    </div>
    <div class="overflow-auto">
        <table class="w-full min-w-[304px] table-fixed text-xs">
            <colgroup>
                <col class="w-8"><col><col class="w-28">
            </colgroup>
            <thead class="text-gray-400 sticky top-0 bg-white">
                <tr><th></th><th class="text-left font-normal px-1">전표</th><th class="text-right font-normal px-1">수량</th></tr>
            </thead>
            <tbody>
                <tr v-if="!rows.length"><td colspan="3" class="px-2 py-2 text-center text-gray-400">반납 이력이 없습니다.</td></tr>
                <tr v-for="r in rows" :key="r.id" class="border-t border-gray-100" :class="r.status === 'CANCELED' ? 'text-gray-400 line-through' : ''">
                    <!-- 체크박스는 row-check ( 16px · 칸 가운데 ). 체크할 수 없는 줄은 그리지 않는다 -->
                    <td><input v-if="canCancel && r.status === 'DONE'" type="checkbox" class="row-check" :value="r.id" v-model="checked" /></td>
                    <td class="px-1 py-0.5">{{ r.txn_no }}</td>
                    <td class="px-1 text-right">{{ fmtQty(r.qty, r.spec_unit) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>`,

    modal: `// 크기 : md 칸 몇 개 / lg 보통 등록 / xl 탭 · 줄 목록이 있는 큰 등록
modalStore.open(ItemForm, { modalTitle: isEdit ? '품목 수정' : '품목 등록', item, onSaved }, { size: 'lg' });

<!-- 폼 컴포넌트 : 오류 → 탭 머리 → 내용( 스크롤 ) → 아래 버튼 줄 -->
<div class="mt-3 text-sm flex flex-col min-h-0">
    <div class="flex-1 min-h-0 overflow-y-auto pr-1">
        <div class="grid grid-cols-4 gap-x-4 gap-y-3"> 칸들 </div>
    </div>
    <div class="flex items-center justify-end gap-2 mt-4 pt-4 border-t shrink-0">
        <BaseButton v-if="canDelete && isEdit" variant="danger" @click="remove">삭제</BaseButton>
        <div class="flex-1"></div>
        <BaseButton variant="secondary" @click="$emit('close')">{{ canWrite ? '취소' : '닫기' }}</BaseButton>
        <BaseButton v-if="canWrite" variant="primary" :disabled="saving" @click="save">{{ saving ? '저장 중…' : (isEdit ? '저장' : '등록') }}</BaseButton>
    </div>
</div>`,

    field: `<!-- 칸 : 라벨 · 필수 별표 · 오류( 서버 422 의 그 칸 배열 그대로 ) · class 는 칸에 ( col-span-2 … )
     오류는 글씨로 쓰지 않는다 ( 12-11 ) : Toast + 이 칸에 포커스 + 빨간 테두리 · 고치기 시작하면 빨강 꺼짐 -->
<FormField label="품번" required :error="errors.item_code">
    <BaseInput v-model="form.item_code" class="w-full" :disabled="!canWrite" />
    <template #help><p class="text-[11px] text-gray-400 mt-0.5">칸 아래 안내</p></template>
</FormField>
<FormField label="검사자" required>
    <UserSelect v-model="form.inspector_idx" :users="inspectors" placeholder="검사자 선택" class="w-full" />
</FormField>

<!-- FormField 를 못 쓰는 칸( 표 줄 ) : 칸과 같은 부모 안에 FieldError — 부모 테두리 빨강 · 포커스 · Toast -->
<td><BaseInput v-model="l.qty" /><FieldError :error="lineError(i, 'qty')" /></td>
<!-- 표 전체 오류 ( 칸 없음 ) : Toast 만 -->
<FieldError :error="errors.lines" :mark="false" />

<!-- 창 아래 단추 줄 : 위험한 단추는 #left -->
<ModalFooter>
    <template #left><BaseButton variant="danger" @click="remove">삭제</BaseButton></template>
    <BaseButton variant="secondary" @click="$emit('close')">닫기</BaseButton>
    <BaseButton variant="primary" :disabled="saving" @click="save">저장</BaseButton>
</ModalFooter>

// 저장 실패 : 칸 오류는 FormField · FieldError 가 Toast + 포커스, 나머지 문구는 errorMsg → Toast ( 그리지 않는다 · 422 · 403 · 그 밖 )
import { useFormErrors } from '@core/Composables/useFormErrors';
const { errors, errorMsg, clear, handle } = useFormErrors(['item_code', 'qty', 'defects']);
async function save() {
    clear();
    try { await window.axios.post(…); }
    catch (e) { handle(e, '저장하지 못했습니다.'); }
}`,

    flash: `import { useToast, failMsg } from '@core/Composables/useToast';
const { showFlash } = useToast();   // 화면 알림 = Toast ( AppLayout 의 ToastHost 가 띄운다 )

showFlash('저장했습니다.');
showFlash('출고했습니다.', false, data.warnings);   // 경고는 ⚠ 줄로
showFlash(failMsg(e), true);                        // 422 서버 문구 · 403 권한 · 그 밖

// 템플릿에는 아무것도 두지 않는다. 모달 안 문구만 useFlash ( 그 자리 ) :
// const { flash, showFlash } = useFlash();
// <span v-if="flash.text" class="text-xs whitespace-pre-line" :class="flash.error ? 'text-red-500' : 'text-green-600'">{{ flash.text }}</span>`,

    confirm: `import { showAlert } from '@core/Utils/message';

const r = await showAlert('출고 취소', \`\${n}줄( \${names} )의 출고를 취소합니다.\\n자재는 출고한 창고로 돌아갑니다.\`, 'warning', 'confirm');
if (!r.isConfirmed) return;`,

    palette: `<!-- 화면 template : 클래스 -->
<span class="text-gray-400">안내</span>  <div class="bg-blue-50 border border-blue-200">…</div>

/* CSS · <style> : theme() — 빌드 때 값으로 바뀐다 */
.box { color: theme('colors.gray.700'); border-color: theme('colors.gray.300'); }
.box:focus { box-shadow: 0 0 0 2px theme('colors.gray.500 / 12%'); }

// JS ( 그리드 formatter · TUI 테마 · 차트 ) : @core/Utils/colors
import { COLORS, STATUS_COLOR, CHART } from '@core/Utils/colors';
formatter: ({ value }) => \`<span style="color:\${COLORS.red600}">\${value}</span>\`
{ value: 'DONE', label: '완료', color: STATUS_COLOR.done }   // *Codes.js 는 뜻 이름

// 표에 없는 단계가 필요하면 colors.js 와 md §7-1 표에 같이 올리고 쓴다`,

    status: `// 모듈의 *Codes.js — 예 : Components/Production/productionCodes.js
import { STATUS_COLOR } from '@core/Utils/colors';   // 색은 이름으로 — HEX 를 치지 않는다 ( §7-1 )

export const WO_STATUSES = [
    { value: 'WAIT',     label: '대기', color: STATUS_COLOR.idle },
    { value: 'RUN',      label: '진행', color: STATUS_COLOR.active },
    { value: 'DONE',     label: '완료', color: STATUS_COLOR.done },
    { value: 'CANCELED', label: '취소', color: STATUS_COLOR.off },
];
// 그리드 열
{ header: '상태', name: 'status', width: 70, align: 'center',
  formatter: ({ value }) => \`<span style="color:\${woStatusColor(value)};font-weight:600">\${woStatusLabel(value)}</span>\` }`,

    format: `import { fmtNum, fmtQty, dash } from '@core/Utils/format';

fmtNum(1234567.5)     // 1,234,567.5
fmtQty(1200, 'EA')    // 1,200 EA
dash(null)            // —   ( 해당 없음 — 실제 0 과 구분 )

// 그리드 숫자 열
{ header: '수량', name: 'qty', width: 110, align: 'right', formatter: ({ row }) => fmtQty(row.qty, row.unit) }`,

    calendar: `<!-- 높이는 부모가 ( 안에서 스크롤 · 요일 머리 고정 ) · 막대 모양 · 끌 수 있는지 · 고를 수 있는지는 화면이 함수로 -->
<MonthCalendar class="flex-1 min-h-0 border border-gray-200"
    :month="month" :items="plans" item-key="production_plan_idx" :loading="loading"
    :bar-style="p => planBarStyle(p.display_status)" :bar-text="barText" :bar-title="barTitle"
    :movable="p => canWrite && p.status !== 'CANCELED'" :selectable="selectable" :checked="checked" :day-clickable="canWrite"
    @item-click="openForm" @day-click="date => openForm(null, date)" @move="onMove" @toggle="toggleCheck" />

import MonthCalendar from '@core/Components/Common/MonthCalendar.vue';
import { monthRange, monthLabel, shiftMonth, thisMonth } from '@core/Utils/calendar';
const month = ref(thisMonth());                         // 'YYYY-MM'
const { from, to } = monthRange(month.value);           // 조회 기간 = 달력에 그려지는 범위 ( 4 ~ 6주 )

// 놓으면 move( item, start, end ) — 기간은 그대로 · 저장 · 되돌림은 화면이 ( 컴포넌트는 item 을 고치지 않는다 )
async function onMove(p, start, end) {
    const before = { start: p.start_date, end: p.end_date };
    Object.assign(p, { start_date: start, end_date: end });          // 바로 옮겨 보이고
    try { await axios.post(route('production.plan.move'), { … }); }
    catch (e) { Object.assign(p, { start_date: before.start, end_date: before.end }); }   // 실패하면 되돌린다
}`,
    picker: `import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';

<!-- 값은 지금과 같은 문자열 : "2026-10-29" / "2026-10-29T15:00" -->
<BaseDatePicker v-model="form.date" />
<BaseDatePicker v-model="form.at" mode="datetime" />`,

    pickerSm: `<BaseDatePicker v-model="search.from" size="md" />
<BaseDatePicker v-model="search.to" size="md" />
<BaseDatePicker v-model="form.occurred_at" mode="datetime" size="md" />`,

    pickerMore: `<BaseDatePicker v-model="form.due" clearable placeholder="날짜 선택" />
<BaseDatePicker v-model="form.at" mode="datetime" clearable placeholder="일시 선택" />
<BaseDatePicker v-model="form.date" :disabled="!canWrite" />`,

    select: `<BaseSelect v-model="value" :options="options" class="w-40" />
<BaseSelect v-model="value" :options="options" placeholder="선택하세요" class="w-40" />
<BaseSelect v-model="value" :options="options" disabled class="w-40" />
<!-- 검색바 안도 기본 md ( sm 30px 는 쓰지 않는다 — 11-12 ) -->`,

    input: `<BaseInput v-model="text" placeholder="값을 입력하세요" class="w-48" />
<BaseInput type="number" v-model="num" class="w-28 text-right" :select-on-focus="true" />
<BaseInput size="md" v-model="text" class="w-36" />   <!-- 검색바 안 -->
<BaseInput v-model="text" disabled class="w-36" />`,

    checkbox: `<BaseCheckbox variant="checkbox" true-value="Y" false-value="N">사용</BaseCheckbox>
<BaseCheckbox variant="switch" true-value="Y" false-value="N">사용</BaseCheckbox>`,

    button: `<!-- 순서 : 보조 → + 등록 → 위험한 동작( 맨 오른쪽 ). 권한이 없으면 v-if, 지금 못 하면 :disabled -->
<BaseButton variant="secondary">엑셀 올리기</BaseButton>
<BaseButton v-if="canWrite" variant="primary">+ 등록</BaseButton>
<BaseButton v-if="canDelete" variant="danger" :disabled="!checkedRows.length">삭제</BaseButton>`,
};
</script>
