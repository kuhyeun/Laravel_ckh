<!-- 문서 양식 ( 기준정보관리 > 문서 양식 · 11-18 ) — A4 문서( 발주서 · 출하지시서 )의 배치를 만든다
     - 좌 : 양식 목록 ( 문서 종류별 · 기본 양식 표시 ) / 가운데 : 종이 미리 보기( 예시 문서 · 인쇄와 같은 부품 DocSheet ) / 우 : 고른 영역의 설정
     - 양식 = 머리 영역( 격자 ) + 품목 표( 열 목록 ) + 아래 영역( 격자 ) — 종이에서 영역을 누르거나 오른쪽 위 단추로 고른다
       머리 · 아래 : 칸을 눌러 고르고( Shift + 클릭 = 여러 칸 ) [합치기] · [나누기] — 칸마다 항목 · 글자와 글자 모양
       품목 표    : 열을 더하고 빼고 순서를 바꾼다 ( 머리글 · 너비 · 정렬 · 줄바꿈 ) · 한 장 줄 수 · 줄 높이 · 합계 줄 ( 12-14 — 글자 · 나오는 장 · 열마다 비움 / 글자 / 더하기 )
                    줄바꿈( 11-24 ) : 칸 폭을 넘으면 아랫줄로 → 그 행만 높아지고 한 장에 들어가는 줄이 줄어든다 · 넘치면 다음 장 ( 새 열 · 새 양식은 품명 · 규격 · 비고가 켜진 채 )
     - 도장( 11-25 ) : 「도장」 탭 — 그림 올리기 · 자사 직인 / 로고( 자사정보관리 ) · 목록 [삭제] / 종이에서 끌어 옮기고 오른쪽 아래 네모로 크기
                       칸과 상관없이 글자 위에 겹친다 · 여러 장인 문서는 장마다 같은 자리 ( 예전 칸 그림( IMAGE )을 대신한다 )
     - 기본 양식으로 켠 양식이 그 문서의 인쇄에 쓰인다. 기본 양식이 없으면 발주서 = 예전 고정 배치 · 출하지시서 = 처음 배치
     - [초기화] = 고치기 전( 양식을 연 때 · 마지막 저장 )으로 되돌린다 ( 확인창 )
     - 화면 배율 ( 12-22 ) : 종이 오른쪽 위 [−] 80% [+] [폭 맞춤] · 기본 = 폭 맞춤( 창 크기 따라 ) · 고른 배율은 이 PC 에 기억 ( localStorage )
       옮기기 = 휠 · Shift + 휠( 좌우 ) · Ctrl + 휠 = 마우스 자리 기준 확대 · 스페이스바 누른 채 끌기 ( 그동안 칸 고르기 · 도장 끌기는 막는다 )
       배율 막대는 왼쪽 손잡이로 끌어 옮긴다( 종이 칸 안 · 기억 · 손잡이 두 번 누르면 오른쪽 위로 )
       영역 단추( 머리 · 표 · 아래 )를 누르면 그 영역이 화면 밖일 때 보이게 스크롤 · 왼쪽 양식 목록은 « 로 접는다( 기억 )
     - [인쇄 시험] ( 12-22 ) : 지금 고치는 양식( 저장 전이어도 )을 예시 문서로 실제 크기 인쇄 — DocPages( 인쇄와 같은 부품 )를 잠깐 띄워 브라우저 인쇄 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <div class="flex items-center gap-2 pb-2 shrink-0">
            <BaseButton v-if="canWrite" size="sm" variant="primary" @click="newTemplate()">+ 새 양식</BaseButton>
            <span class="text-xs text-gray-400">「기본 양식」으로 켠 양식이 그 문서의 인쇄에 쓰입니다 · 기본 양식이 없으면 원래 배치로 인쇄합니다</span>
        </div>

        <div class="flex flex-1 min-h-0 gap-3">
            <!-- 좌 : 양식 목록 -->
            <button v-if="!listOpen" type="button" class="w-8 shrink-0 flex flex-col items-center gap-2 py-2 border border-gray-200 bg-gray-50/70 text-gray-500 hover:bg-gray-100" title="양식 목록 펼치기" @click="setListOpen(true)">
                <ChevronDoubleRightIcon class="w-4 h-4" />
                <span class="text-xs font-semibold [writing-mode:vertical-rl]">양식 목록</span>
            </button>
            <div v-show="listOpen" class="w-60 shrink-0 flex flex-col border border-gray-200 overflow-hidden">
                <div class="flex items-center px-3 py-2 border-b bg-gray-50/70 shrink-0 text-sm font-semibold text-gray-600">
                    <span>양식 <span class="text-xs font-normal text-gray-400">{{ templates.length }}</span></span>
                    <div class="flex-1"></div>
                    <button type="button" class="p-0.5 rounded text-gray-400 hover:text-gray-700 hover:bg-gray-200" title="양식 목록 접기 ( 종이를 넓게 )" @click="setListOpen(false)"><ChevronDoubleLeftIcon class="w-4 h-4" /></button>
                </div>
                <div class="flex-1 min-h-0 overflow-y-auto py-1">
                    <p v-if="!templates.length" class="px-3 py-4 text-sm text-gray-400">{{ loading ? '불러오는 중…' : '만든 양식이 없습니다. [+ 새 양식] 으로 시작하세요.' }}</p>
                    <div v-for="t in templates" :key="t.doc_template_idx" class="px-3 py-2 cursor-pointer text-sm transition-colors"
                        :class="form.doc_template_idx === t.doc_template_idx ? 'bg-blue-50 text-blue-700' : 'hover:bg-gray-50 text-gray-700'" @click="pickTemplate(t)">
                        <div class="flex items-center gap-1.5">
                            <span class="truncate font-medium" :class="t.is_use === 'N' ? 'text-gray-400 line-through' : ''">{{ t.template_name }}</span>
                            <span v-if="t.is_default === 'Y'" class="shrink-0 text-[10px] px-1 rounded bg-green-50 text-green-700">기본</span>
                        </div>
                        <div class="text-[11px] text-gray-400">{{ docTypeLabel(t.doc_type) }} · A4 {{ t.orientation === 'L' ? '가로' : '세로' }}</div>
                    </div>
                </div>
            </div>

            <!-- 가운데 + 우 -->
            <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <div class="flex items-center gap-2 px-3 py-2 border-b bg-gray-50/70 shrink-0">
                    <span class="text-sm font-semibold text-gray-600">{{ form.doc_template_idx ? '양식 수정' : '새 양식' }}</span>
                    <span v-if="dirty" class="text-xs text-amber-600">저장하지 않은 변경이 있습니다</span>
                    <div class="flex-1"></div>
                    <BaseButton v-if="canWrite" size="sm" variant="secondary" :disabled="saving || !dirty" title="고치기 전 양식으로 되돌립니다 ( 저장한 내용은 그대로 )" @click="resetForm">초기화</BaseButton>
                    <BaseButton v-if="canWrite && form.doc_template_idx" size="sm" variant="secondary" :disabled="saving" @click="copyTemplate">복사해서 새로</BaseButton>
                    <BaseButton v-if="canDelete && form.doc_template_idx" size="sm" variant="danger" :disabled="saving" @click="removeTemplate">삭제</BaseButton>
                    <BaseButton v-if="canWrite" size="sm" variant="primary" :disabled="saving" @click="save">저장</BaseButton>
                </div>

                <!-- 양식 정보 -->
                <div class="flex items-end gap-3 flex-wrap px-3 py-2 border-b shrink-0 text-sm">
                    <div class="w-56">
                        <label class="lbl">양식 이름 <span class="text-red-400">*</span></label>
                        <BaseInput v-model="form.template_name" class="w-full" placeholder="예: 발주서 ( 영문 병기 )" maxlength="50" :disabled="!canWrite" />
                    </div>
                    <div class="w-36">
                        <label class="lbl">문서 종류</label>
                        <BaseSelect v-model="form.doc_type" :options="DOC_TYPES" class="w-full" :disabled="!canWrite || !!form.doc_template_idx" @update:model-value="onTypeChange" />
                    </div>
                    <div class="w-28">
                        <label class="lbl">용지 ( A4 )</label>
                        <BaseSelect v-model="form.orientation" :options="ORIENTS" class="w-full" :disabled="!canWrite" />
                    </div>
                    <div class="w-20">
                        <label class="lbl">여백 mm</label>
                        <BaseInput v-model="form.design.margin_mm" type="number" min="3" class="w-full text-right" :disabled="!canWrite" />
                    </div>
                    <BaseCheckbox variant="switch" v-model="form.is_default" true-value="Y" false-value="N" :disabled="!canWrite" class="pb-1.5">기본 양식</BaseCheckbox>
                    <BaseCheckbox variant="switch" v-model="form.is_use" true-value="Y" false-value="N" :disabled="!canWrite" class="pb-1.5">{{ form.is_use === 'Y' ? '사용' : '미사용' }}</BaseCheckbox>
                    <span class="pb-2 text-xs" :class="overflow ? 'text-red-500 font-semibold' : 'text-gray-400'">높이 {{ fmt1(need) }} / {{ pageSize.h }}mm<template v-if="overflow"> — 종이를 넘습니다. 줄 수나 영역 높이를 줄이세요</template></span>
                    <BaseButton size="sm" variant="secondary" class="ml-auto mb-0.5" :disabled="printing"
                        title="지금 고치는 양식( 저장 전이어도 )을 예시 문서로 실제 크기 인쇄합니다 · 브라우저 인쇄 창에서 여백 「없음」 · 배율 100%" @click="testPrint">
                        <PrinterIcon class="w-4 h-4 mr-1 inline-block align-[-3px]" />인쇄 시험
                    </BaseButton>
                </div>

                <div class="flex flex-1 min-h-0">
                    <!-- 종이 -->
                    <div class="relative flex-1 min-w-0">
                    <div ref="paperEl" class="absolute inset-0 overflow-auto bg-gray-200 p-4" :class="panning ? 'cursor-grabbing select-none' : spaceDown ? 'cursor-grab select-none' : ''"
                        @wheel="onWheel" @pointerdown.capture="onPanDown" @mousedown.capture="blockWhilePan" @click.capture="blockWhilePan">
                        <div class="mx-auto w-fit shadow-md" :style="{ zoom }">
                            <DocSheet :doc-type="form.doc_type" :design="form.design" :orientation="form.orientation" :page="samplePage" :images="images"
                                :editable="canWrite && zone !== 'stamp'" :active="zone" :selected="grid?.selKeys.value ?? null" @pick="onPick"
                                :stamp-edit="canWrite && zone === 'stamp'" :stamp-sel="stampSel" @stamp-select="id => stampSel = id" />
                        </div>
                    </div>
                    <!-- 배율 ( 12-22 ) -->
                    <div ref="barEl" class="absolute z-10 inline-flex items-center gap-1 pl-0.5 pr-1.5 py-1 rounded-md bg-white/95 border border-gray-200 shadow-sm"
                        :class="barPos ? '' : 'top-2 right-5'" :style="barPos ? { left: `${barPos.x}px`, top: `${barPos.y}px` } : null"
                        title="Ctrl + 휠 = 확대 · 축소 · 스페이스바를 누른 채 끌면 옮기기">
                        <span class="px-0.5 py-0.5 rounded text-gray-400 hover:text-gray-700 hover:bg-gray-100 touch-none" :class="barDrag ? 'cursor-grabbing' : 'cursor-grab'"
                            title="끌어서 옮기기 · 두 번 누르면 제자리( 오른쪽 위 )" @pointerdown="onBarDown" @dblclick="resetBar"><EllipsisVerticalIcon class="w-4 h-4" /></span>
                        <button type="button" class="dt-zb" title="줄이기" @click="stepZoom(-1)"><MinusIcon class="w-4 h-4" /></button>
                        <span class="w-11 text-center text-xs tabular-nums text-gray-600">{{ Math.round(zoom * 100) }}%</span>
                        <button type="button" class="dt-zb" title="키우기" @click="stepZoom(1)"><PlusIcon class="w-4 h-4" /></button>
                        <button type="button" class="ml-0.5 px-2 h-6 rounded text-xs" :class="zoomFit ? 'bg-blue-50 text-blue-700' : 'text-gray-600 hover:bg-gray-100'" title="종이를 이 칸 폭에 맞춥니다" @click="setFit">폭 맞춤</button>
                    </div>
                    </div>

                    <!-- 설정 -->
                    <div class="w-[30rem] shrink-0 border-l border-gray-200 flex flex-col text-sm">
                        <div class="inline-flex p-0.5 m-2 rounded bg-gray-100 shrink-0">
                            <button v-for="z in ZONES" :key="z.key" type="button" class="flex-1 px-2 py-1.5 rounded text-xs"
                                :class="zone === z.key ? 'bg-white shadow-sm font-semibold text-gray-900' : 'text-gray-500 hover:text-gray-700'" @click="setZone(z.key, true)">{{ z.label }}</button>
                        </div>

                        <!-- 품목 표 -->
                        <div v-if="zone === 'table'" class="flex-1 min-h-0 overflow-y-auto px-3 pb-3 space-y-3">
                            <div class="grid grid-cols-2 gap-2">
                                <div><label class="lbl">한 장 줄 수</label><BaseInput v-model="tbl.rows_per_page" type="number" min="1" max="60" class="w-full text-right" :disabled="!canWrite" /></div>
                                <div><label class="lbl">줄 높이 mm</label><BaseInput v-model="tbl.row_h_mm" type="number" min="4" max="100" class="w-full text-right" :disabled="!canWrite" /></div>
                                <div><label class="lbl">머리글 높이 mm</label><BaseInput v-model="tbl.head_h_mm" type="number" min="4" max="30" class="w-full text-right" :disabled="!canWrite" /></div>
                                <div><label class="lbl">글자 크기 pt</label><BaseInput v-model="tbl.size" type="number" min="5" class="w-full text-right" :disabled="!canWrite" /></div>
                            </div>
                            <BaseCheckbox variant="switch" v-model="tbl.sum" true-value="Y" false-value="N" :disabled="!canWrite">합계 줄</BaseCheckbox>
                            <!-- 합계 줄 설정 ( 12-14 ) : 글자 · 나오는 장 — 칸마다는 아래 열 카드에서 -->
                            <div v-if="tbl.sum === 'Y'" class="grid grid-cols-2 gap-2 -mt-1">
                                <div><label class="lbl">합계 글자</label><BaseInput v-model="tbl.sum_label" class="w-full" placeholder="합계" maxlength="20" :disabled="!canWrite" /></div>
                                <div><label class="lbl">나오는 장</label><BaseSelect :model-value="tbl.sum_pages || 'ALL'" @update:model-value="v => tbl.sum_pages = v" :options="SUM_PAGES" class="w-full" :disabled="!canWrite" /></div>
                                <p class="col-span-2 text-[11px] text-gray-400">열마다 합계 줄 칸을 고릅니다 ( 비움 · 글자 · 더하기 ) · 나란히 붙은 「글자」 열은 한 칸으로 합칩니다</p>
                            </div>

                            <div>
                                <div class="flex items-center mb-1">
                                    <span class="lbl !mb-0">열 <span class="font-normal text-gray-400">{{ tbl.columns.length }}</span></span>
                                    <div class="flex-1"></div>
                                    <BaseButton v-if="canWrite" size="sm" variant="secondary" :disabled="tbl.columns.length >= 16" @click="addColumn">+ 열</BaseButton>
                                </div>
                                <div v-for="(c, i) in tbl.columns" :key="i" class="mb-1.5 p-1.5 rounded border border-gray-200 space-y-1">
                                    <div class="flex items-center gap-1">
                                        <BaseSelect :model-value="c.field" :options="columnOptions" size="sm" class="flex-1 min-w-0" :disabled="!canWrite" @update:model-value="v => setColumnField(c, v)" />
                                        <button type="button" class="dt-ico" :disabled="!canWrite || i === 0" title="왼쪽으로" @click="moveColumn(i, -1)">←</button>
                                        <button type="button" class="dt-ico" :disabled="!canWrite || i === tbl.columns.length - 1" title="오른쪽으로" @click="moveColumn(i, 1)">→</button>
                                        <button type="button" class="dt-ico hover:!text-red-500" :disabled="!canWrite || tbl.columns.length <= 1" title="열 빼기" @click="tbl.columns.splice(i, 1)">✕</button>
                                    </div>
                                    <div class="flex items-center gap-1">
                                        <BaseInput v-model="c.label" size="sm" class="flex-1 min-w-0" placeholder="머리글" maxlength="30" :disabled="!canWrite" />
                                        <BaseInput v-model="c.width" type="number" min="0.2" size="sm" class="w-16 text-right" title="너비 비율" :disabled="!canWrite" />
                                        <BaseSelect v-model="c.align" :options="ALIGNS_OPT" size="sm" class="w-20" :disabled="!canWrite" />
                                        <label v-if="!CODE_COLUMNS.includes(c.field)" class="shrink-0 inline-flex items-center gap-0.5 text-[11px] text-gray-600 cursor-pointer" title="칸 폭을 넘으면 아랫줄로 ( 그 행만 높아지고, 넘치면 다음 장으로 )">
                                            <input type="checkbox" class="accent-blue-600" v-model="c.wrap" :disabled="!canWrite" /> 줄바꿈
                                        </label>
                                    </div>
                                    <!-- 코드 열 ( 11-26 ) : QR · 바코드 · 번호 글자 -->
                                    <div v-if="CODE_COLUMNS.includes(c.field)" class="flex items-center gap-1">
                                        <BaseSelect v-model="c.code" :options="CODE_KINDS" size="sm" class="w-28" :disabled="!canWrite" />
                                        <label class="inline-flex items-center gap-0.5 text-[11px] text-gray-600 cursor-pointer"><input type="checkbox" class="accent-blue-600" v-model="c.show_no" :disabled="!canWrite" /> 번호 글자</label>
                                        <template v-if="c.code === 'BARCODE'">
                                            <span class="ml-2 text-[11px] text-gray-500" title="열 너비 대비 ( 20 ~ 100 · 기본 100 )">가로</span>
                                            <BaseInput v-model="c.scale_w" type="number" min="20" max="100" step="5" size="sm" class="w-16 text-right" placeholder="100" :disabled="!canWrite" />
                                            <span class="text-[11px] text-gray-500" title="행 높이 대비 ( 20 ~ 100 · 기본 100 )">세로</span>
                                            <BaseInput v-model="c.scale_h" type="number" min="20" max="100" step="5" size="sm" class="w-16 text-right" placeholder="100" :disabled="!canWrite" />
                                        </template>
                                        <template v-else>
                                            <span class="ml-2 text-[11px] text-gray-500" title="칸 대비 ( 20 ~ 100 · 기본 100 · 정사각형 )">크기</span>
                                            <BaseInput v-model="c.scale" type="number" min="20" max="100" step="5" size="sm" class="w-16 text-right" placeholder="100" :disabled="!canWrite" />
                                        </template>
                                        <span class="text-[11px] text-gray-500">%</span>
                                    </div>
                                    <!-- 합계 줄 칸 ( 12-14 ) -->
                                    <div v-if="tbl.sum === 'Y'" class="flex items-center gap-1">
                                        <span class="text-[11px] text-gray-500 w-12 shrink-0">합계 줄</span>
                                        <div class="inline-flex p-0.5 rounded bg-gray-100">
                                            <button v-for="m in SUM_CELLS" :key="m.key" type="button" class="px-2 py-0.5 rounded text-[11px]"
                                                :class="[sumModeList[i] === m.key ? 'bg-white shadow-sm font-semibold text-gray-900' : 'text-gray-500 hover:text-gray-700', 'disabled:opacity-40 disabled:cursor-not-allowed disabled:hover:text-gray-500']"
                                                :disabled="!canWrite || (m.key === 'SUM' && !canSum(form.doc_type, c.field))"
                                                :title="m.key === 'SUM' && !canSum(form.doc_type, c.field) ? '수량 · 금액 열만 더할 수 있습니다' : ''"
                                                @click="setSumCell(i, m.key)">{{ m.label }}</button>
                                        </div>
                                    </div>
                                </div>
                                <p class="text-[11px] text-gray-400">너비는 비율입니다 ( 열끼리 견줘 나눕니다 ) · 「빈 칸」 열은 손으로 적는 확인란 등에 씁니다</p>
                            </div>
                        </div>

                        <!-- 도장 ( 11-25 ) -->
                        <div v-else-if="zone === 'stamp'" class="flex-1 min-h-0 overflow-y-auto px-3 pb-3">
                            <StampPanel :stamps="form.design.stamps" :images="images" :box-w="pageSize.w" :box-h="pageSize.h" :width="25"
                                :selected="stampSel" :disabled="!canWrite" note="여러 장인 문서는 장마다 같은 자리에 찍힙니다" @select="id => stampSel = id" />
                        </div>

                        <!-- 머리 · 아래 영역 -->
                        <div v-else class="flex-1 min-h-0 overflow-y-auto px-3 pb-3 space-y-3">
                            <div class="grid grid-cols-3 gap-2 items-end">
                                <div><label class="lbl">높이 mm</label><BaseInput v-model="zoneGrid.height_mm" type="number" min="0" class="w-full text-right" :disabled="!canWrite" /></div>
                                <div>
                                    <label class="lbl">열</label>
                                    <div class="flex items-center gap-1">
                                        <button type="button" class="dt-step" :disabled="!canWrite || zoneGrid.cols <= 1" @click="grid.setCols(zoneGrid.cols - 1)">−</button>
                                        <span class="w-5 text-center font-semibold">{{ zoneGrid.cols }}</span>
                                        <button type="button" class="dt-step" :disabled="!canWrite || zoneGrid.cols >= MAX_COLS" @click="grid.setCols(zoneGrid.cols + 1)">+</button>
                                    </div>
                                </div>
                                <div>
                                    <label class="lbl">행</label>
                                    <div class="flex items-center gap-1">
                                        <button type="button" class="dt-step" :disabled="!canWrite || zoneGrid.rows <= 1" @click="grid.setRows(zoneGrid.rows - 1)">−</button>
                                        <span class="w-5 text-center font-semibold">{{ zoneGrid.rows }}</span>
                                        <button type="button" class="dt-step" :disabled="!canWrite || zoneGrid.rows >= MAX_ROWS" @click="grid.setRows(zoneGrid.rows + 1)">+</button>
                                    </div>
                                </div>
                            </div>
                            <div>
                                <label class="lbl">열 너비 비율</label>
                                <div class="flex flex-wrap gap-1"><input v-for="(w, i) in zoneGrid.col_w" :key="i" v-model.number="zoneGrid.col_w[i]" type="number" min="0.2" max="20" step="0.1" class="dt-ratio" :disabled="!canWrite" :title="`${i + 1}열`" /></div>
                            </div>
                            <div>
                                <label class="lbl">행 높이 비율</label>
                                <div class="flex flex-wrap gap-1"><input v-for="(w, i) in zoneGrid.row_h" :key="i" v-model.number="zoneGrid.row_h[i]" type="number" min="0.2" max="20" step="0.1" class="dt-ratio" :disabled="!canWrite" :title="`${i + 1}행`" /></div>
                            </div>
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <BaseCheckbox variant="switch" v-model="zoneGrid.border" true-value="Y" false-value="N" :disabled="!canWrite">칸 선</BaseCheckbox>
                                <div class="flex-1"></div>
                                <BaseButton size="sm" variant="secondary" :disabled="!canWrite || !grid.canMerge.value" @click="grid.merge()">합치기</BaseButton>
                                <BaseButton size="sm" variant="secondary" :disabled="!canWrite || !grid.canSplit.value" @click="grid.split()">나누기</BaseButton>
                                <BaseButton size="sm" variant="secondary" :disabled="!canWrite || !grid.sel.value" @click="grid.clear()">비우기</BaseButton>
                            </div>

                            <div class="border border-gray-200 rounded">
                                <div class="px-2.5 py-1.5 border-b bg-gray-50/70 text-xs font-semibold text-gray-600">칸 내용</div>
                                <div class="p-2.5 space-y-2.5">
                                    <p v-if="!grid.sel.value" class="text-gray-400 text-xs">종이에서 칸을 고르세요. Shift + 클릭으로 여러 칸을 골라 합칩니다.</p>
                                    <p v-else-if="!grid.curTile.value" class="text-gray-500 text-xs">{{ grid.selTiles.value.length }}칸을 골랐습니다. [합치기] 로 한 칸으로 만들 수 있습니다.</p>
                                    <template v-else>
                                        <div class="inline-flex p-0.5 rounded bg-gray-100 w-full">
                                            <button v-for="k in KINDS" :key="k.key" type="button" class="flex-1 px-1 py-1 rounded text-xs" :disabled="!canWrite"
                                                :class="(cur?.type ?? null) === k.key ? 'bg-white shadow-sm font-semibold text-gray-900' : 'text-gray-500 hover:text-gray-700'" @click="setType(k.key)">{{ k.label }}</button>
                                        </div>
                                        <div v-if="cur?.type === 'FIELD'">
                                            <label class="lbl">항목</label>
                                            <BaseSelect v-model="cur.field" :options="fieldOptions" class="w-full" :disabled="!canWrite" />
                                        </div>
                                        <!-- QR · 바코드 칸 ( 11-26 ) -->
                                        <template v-if="cur?.type === 'CODE'">
                                            <div>
                                                <label class="lbl">코드</label>
                                                <BaseSelect v-model="cur.field" :options="codeFieldOptions" class="w-full" :disabled="!canWrite" />
                                            </div>
                                            <div class="flex items-center gap-3">
                                                <BaseSelect v-model="cur.code" :options="CODE_KINDS" class="w-32" :disabled="!canWrite" />
                                                <BaseCheckbox v-model="cur.show_no" :disabled="!canWrite">아래에 번호 글자</BaseCheckbox>
                                            </div>
                                            <div class="flex items-center gap-2">
                                                <template v-if="cur.code === 'BARCODE'">
                                                    <label class="lbl !mb-0">가로</label>
                                                    <BaseInput v-model="cur.scale_w" type="number" min="20" max="100" step="5" class="w-16 text-right" placeholder="100" :disabled="!canWrite" />
                                                    <label class="lbl !mb-0">세로</label>
                                                    <BaseInput v-model="cur.scale_h" type="number" min="20" max="100" step="5" class="w-16 text-right" placeholder="100" :disabled="!canWrite" />
                                                </template>
                                                <template v-else>
                                                    <label class="lbl !mb-0">크기</label>
                                                    <BaseInput v-model="cur.scale" type="number" min="20" max="100" step="5" class="w-16 text-right" placeholder="100" :disabled="!canWrite" />
                                                </template>
                                                <span class="text-xs text-gray-500">%</span>
                                            </div>
                                            <p class="text-[11px] text-gray-400">칸 크기 대비 ( 20 ~ 100 · 기본 100 ) · {{ cur.code === 'BARCODE' ? '바코드는 가로 · 세로를 따로' : 'QR 은 정사각형이라 크기 하나' }}</p>
                                            <p class="text-[11px] text-gray-400">QR · 바코드 모두 번호( 작업지시 번호 · 공정 OP-번호 ) — 화면 어디서든 스캐너로 찍으면 그 작업지시 · 공정으로 이동</p>
                                        </template>
                                        <div v-if="cur?.type === 'TEXT'">
                                            <label class="lbl">글자</label>
                                            <BaseInput v-model="cur.text" class="w-full" placeholder="예: 발 주 서" maxlength="200" :disabled="!canWrite" />
                                        </div>
                                        <template v-if="cur?.type === 'FIELD' || cur?.type === 'TEXT'">
                                            <div class="flex items-end gap-3">
                                                <div class="w-20"><label class="lbl">크기 pt</label><BaseInput v-model="cur.size" type="number" min="5" class="w-full text-right" :disabled="!canWrite" /></div>
                                                <BaseCheckbox v-model="cur.bold" :disabled="!canWrite" class="pb-2">굵게</BaseCheckbox>
                                                <BaseCheckbox v-model="cur.wrap" :disabled="!canWrite" class="pb-2" title="칸보다 길면 다음 줄로 넘깁니다 ( 비고 등 )">여러 줄</BaseCheckbox>
                                            </div>
                                        </template>
                                        <div v-if="cur?.type" class="inline-flex p-0.5 rounded bg-gray-100 w-full">
                                            <button v-for="k in ALIGNS" :key="k.key" type="button" class="flex-1 px-1 py-1 rounded text-xs" :disabled="!canWrite"
                                                :class="cur.align === k.key ? 'bg-white shadow-sm font-semibold text-gray-900' : 'text-gray-500 hover:text-gray-700'" @click="cur.align = k.key">{{ k.label }}</button>
                                        </div>
                                        <BaseCheckbox :model-value="cur?.bg === true" :disabled="!canWrite" @update:model-value="setBg">바탕 회색 ( 항목 이름 칸 )</BaseCheckbox>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- 인쇄 시험 ( 12-22 ) — 화면 사본은 숨기고 인쇄 사본( body 아래 )만 쓴다 -->
        <div v-if="printing" class="hidden">
            <DocPages :doc-type="printJob.docType" :docs="printJob.docs" :design="printJob.design" :orientation="printJob.orientation" :images="images" />
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue';
import { ChevronDoubleLeftIcon, ChevronDoubleRightIcon, EllipsisVerticalIcon, MinusIcon, PlusIcon, PrinterIcon } from '@heroicons/vue/24/outline';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseCheckbox from '@core/Components/Base/BaseCheckbox.vue';
import DocSheet from '@core/Components/Doc/DocSheet.vue';
import DocPages from '@core/Components/Doc/DocPages.vue';
import StampPanel from '@core/Components/Common/StampPanel.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { DOC_TYPES, FIELDS, COLUMNS, CODE_FIELDS, CODE_COLUMNS, SAMPLE, PAGE, MAX_COLS, MAX_ROWS, docTypeLabel, columnDef, starterDesign, paginate, neededHeight, defaultWrap, SUM_CELLS, canSum, sumModes } from '@core/Components/Doc/docDesign';
import { measureLineHeights } from '@core/Components/Doc/measureLines';
import { useGridEdit } from '@core/Components/Doc/useGridEdit';
import { showAlert } from '@core/Utils/message';
import { useToast } from '@core/Composables/useToast';
import { toastErrors } from '@core/Composables/useFormErrors';

