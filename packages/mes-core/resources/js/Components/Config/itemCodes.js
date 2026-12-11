// 품목 구분값 ( 서버 Item::KINDS_BY_TYPE 과 동일하게 유지 )
//   구분 기준은 "단독으로 파는가" — 단독 판매 FINISHED / 사내 소비 SEMI
//   세트 ( 11-27 ) : 대분류 SET — 구성 품목만 가진다 · 수주에서 고르면 구성품으로 펼친다 · 다른 메뉴에는 안 나온다

export const ITEM_TYPES = [
    { value: 'MATERIAL', label: '자재' },
    { value: 'PRODUCT',  label: '제품' },
    { value: 'SET',      label: '세트' },
];

export const ITEM_KINDS = {
    MATERIAL: [
        { value: 'RAW',        label: '원자재' },
        { value: 'SUB',        label: '부자재' },
        { value: 'OUTSOURCED', label: '외주가공품' },   // 11-12 : 원소재( STOCK )를 없애고 부자재 · 외주가공품 추가
    ],
    PRODUCT: [
        { value: 'FINISHED', label: '완제품' },
        { value: 'SEMI',     label: '반제품' },
    ],
    SET: [
        { value: 'SET',      label: '세트' },   // 소분류 없음 ( 화면에 칸을 숨기고 늘 SET )
    ],
};

// 공구 ( 11-30 ) : 품목관리에서는 고르지 않는다( ITEM_TYPES 에 없음 ) — 이름만 ( 공구 관리 · 발주 · 입고 )
export const itemTypeLabel = (value) => value === 'TOOL' ? '공구' : (ITEM_TYPES.find(t => t.value === value)?.label ?? value);

// 현물 ( 12-09 · REPAIR ) : 현물수정 — 품목을 처음 현물 입고할 때 자동으로 만든다( 품번-RP ) · 품목관리에서 새로 고르지 않는다
export const itemKindLabel = (value) =>
    value === 'TOOL' ? '공구' : value === 'REPAIR' ? '현물' : (Object.values(ITEM_KINDS).flat().find(k => k.value === value)?.label ?? value);
