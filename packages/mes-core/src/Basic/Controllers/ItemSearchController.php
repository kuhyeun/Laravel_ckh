<?php

namespace MesCore\Basic\Controllers;

use Illuminate\Http\Request;
use MesCore\Config\Models\Item;
use MesCore\Http\Controller;

// 품목 고르기( ItemPicker 서버 모드 ) 공용 검색 — 로그인만 ( 여러 화면이 같이 쓴다 · 조회만 )
//   30개씩 ( 목록 끝까지 스크롤하면 다음 30개 — offset ) · 찾기 = 낱말이 모두 품번 · 품명 · 재질 · 규격 어딘가에 ( 규격은 공백 · 대소문자 · x/× 무시 )
//   code 를 주면 그 품번만( 정확히 — 같은 품번의 규격들 : 수주 [자재] 창 규격 칸 )
//   ids 를 주면 그 품목만 ( 고른 값의 이름 표시 — 다른 거르기는 보지 않는다 )
//   extra : 화면이 고른 뒤 쓰는 칸만 허용 ( 단가 · 포장 수량 · 라우팅 )
//   용도 거르기 ( 11-13 · 품목의 조달 구분 · 판매 여부 ) — 하나만 준다
//     use=PURCHASE : 발주서 — 조달 구분이 구매인 것만 ( 자재 · 제품 상관없이 )
//     use=RECEIPT  : 수동 입고 — 자재 전부 + 구매인 제품
//     use=SALE     : 출하 — 판매 여부가 켜진 것 ( 자재도 ) · types 를 같이 주면 그 대분류 안에서 ( 수주 = 제품만 )
//     use=SET_PART : 세트 구성품 ( 11-27 ) — 제품 전부 · 판매 여부가 켜진 자재
//   세트( 대분류 SET · 11-27 )는 types 에 SET 을 적은 화면( 수주 )에서만 나온다 — 그 밖의 메뉴( BOM · 재고 · 출하 … )에는 안 나온다
//   공구( 대분류 TOOL · 11-30 )는 발주 · 수동 입고( use=PURCHASE · RECEIPT )와 types 에 TOOL 을 적은 화면( 공구 관리 )에서만 나온다
class ItemSearchController extends Controller {

    private const LIMIT = 30;
    private const EXTRA = ['std_sale_price', 'std_buy_price', 'pack_qty', 'routing_idx'];

    public function search(Request $request) {
        $v = $request->validate([
            'q'                => 'nullable|string|max:100',
            'search_field'     => 'nullable|in:item_code,item_name,material,spec',
            'code'             => 'nullable|string|max:40',
            'types'            => 'nullable|array',
            'types.*'          => 'in:MATERIAL,PRODUCT,SET,TOOL',
            'use'              => 'nullable|in:PURCHASE,RECEIPT,SALE,SET_PART',
            'exclude'          => 'nullable|array|max:50',
            'exclude.*'        => 'integer',
            'ids'              => 'nullable|array|max:50',
            'ids.*'            => 'integer',
            'extra'            => 'nullable|array',
            'extra.*'          => 'in:' . implode(',', self::EXTRA),
            'include_inactive' => 'nullable|boolean',
            'offset'           => 'nullable|integer|min:0',
            'limit'            => 'nullable|integer|min:1|max:50',
        ]);
        $extra = $v['extra'] ?? [];

        if (!empty($v['ids'])) {
            return response()->json(['rows' => Item::forPicker($extra)->whereIn('item_idx', $v['ids'])->get(), 'has_more' => false]);
        }

        $limit  = (int) ($v['limit'] ?? self::LIMIT);
        $offset = (int) ($v['offset'] ?? 0);
        $words  = array_values(array_filter(preg_split('/\s+/u', trim((string) ($v['q'] ?? '')))));

        $rows = Item::forPicker($extra)
            ->when(empty($v['include_inactive']), fn ($q) => $q->where('is_use', 'Y'))
            ->when(!empty($v['types']), fn ($q) => $q->whereIn('item_type', $v['types']))
            ->when(($v['use'] ?? null) === 'PURCHASE', fn ($q) => $q->where('procure_type', 'BUY'))
            ->when(($v['use'] ?? null) === 'RECEIPT', fn ($q) => $q->where(fn ($o) => $o->where('item_type', 'MATERIAL')->orWhere('procure_type', 'BUY')))
            ->when(($v['use'] ?? null) === 'SALE', fn ($q) => $q->where('is_sale', 'Y'))
            ->when(($v['use'] ?? null) === 'SET_PART', fn ($q) => $q->where(fn ($o) => $o->where('item_type', 'PRODUCT')->orWhere(fn ($m) => $m->where('item_type', 'MATERIAL')->where('is_sale', 'Y'))))
            ->when(!in_array('SET', $v['types'] ?? [], true), fn ($q) => $q->where('item_type', '!=', 'SET'))
            ->when(!in_array('TOOL', $v['types'] ?? [], true) && !in_array($v['use'] ?? null, ['PURCHASE', 'RECEIPT'], true), fn ($q) => $q->where('item_type', '!=', Item::TYPE_TOOL))
            ->when(isset($v['code']) && $v['code'] !== '', fn ($q) => $q->where('item_code', $v['code']))
            ->when(!empty($v['exclude']), fn ($q) => $q->whereNotIn('item_idx', $v['exclude']))
            ->when($words, function ($q) use ($words, $v) {
                $field = $v['search_field'] ?? null;   // 검색 조건 ( 12-02 · 비우면 통합 )
                foreach ($words as $w) {
                    $like = '%' . addcslashes($w, '%_\\') . '%';
                    $key  = '%' . addcslashes(Item::specKey($w), '%_\\') . '%';
                    $q->where(fn ($o) => match ($field) {
                        'item_code' => $o->where('item_code', 'like', $like),
                        'item_name' => $o->where('item_name', 'like', $like),
                        'material'  => $o->where('material', 'like', $like),
                        'spec'      => $o->where('spec', 'like', $like)->orWhere('spec_key', 'like', $key),
                        default     => $o->where('item_code', 'like', $like)->orWhere('item_name', 'like', $like)->orWhere('material', 'like', $like)
                            ->orWhere('spec', 'like', $like)->orWhere('spec_key', 'like', $key),
                    });
                }
            })
            ->orderByRaw("item_type = 'MATERIAL' DESC")   // 자재 · 제품이 섞이면 자재 먼저 ( 발주 · 입고 · BOM )
            ->orderBy('item_code')->orderBy('item_idx')
            ->offset($offset)->limit($limit + 1)
            ->get();

        return response()->json(['rows' => $rows->take($limit)->values(), 'has_more' => $rows->count() > $limit]);
    }
}