defineOptions({ layout: AppLayout });

const page      = usePage();
const menuCode  = page.props.menuCode;
const myPerm    = computed(() => page.props.permissions?.[menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write === true);
const canDelete = computed(() => myPerm.value.can_delete === true);
const { showFlash } = useToast();

const ZONES      = [{ key: 'head', label: '머리 영역' }, { key: 'table', label: '품목 표' }, { key: 'foot', label: '아래 영역' }, { key: 'stamp', label: '도장' }];
const ORIENTS    = [{ value: 'P', label: '세로' }, { value: 'L', label: '가로' }];
const KINDS_BASE = [{ key: null, label: '비움' }, { key: 'FIELD', label: '항목' }, { key: 'TEXT', label: '글자' }];   // 그림 칸은 도장으로 ( 11-25 )
// 코드 칸( QR · 바코드 )은 코드가 있는 문서만 ( 공정흐름표 · 11-26 )
const KINDS      = computed(() => CODE_FIELDS[form.doc_type] ? [...KINDS_BASE, { key: 'CODE', label: 'QR · 바코드' }] : KINDS_BASE);
const CODE_KINDS = [{ value: 'QR', label: 'QR 코드' }, { value: 'BARCODE', label: '바코드' }];
const codeFieldOptions = computed(() => (CODE_FIELDS[form.doc_type] ?? []).map(f => ({ value: f.key, label: f.label })));
const ALIGNS     = [{ key: 'left', label: '왼쪽' }, { key: 'center', label: '가운데' }, { key: 'right', label: '오른쪽' }];
const ALIGNS_OPT = ALIGNS.map(a => ({ value: a.key, label: a.label }));
const fmt1       = (v) => (Math.round(v * 10) / 10).toString();

const templates = ref([]);
const images    = ref({});
const loading   = ref(true);
const saving    = ref(false);
const errorText = ref('');
toastErrors(errorText);   // 오류 문구는 Toast ( 12-11 )
const zone      = ref('head');
const stampSel  = ref(null);   // 고른 도장 id ( 「도장」 탭 )

const clone = (v) => JSON.parse(JSON.stringify(v));
const blank = (type = 'PURCHASE_ORDER') => ({
    doc_template_idx: null, template_name: '', doc_type: type, orientation: 'P', is_default: 'N', is_use: 'Y', remark: null, design: starterDesign(type),
});
const form = reactive(blank());
const snapshot = ref('');   // 마지막으로 열거나 저장한 내용 ( 반응형 — 저장 뒤 '저장하지 않은 변경' 표시가 바로 꺼지게 )
const payload = () => ({
    doc_template_idx: form.doc_template_idx, template_name: form.template_name, doc_type: form.doc_type, orientation: form.orientation,
    is_default: form.is_default, is_use: form.is_use, remark: form.remark, design: clone(form.design),
});
const dirty = computed(() => JSON.stringify(payload()) !== snapshot.value);

// unsaved = 아직 저장한 적 없는 내용으로 연다 ( 복사해서 새로 )
let origin = null, originUnsaved = false;
function load(data, unsaved = false) {
    origin = clone(data); originUnsaved = unsaved;   // [초기화] 가 돌아갈 곳
    Object.assign(form, clone(data));
    form.design.stamps ??= [];   // 도장 없이 저장된 양식 ( 11-25 이전 )
    // 코드 크기 ( 11-26 ) : QR = 크기 하나( scale ) · 바코드 = 가로 · 세로( scale_w · scale_h — 없으면 scale 로 채워 보인다 )
    const sizeUp = (o) => { if (o?.code && (o.type === 'CODE' || o.field)) { o.scale ??= 100; o.scale_w ??= o.scale; o.scale_h ??= o.scale; } };
    [...(form.design.head?.cells ?? []), ...(form.design.foot?.cells ?? []), ...(form.design.table?.columns ?? [])].forEach(sizeUp);
    stampSel.value = null;
    grids.head.clearPick(); grids.foot.clearPick();
    errorText.value = '';
    snapshot.value = unsaved ? '' : JSON.stringify(payload());
}
async function resetForm() {
    if (!origin || !dirty.value) return;
    const r = await showAlert('초기화', '고친 내용을 버리고 수정하기 전 양식으로 되돌립니다.\n되돌릴까요?', 'warning', 'confirm');
    if (!r.isConfirmed) return;
    load(origin, originUnsaved);
}

// ---- 종이 ( 예시 문서 ) ----
const pageSize   = computed(() => PAGE[form.orientation] ?? PAGE.P);
// 화면 배율 ( 12-22 ) — 폭 맞춤( 기본 ) 또는 고른 %( 이 PC 에 기억 ) · 인쇄와는 상관없다
const ZOOM_KEY   = 'mes.docTemplate.zoom';
const PX_PER_MM  = 96 / 25.4;
const clampZoom  = (v) => Math.min(2, Math.max(0.3, v));
const readZoom   = () => { try { const v = Number(localStorage.getItem(ZOOM_KEY)); return v >= 0.3 && v <= 2 ? v : null; } catch (e) { return null; } };
const paperEl    = ref(null);
const paperW     = ref(0);
const manualZoom = ref(readZoom());   // null = 폭 맞춤
const zoomFit    = computed(() => manualZoom.value === null);
const fitZoom    = computed(() => paperW.value ? clampZoom((paperW.value - 40) / (pageSize.value.w * PX_PER_MM)) : (form.orientation === 'L' ? 0.62 : 0.8));
const zoom       = computed(() => manualZoom.value ?? fitZoom.value);
function saveZoom() { try { manualZoom.value === null ? localStorage.removeItem(ZOOM_KEY) : localStorage.setItem(ZOOM_KEY, String(manualZoom.value)); } catch (e) { /* 이번만 */ } }
// 배율을 바꾸면서 기준점( 화면 안 px — 없으면 가운데 )이 가리키던 종이 자리를 그대로 둔다
function applyZoom(z, at = null) {
    const el = paperEl.value, before = zoom.value;
    manualZoom.value = clampZoom(Math.round(z * 100) / 100);
    saveZoom();
    if (!el) return;
    const ax = at?.x ?? el.clientWidth / 2, ay = at?.y ?? el.clientHeight / 2;
    const k = manualZoom.value / before, sx = el.scrollLeft, sy = el.scrollTop;
    nextTick(() => { el.scrollLeft = (sx + ax) * k - ax; el.scrollTop = (sy + ay) * k - ay; });
}
function stepZoom(dir, at = null) { applyZoom((Math.round(zoom.value * 10) + dir) / 10, at); }
function setFit() { manualZoom.value = null; saveZoom(); }
function onWheel(e) {
    if (!e.ctrlKey) return;   // 그냥 휠 · Shift + 휠 = 스크롤( 브라우저 그대로 )
    e.preventDefault();
    const r = paperEl.value.getBoundingClientRect();
    stepZoom(e.deltaY < 0 ? 1 : -1, { x: e.clientX - r.left, y: e.clientY - r.top });
}
// 스페이스바 누른 채 끌기 = 옮기기 — 그동안 칸 고르기 · 도장 끌기( 아래 단계 )로 가지 않게 잡는 단계에서 막는다
const spaceDown = ref(false);
const panning   = ref(false);
let panFrom = null, panMoved = false;
const typing = (t) => !!t?.closest?.('input, textarea, select, [contenteditable="true"]');
function onKeyDown(e) {
    if (e.code !== 'Space' || typing(e.target) || modalStore.top) return;
    e.preventDefault();   // 화면이 아래로 내려가지 않게
    spaceDown.value = true;
}
function onKeyUp(e) { if (e.code === 'Space') spaceDown.value = false; }
function onBlurWin() { spaceDown.value = false; }
function onPanDown(e) {
    if (!spaceDown.value || e.button !== 0) return;
    e.preventDefault(); e.stopPropagation();
    const el = paperEl.value;
    panning.value = true; panMoved = false;
    panFrom = { x: e.clientX, y: e.clientY, sx: el.scrollLeft, sy: el.scrollTop };
    window.addEventListener('pointermove', onPanMove);
    window.addEventListener('pointerup', onPanUp, { once: true });
}
function onPanMove(e) {
    if (!panFrom) return;
    const el = paperEl.value;
    if (Math.abs(e.clientX - panFrom.x) + Math.abs(e.clientY - panFrom.y) > 2) panMoved = true;
    el.scrollLeft = panFrom.sx - (e.clientX - panFrom.x);
    el.scrollTop  = panFrom.sy - (e.clientY - panFrom.y);
}
function onPanUp() {
    window.removeEventListener('pointermove', onPanMove);
    panFrom = null;
    panning.value = false;
    setTimeout(() => { panMoved = false; });   // 끝난 뒤 따라오는 click 까지 막는다
}
function blockWhilePan(e) { if (spaceDown.value || panning.value || panMoved) { e.preventDefault(); e.stopPropagation(); } }
let paperRo = null;
onMounted(() => {
    paperRo = new ResizeObserver(() => { paperW.value = paperEl.value?.clientWidth ?? 0; if (barPos.value) barPos.value = clampBar(barPos.value); });
    if (paperEl.value) paperRo.observe(paperEl.value);
    window.addEventListener('keydown', onKeyDown);
    window.addEventListener('keyup', onKeyUp);
    window.addEventListener('blur', onBlurWin);
});
onBeforeUnmount(() => {
    paperRo?.disconnect();
    window.removeEventListener('keydown', onKeyDown);
    window.removeEventListener('keyup', onKeyUp);
    window.removeEventListener('blur', onBlurWin);
    window.removeEventListener('pointermove', onPanMove);
    window.removeEventListener('pointermove', onBarMove);
});
// 배율 막대 옮기기 ( 12-22 ) — 손잡이로만 · 종이 칸 안 · 자리 기억 · 두 번 누르면 제자리( null = 오른쪽 위 )
const BAR_KEY = 'mes.docTemplate.zoomBar';
const barEl   = ref(null);
const barPos  = ref((() => { try { const v = JSON.parse(localStorage.getItem(BAR_KEY) ?? 'null'); return Number.isFinite(v?.x) && Number.isFinite(v?.y) ? v : null; } catch (e) { return null; } })());
const barDrag = ref(false);
let barFrom = null;
function clampBar(pos) {
    const bar = barEl.value, wrap = bar?.parentElement;
    if (!bar || !wrap) return pos;
    const maxX = Math.max(4, wrap.clientWidth - bar.offsetWidth - 4), maxY = Math.max(4, wrap.clientHeight - bar.offsetHeight - 4);
    return { x: Math.round(Math.min(maxX, Math.max(4, pos.x))), y: Math.round(Math.min(maxY, Math.max(4, pos.y))) };
}
function saveBar() { try { barPos.value ? localStorage.setItem(BAR_KEY, JSON.stringify(barPos.value)) : localStorage.removeItem(BAR_KEY); } catch (e) { /* 이번만 */ } }
function onBarDown(e) {
    if (e.button !== 0) return;
    e.preventDefault();
    const bar = barEl.value;
    barFrom = { mx: e.clientX, my: e.clientY, x: bar.offsetLeft, y: bar.offsetTop };
    barDrag.value = true;
    window.addEventListener('pointermove', onBarMove);
    window.addEventListener('pointerup', onBarUp, { once: true });
}
function onBarMove(e) {
    if (!barFrom) return;
    barPos.value = clampBar({ x: barFrom.x + e.clientX - barFrom.mx, y: barFrom.y + e.clientY - barFrom.my });
}
function onBarUp() {
    window.removeEventListener('pointermove', onBarMove);
    barFrom = null;
    barDrag.value = false;
    saveBar();
}
function resetBar() { barPos.value = null; saveBar(); }
onMounted(() => nextTick(() => { if (barPos.value) barPos.value = clampBar(barPos.value); }));   // 기억한 자리가 지금 칸 밖이면 안으로

// 영역 단추로 고르면 그 영역이 화면 밖일 때 보이게 ( 12-22 )
function revealZone() {
    nextTick(() => {
        const el = paperEl.value, z = el?.querySelector('.ds-active');
        if (!z) return;
        const a = el.getBoundingClientRect(), b = z.getBoundingClientRect();
        if (b.top >= a.top && b.bottom <= a.bottom && b.left >= a.left && b.right <= a.right) return;
        z.scrollIntoView({ block: b.height > a.height ? 'start' : 'nearest', inline: 'nearest', behavior: 'smooth' });
    });
}
// 양식 목록 접기 ( 12-22 · 기억 )
const LIST_KEY = 'mes.docTemplate.listOpen';
const listOpen = ref((() => { try { return localStorage.getItem(LIST_KEY) !== 'N'; } catch (e) { return true; } })());
function setListOpen(v) { listOpen.value = v; try { localStorage.setItem(LIST_KEY, v ? 'Y' : 'N'); } catch (e) { /* 이번만 */ } }
const modalStore = useModalStore();   // 떠 있는 창이 있으면 스페이스바는 그 창 몫
// 인쇄 시험 ( 12-22 ) — 지금 양식의 사본으로 DocPages 를 띄우고( 줄 높이 재기 · 글꼴 기다림 ) 인쇄 창 → 닫히면 내린다
const printing = ref(false);
const printJob = ref(null);
async function testPrint() {
    if (printing.value) return;
    printJob.value = {
        docType: form.doc_type, orientation: form.orientation, docs: [SAMPLE[form.doc_type]].filter(Boolean),
        design: { ...clone(form.design), margin_mm: Number(form.design.margin_mm) || 0 },
    };
    printing.value = true;
    await nextTick(); await nextTick();   // DocPages 가 줄 높이를 재고 다시 그린 뒤
    await (document.fonts?.ready ?? Promise.resolve());
    await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)));
    const done = () => { printing.value = false; printJob.value = null; };
    window.addEventListener('afterprint', done, { once: true });
    window.print();
    setTimeout(() => { if (printing.value) { window.removeEventListener('afterprint', done); done(); } }, 1000);   // afterprint 가 안 오는 브라우저
}
// 예시 문서 첫 장 — 줄바꿈 열이 있으면 줄 높이를 재서 ( 11-24 · 인쇄와 같은 셈 )
const sampleHeights = ref(null);
watch(() => [form.doc_type, form.design, form.orientation], () => nextTick(() => {
    sampleHeights.value = form.design?.table ? measureLineHeights(form.doc_type, form.design, SAMPLE[form.doc_type]?.lines ?? [], form.orientation) : null;
}), { deep: true, immediate: true });
const samplePage = computed(() => paginate(form.doc_type, form.design, SAMPLE[form.doc_type], { writer: page.props.auth?.user?.user_name ?? '', today: '2026-11-18' }, sampleHeights.value)[0]);
const need       = computed(() => neededHeight({ ...form.design, margin_mm: Number(form.design.margin_mm) || 0 }));
const overflow   = computed(() => need.value > pageSize.value.h + 0.01);

