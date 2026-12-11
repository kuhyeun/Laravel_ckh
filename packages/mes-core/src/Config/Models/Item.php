<?php

namespace MesCore\Config\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

// 품목 마스터 ( BAS-02 )
class Item extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'item';
    protected $primaryKey = 'item_idx';
    public $incrementing  = true;

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    // 대분류 → 허용 소분류 ( E_ITEM_KIND_MISMATCH 검증 기준 )
    //   구분 기준은 "단독으로 파는가" — 단독 판매 FINISHED / 사내 소비 SEMI
    //   세트 ( 11-27 ) : 대분류 SET — 소분류도 SET 하나 · 구성 품목만 가진다( item_set_line ) · 수주에서 고르면 구성품으로 펼친다 · 생산 · 재고 · 출하에는 쓰지 않는다
    const KINDS_BY_TYPE = [
        'MATERIAL' => ['RAW', 'SUB', 'OUTSOURCED'],   // 원자재 · 부자재 · 외주가공품 ( 11-12 — 원소재 STOCK 은 없앰 )
        'PRODUCT'  => ['FINISHED', 'SEMI'],
        'SET'      => ['SET'],
    ];
    const TYPE_SET = 'SET';
    // 공구 ( 11-30 · 공구 관리 9003 ) : 대분류 TOOL · 소분류 TOOL — 품목관리에서는 다루지 않는다( KINDS_BY_TYPE 에 없음 )
    //   조달 구분 구매 · 판매 안 함 고정 · 발주 · 입고 품목 고르기에서만 나온다 · LOT · 수입검사 없음( 수량 관리 )
    const TYPE_TOOL = 'TOOL';
    // 현물품 ( 12-09 · 현물수정 ) : 대분류 PRODUCT · 소분류 REPAIR — 품목을 처음 현물 입고할 때 자동으로 만든다( RepairItemService · 품번-RP )
    //   품목관리에서 새로 고르지 않는다( KINDS_BY_TYPE 에 없음 ) · 원래 품목 = base_item_idx · 판매 안 함 · 작업지시 품목 X ( 작업지시의 자재로만 )
    const KIND_REPAIR = 'REPAIR';

    // 1개 생산 표준시간( cycle_time_sec ) = 기본 라우팅의 공정별 개당 시간 합계
    //   품목 저장( 라우팅 변경 ) · 라우팅 저장( 줄 변경 ) 때 다시 계산한다. 라우팅이 없으면 0
    //   $itemIdxs 가 null 이면 전체 ( 초기 채움 )
    public static function refreshCycleTime(?array $itemIdxs = null): void {
        $sums = DB::table('routing_line')->selectRaw('routing_idx, SUM(cycle_time_sec) AS s')->groupBy('routing_idx');

        DB::table('item')
            ->leftJoinSub($sums, 'r', 'r.routing_idx', '=', 'item.routing_idx')
            ->when($itemIdxs !== null, fn ($q) => $q->whereIn('item.item_idx', $itemIdxs ?: [0]))
            ->update(['item.cycle_time_sec' => DB::raw('COALESCE(r.s, 0)')]);
    }

    // 단위 코드 그룹 ( system_code )
    const UNIT_CODE_GROUP = 'UNIT';

    /**
     * 업무 목록의 품목 표시 — "품명 [품번]" ( 규격 · 재질은 목록에 따로 칸 — 스타일 가이드 §5-0-1 )
     *   화면 쪽 같은 형식 : Utils/format.js itemLabel() / short 는 예전 호출과 맞추려고 남김 ( 같은 결과 )
     */
    public static function labelOf(?self $item, bool $short = false): string {
        if (!$item) return '';
        return trim(($item->item_name ?? '') . ($item->item_code ? " [{$item->item_code}]" : ''));
    }

    protected $fillable = [
        'item_code',
        'item_name',
        'item_type',
        'item_kind',
        'base_item_idx',   // 현물품의 원래 품목 ( 12-09 )
        'procure_type',
        'is_sale',
        'spec_unit',
        'spec',
        'material',
        'routing_idx',
        'serial_use',
        'pack_qty',
        'safety_stock',
        'order_cycle_days',
        'moq',
        'unit_round',
        'spec_dim',
        'min_usable_spec',
        'calc_code',
        'std_sale_price',
        'std_buy_price',
        'std_subcon_price',
        'is_use',
        'remark',
        'create_account_idx',
        'update_account_idx',
    ];

    protected $attributes = [
        'spec_unit'  => 'EA',
        'serial_use' => 'N',
        'spec_dim'   => 1,
        'is_use'     => 'Y',
    ];

    // decimal 은 문자열로 내려와 그리드/폼에서 '0.000' 으로 보이므로 float 로 변환
    protected function casts(): array {
        return [
            'pack_qty'         => 'float',
            'safety_stock'     => 'float',
            'order_cycle_days' => 'integer',
            'moq'              => 'float',
            'unit_round'       => 'float',
            'spec_dim'         => 'integer',
            'min_usable_spec'  => 'float',
            'cycle_time_sec'   => 'float',
            'std_sale_price'   => 'float',
            'std_buy_price'    => 'float',
            'std_subcon_price' => 'float',
        ];
    }

    // 품목 고르기( ItemPicker )의 선택지 칸 — 품목을 고르는 화면은 모두 forPicker() 로 이 칸을 내려 준다
    //   표시 · 찾기 규칙이 바뀌면 여기와 ItemPicker 만 고친다 ( 화면마다 칸 목록을 따로 적지 않는다 )
    public const PICKER_COLUMNS = ['item_idx', 'item_code', 'item_name', 'spec', 'material', 'spec_unit', 'item_type', 'item_kind', 'procure_type', 'is_sale', 'is_use'];

    // 조달 구분 ( 11-13 ) — 자재 : 구매 · 생산 · 사급 / 제품 : 생산 · 구매( 사서 쓰는 상품 · 반제품 )
    //   NONE = 생산 ( 11-26 · 전에는 '해당 없음' — 값은 그대로 이름만 · 구매가 아니면 발주 · 구매 소요에서 빠지는 것도 그대로 )
    public const PROCURE_TYPES = ['BUY' => '구매', 'SUPPLIED' => '사급', 'NONE' => '생산'];

    // 선택지 칸 + 그 화면에만 필요한 칸( 단가 · 포장 수량 등 )
    public function scopeForPicker(\Illuminate\Database\Eloquent\Builder $query, array $extra = []): \Illuminate\Database\Eloquent\Builder {
        return $query->select(array_values(array_unique(array_merge(self::PICKER_COLUMNS, $extra))));
    }

    // 선택지 한 줄 ( 새로 등록한 품목을 화면 선택지에 더할 때 )
    public function pickerRow(): array {
        return $this->only(self::PICKER_COLUMNS);
    }

    /**
     * 규격 비교 값 — 품번 + 이 값이 유일 ( docs/품목-규격구분-설계.md )
     *   공백( 앞뒤 · 가운데 ) 무시 · 대소문자 무시 · x / X / × 같게 → "100 x 10" = "100X10" = "100×10"
     */
    public static function specKey(?string $spec): string {
        $s = preg_replace('/\s+/u', '', (string) $spec);
        $s = mb_strtoupper(str_replace(['×', 'x'], 'X', $s));
        return mb_substr($s, 0, 100);
    }

    // 등록자/수정자 자동 채움 ( Auth 없으면 0 = 시스템 ) · 규격 비교 값
    protected static function booted(): void {
        static::saving(function (self $m) {
            $m->spec_key = self::specKey($m->spec);
            // 조달 구분 · 판매 여부 : 비어 있으면 대분류 기본값 ( 자재 = 구매 · 판매 안 함 / 제품 = 생산 · 판매 )
            //   대분류에 없는 값은 기본값으로 ( 제품에 '사급' ) — 자재도 생산( NONE )을 고를 수 있다 ( 11-26 )
            //   일부 칸만 읽어 온 모델( select )을 저장할 때는 건드리지 않는다 — 읽지 않은 칸을 기본값으로 덮지 않게
            $isMaterial = $m->item_type === 'MATERIAL';
            $has        = fn (string $k) => !$m->exists || array_key_exists($k, $m->getAttributes());
            if ($m->item_type === self::TYPE_TOOL) {   // 공구 : 구매 · 판매 안 함 · 소분류 TOOL 고정 ( 11-30 )
                $m->item_kind = self::TYPE_TOOL;
                if ($has('procure_type')) $m->procure_type = 'BUY';
                if ($has('is_sale'))      $m->is_sale = 'N';
                return;
            }
            if ($m->item_type !== null && $has('procure_type') && !in_array($m->procure_type, $isMaterial ? ['BUY', 'NONE', 'SUPPLIED'] : ['NONE', 'BUY'], true)) {
                $m->procure_type = $isMaterial ? 'BUY' : 'NONE';
            }
            if ($m->item_type !== null && $has('is_sale') && !in_array($m->is_sale, ['Y', 'N'], true)) {
                $m->is_sale = $isMaterial ? 'N' : 'Y';
            }
        });
        static::creating(function (self $m) {
            if (empty($m->create_account_idx)) {
                $m->create_account_idx = Auth::id() ?? 0;
            }
        });
        static::updating(function (self $m) {
            $m->update_account_idx = Auth::id();
        });
    }

}
