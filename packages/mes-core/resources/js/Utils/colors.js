// 색 — 스타일 가이드 §7-1 ( JS 에서 HEX 가 필요할 때 여기서만 가져온다 · 값 = Tailwind 기본 팔레트 )
//   화면 template 은 클래스( text-gray-400 ) · CSS 는 theme('colors.gray.400') — 어디서도 HEX 를 손으로 치지 않는다
//   단계가 더 필요하면 이 표 · 스타일 가이드 표에 같이 올린다
export const COLORS = {
    white:    '#ffffff',

    gray50:   '#f9fafb',
    gray100:  '#f3f4f6',
    gray200:  '#e5e7eb',
    gray300:  '#d1d5db',
    gray400:  '#9ca3af',
    gray500:  '#6b7280',
    gray600:  '#4b5563',
    gray700:  '#374151',
    gray800:  '#1f2937',

    blue50:   '#eff6ff',
    blue200:  '#bfdbfe',
    blue300:  '#93c5fd',
    blue400:  '#60a5fa',
    blue500:  '#3b82f6',
    blue600:  '#2563eb',
    blue700:  '#1d4ed8',
    blue800:  '#1e40af',
    blue950:  '#172554',   // 옅은 파랑 바탕 위 글자 ( 달력 막대 — 11-12 )

    red50:    '#fef2f2',
    red200:   '#fecaca',   // 옅은 빨강 바탕 ( 달력 작업지시 지연 막대 — 11-25 )
    red500:   '#ef4444',
    red600:   '#dc2626',
    red700:   '#b91c1c',
    red800:   '#991b1b',

    amber50:  '#fffbeb',
    amber200: '#fde68a',
    amber300: '#fcd34d',   // 옅은 강조 바탕 ( 예 : 달력 막대 — 어두운 글자 ) · 11-05 예시로 추가
    amber400: '#fbbf24',
    amber600: '#d97706',
    amber700: '#b45309',
    amber900: '#78350f',   // 노랑 바탕 위 글자 ( 달력 막대 — 11-12 )

    green50:  '#f0fdf4',
    green200: '#bbf7d0',
    green600: '#16a34a',
    green700: '#15803d',
    green800: '#166534',   // 옅은 초록 바탕 위 글자 ( 계획 달력 · 테이블 막대 — 12-17 )
    green950: '#052e16',   // 초록 바탕 위 글자 ( 달력 막대 — 11-12 )

    sky100:   '#e0f2fe',   // 그리드 고른 행( row-selected ) — 이 하나만 다른 계열
};

// 상태 색 ( 스타일 가이드 §7 상태 색 ) — 모듈 *Codes.js 가 이것을 쓴다
export const STATUS_COLOR = {
    idle:      COLORS.gray500,    // 시작 전 : 대기 · 미확정
    active:    COLORS.blue400,    // 진행 · 확정
    done:      COLORS.green600,   // 끝남 : 완료
    attention: COLORS.amber300,   // 손이 필요함 : 검사대기 · 결재 · 미달
    bad:       COLORS.red600,     // 불합격 · 반려 · 지연
    off:       COLORS.gray400,    // 취소 · 미사용
};

// 계획 · 작업지시 막대 ( 생산계획관리 달력 · 테이블 · 배치 창 공통 — 12-17 ) — 색은 여기만 고치면 모두 바뀐다
//   fill : 막대 바탕 · line : 달력 점선 테두리 ( 계획만 ) · text : 막대 위 글자
export const PLAN_TONE = {
    // 계획 — 상태( 지시 일부 · 지시 완료 )와 상관없이 한 색 · 노랑 ( 아직 지시를 내려야 할 일 )
    plan:     { fill: COLORS.amber200, line: COLORS.amber400, text: COLORS.amber900 },
    canceled: { fill: COLORS.gray50, line: COLORS.gray400, text: COLORS.gray700 },   // 취소된 계획 ( 달력만 )
    // 작업지시 ( 진하게 )
    run:      { fill: '#3B82F6', text: COLORS.white },        // 진행 ( 대기 포함 )
    done:     { fill: '#1fbd59', text: COLORS.white },       // 완료
    late:     { fill: '#c25550', text: COLORS.white },          // 지연 ( 기한이 지났는데 안 끝남 )
};

// 차트 계열색 — 화면 상태색과 섞이지 않게 따로 ( 일부러 팔레트 밖 · §7-1 )
export const CHART = {
    blue:   '#2a78d6',
    orange: '#eb6834',
    green:  '#1baf7a',
    violet: '#8a5cd6',   // 4번째 범주 ( 외주 검사 )
    faded:  '#c9d9ee',   // 고르지 않은 막대
    ink:    '#0b0b0b',   // 축 · 제목 글자
};

// 취소 배지 ( 12-14 ) — 취소 줄( 회색 · 취소선 ) 안의 상태 「취소」 : 선이 안 그어지게 inline-block · 연한 빨강
//   template 은 클래스 그대로( inline-block px-1.5 rounded bg-red-50 text-red-600 no-underline ) · DataGrid formatter 는 이 HTML
export const cancelBadgeHtml = (text = '취소') =>
    `<span style="display:inline-block;padding:0 6px;border-radius:4px;background:${COLORS.red50};color:${COLORS.red600};text-decoration:none">${text}</span>`;