// ---- 영역 ----
const newCell = (r, c) => ({ r, c, rs: 1, cs: 1, type: null, field: null, text: null, size: 9, bold: false, align: 'left', wrap: false, bg: false });
const grids = {
    head: useGridEdit(() => form.design.head, { maxCols: MAX_COLS, maxRows: MAX_ROWS, blank: newCell }),
    foot: useGridEdit(() => form.design.foot, { maxCols: MAX_COLS, maxRows: MAX_ROWS, blank: newCell }),
};
const grid     = computed(() => grids[zone.value] ?? null);   // 품목 표면 null
const zoneGrid = computed(() => form.design[zone.value]);
const tbl      = computed(() => form.design.table);
const cur      = computed(() => grid.value?.cur.value ?? null);
function setZone(z, reveal = false) {
    if (zone.value === z) { if (reveal) revealZone(); return; }
    grids.head.clearPick(); grids.foot.clearPick();
    zone.value = z;
    if (reveal) revealZone();   // 단추로 고를 때만 ( 종이에서 누르면 이미 보인다 )
}
function onPick(z, t, ev) {
    if (zone.value !== z) setZone(z);
    if (z !== 'table') grids[z].pick(t, ev);
}

const fieldOptions = computed(() => FIELDS[form.doc_type].map(f => ({ value: f.key, label: f.label })));
function setType(type) {
    const g = grid.value;
    if (!g?.curTile.value || (type === null && !cur.value)) return;
    const cell = g.ensure();
    cell.type = type;
    if (type === 'FIELD') cell.field ??= FIELDS[form.doc_type][0].key;
    if (type === 'TEXT')  cell.text  ??= '';
    if (type === 'CODE') {   // 11-26
        cell.field = CODE_FIELDS[form.doc_type]?.[0]?.key ?? null;
        cell.code ??= 'QR';
        cell.show_no ??= true;
        cell.scale   ??= 100;            // 크기 % ( 11-26 · QR )
        cell.scale_w ??= cell.scale;     // 가로 · 세로 % ( 바코드 )
        cell.scale_h ??= cell.scale;
        cell.align = 'center';
    }
    if (type === 'FIELD' && !FIELDS[form.doc_type].some(f => f.key === cell.field)) cell.field = FIELDS[form.doc_type][0].key;
    g.prune();
}
function setBg(v) {
    const g = grid.value;
    if (!g?.curTile.value) return;
    g.ensure().bg = v === true;
    g.prune();
}

// ---- 품목 표의 열 ----
const columnOptions = computed(() => COLUMNS[form.doc_type].map(c => ({ value: c.key, label: c.label })));
function setColumnField(c, key) {
    const before = columnDef(form.doc_type, c.field), d = columnDef(form.doc_type, key);
    if (!c.label || c.label === before?.head) c.label = key === 'blank' ? '' : d.head;   // 머리글을 고친 적이 없으면 같이 바꾼다
    c.field = key;
    c.align = d.align;
    c.wrap  = defaultWrap(key);   // 품명 · 규격 · 비고 = 줄바꿈 ( 11-24 )
    if (c.sum_cell === 'SUM' && !d.sum) c.sum_cell = 'BLANK';   // 더할 수 없는 열로 바뀌면 합계 칸은 비움 ( 12-14 )
    c.code    = CODE_COLUMNS.includes(key) ? (c.code ?? 'QR') : null;   // 코드 열 ( 11-26 )
    c.show_no = CODE_COLUMNS.includes(key) ? (c.show_no ?? true) : null;
    c.scale   = CODE_COLUMNS.includes(key) ? (c.scale ?? 100) : null;
    c.scale_w = CODE_COLUMNS.includes(key) ? (c.scale_w ?? c.scale ?? 100) : null;
    c.scale_h = CODE_COLUMNS.includes(key) ? (c.scale_h ?? c.scale ?? 100) : null;
}
function addColumn() {
    const used = new Set(tbl.value.columns.map(c => c.field));
    const d = COLUMNS[form.doc_type].find(c => !used.has(c.key)) ?? columnDef(form.doc_type, 'blank');
    const col = { field: d.key, label: d.key === 'blank' ? '' : d.head, width: 1, align: d.align, wrap: defaultWrap(d.key) };
    if (tbl.value.columns.some(c => c.sum_cell)) col.sum_cell = d.sum ? 'SUM' : 'BLANK';   // 합계 줄을 정한 양식이면 새 열도 정해 둔다 ( 12-14 )
    tbl.value.columns.push(col);
}

// ---- 합계 줄 ( 12-14 ) ----
const SUM_PAGES   = [{ value: 'ALL', label: '장마다' }, { value: 'LAST', label: '마지막 장만' }];
const sumModeList = computed(() => sumModes(form.doc_type, tbl.value.columns));
// 처음 고칠 때 지금 보이는 칸( 옛 양식 = 첫 열 글자 + 수량 · 금액 더하기 )을 열마다 적어 두고 바꾼다
function setSumCell(i, mode) {
    const modes = sumModeList.value;
    tbl.value.columns.forEach((c, k) => { c.sum_cell = modes[k]; });
    tbl.value.columns[i].sum_cell = mode;
}
function moveColumn(i, step) {
    const list = tbl.value.columns;
    list.splice(i + step, 0, ...list.splice(i, 1));
}

// ---- 양식 고르기 · 새로 · 복사 ----
async function leaveOk() {
    if (!dirty.value || !canWrite.value) return true;
    const r = await showAlert('저장하지 않은 변경', '고치던 내용을 버리고 넘어갈까요?', 'warning', 'confirm');
    return r.isConfirmed;
}
async function pickTemplate(t) {
    if (t.doc_template_idx === form.doc_template_idx || !(await leaveOk())) return;
    load(t);
}
async function newTemplate() {
    if (!(await leaveOk())) return;
    load(blank());
}
async function copyTemplate() {
    if (!(await leaveOk())) return;
    const src = templates.value.find(t => t.doc_template_idx === form.doc_template_idx);
    load({ ...clone(src), doc_template_idx: null, template_name: `${src.template_name} 복사`.slice(0, 50), is_default: 'N', is_use: 'Y' }, true);
}
function onTypeChange(v) {
    form.doc_type = v;
    form.design   = starterDesign(v);   // 문서마다 항목 · 열이 다르다 — 새 양식만 바꿀 수 있다
    grids.head.clearPick(); grids.foot.clearPick();
}

async function loadTemplates() {
    try {
        const { data } = await window.axios.get(route('config.docTemplate.list'));
        templates.value = data.templates ?? [];
        images.value    = data.images ?? {};
    } catch (e) {
        showFlash('문서 양식을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}

async function save() {
    errorText.value = '';
    if (!String(form.template_name ?? '').trim()) { errorText.value = '양식 이름을 넣으세요.'; return; }
    if (overflow.value) { errorText.value = `배치가 종이 높이( ${pageSize.value.h}mm )를 넘습니다. 한 장 줄 수나 영역 높이를 줄이세요.`; return; }
    saving.value = true;
    try {
        const { data } = await window.axios.post(route('config.docTemplate.save'), payload());
        await loadTemplates();
        const saved = templates.value.find(t => t.doc_template_idx === data.template.doc_template_idx);
        if (saved) load(saved);
        showFlash('저장되었습니다.');
    } catch (e) {
        const s = e.response?.status;
        if (s === 422)      { errorText.value = Object.values(e.response.data.errors ?? {}).flat().join(' / '); showFlash('입력값을 확인하세요', true); }
        else if (s === 403) showFlash('저장 권한이 없습니다.', true);
        else                showFlash('저장에 실패했습니다.', true);
    } finally {
        saving.value = false;
    }
}

async function removeTemplate() {
    const was = form.is_default === 'Y' ? `\n기본 양식입니다 — 지우면 ${docTypeLabel(form.doc_type)}는 원래 배치로 인쇄됩니다.` : '';
    const r = await showAlert('양식 삭제', `[ ${form.template_name} ] 양식을 지웁니다.${was}`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    saving.value = true;
    try {
        await window.axios.post(route('config.docTemplate.del'), { doc_template_idx: form.doc_template_idx });
        await loadTemplates();
        load(templates.value[0] ?? blank());
        showFlash('삭제되었습니다.');
    } catch (e) {
        showFlash(e.response?.status === 403 ? '삭제 권한이 없습니다.' : '삭제에 실패했습니다.', true);
    } finally {
        saving.value = false;
    }
}

onMounted(async () => {
    await loadTemplates();
    load(templates.value[0] ?? blank());
});
</script>

<style scoped>
.lbl { display: block; margin-bottom: 0.25rem; font-size: 13px; font-weight: 500; color: #6b7280; }
.dt-step { width: 1.5rem; height: 1.5rem; border: 1px solid #d1d5db; border-radius: 0.25rem; background: #fff; line-height: 1; color: #4b5563; }
.dt-step:hover:not(:disabled) { background: #f3f4f6; }
.dt-step:disabled, .dt-ico:disabled { opacity: 0.35; }
.dt-ico { flex: none; width: 1.5rem; height: 1.75rem; border-radius: 0.25rem; color: #6b7280; }
.dt-ico:hover:not(:disabled) { background: #f3f4f6; color: #111827; }
.dt-ratio { width: 3rem; height: 1.75rem; padding: 0 0.25rem; border: 1px solid #d1d5db; border-radius: 0.25rem; font-size: 13px; text-align: center; }
.dt-ratio:focus { outline: none; border-color: #2563eb; }
.dt-zb { width: 1.5rem; height: 1.5rem; display: inline-flex; align-items: center; justify-content: center; border-radius: 0.25rem; color: #4b5563; }
.dt-zb:hover { background: #f3f4f6; }
</style>
