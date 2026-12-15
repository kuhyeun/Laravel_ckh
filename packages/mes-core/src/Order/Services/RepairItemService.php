<?php

namespace MesCore\Order\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Basic\Services\PolicyService;
use MesCore\Config\Models\Item;

/**
 * 현물품 ( 12-09 · 현물수정 재설계 1단계 )
 *   현물수정 = 불량이 아니라 만든 · 만들던 · 출하한 품목의 방식( 노선 )이 바뀌어 다시 만드는 것
 *   그 물건은 원래 품목( A )이 아니라 A 의 현물품( A-RP · 소분류 REPAIR )으로 입고해 따로 관리하고, 현물수정 작업지시의 자재로 써서 A 를 다시 생산한다
 *   현물품은 품목마다 하나 — 처음 현물 입고할 때 A 를 본떠 자동으로 만든다 ( 품번 · 품명 · 규격 · 단위 · 재질 같음 · 판매 안 함 · 라우팅 없음 )
 *   시스템 설정 「현물수정 사용」( feature.repair )이 켜져 있어야 한다
 */
class RepairItemService {

    public const SUFFIX = '-RP';

    public function __construct(private PolicyService $policy) {}

    public function enabled(): bool {
        return $this->policy->isEnabled('feature.repair');
    }

    public function assertEnabled(): void {
        if (!$this->enabled()) {
            throw ValidationException::withMessages(['feature' => ['현물수정을 쓰지 않는 설정입니다. ( 시스템 설정 > 현물수정 사용 )']]);
        }
    }

    // 이미 만든 현물품 ( 없으면 null )
    public function find(Item $base): ?Item {
        if ($base->item_kind === Item::KIND_REPAIR) {
            return $base;
        }
        return Item::where('base_item_idx', $base->item_idx)->where('item_kind', Item::KIND_REPAIR)->orderBy('item_idx')->first();
    }

    // 현물품 — 없으면 만든다 ( 호출하는 쪽의 트랜잭션 안에서 · 원래 품목 행을 잠가 둘이 동시에 만들지 않게 )
    public function itemFor(Item $base): Item {
        $this->assertEnabled();
        if ($base->item_kind === Item::KIND_REPAIR) {
            return $base;
        }
        if ($base->item_type !== 'PRODUCT') {
            throw ValidationException::withMessages(['item_idx' => ["{$base->item_code} 은 제품이 아니라 현물로 입고할 수 없습니다."]]);
        }

        return DB::transaction(function () use ($base) {
            Item::whereKey($base->item_idx)->lockForUpdate()->first();
            if ($found = $this->find($base)) {
                return $found;
            }
            $item = $base->replicate(['cycle_time_sec']);
            $item->fill([
                'item_code'        => $this->nextCode($base->item_code),
                'item_kind'        => Item::KIND_REPAIR,
                'base_item_idx'    => $base->item_idx,
                'procure_type'     => 'NONE',
                'is_sale'          => 'N',
                'routing_idx'      => null,
                'safety_stock'     => 0,
                'moq'              => 0,
                'order_cycle_days' => 0,
                'std_sale_price'   => 0,
                'std_buy_price'    => 0,
                'std_subcon_price' => 0,
                'is_use'           => 'Y',
                'remark'           => "현물품 ( {$base->item_code} · 자동 생성 )",
            ]);
            $item->save();
            return $item;
        });
    }

    // 품번-RP ( 겹치면 -RP2 · -RP3 … — 제품 품번은 품번만으로 유일 )
    private function nextCode(string $code): string {
        $base = mb_substr($code, 0, 40 - mb_strlen(self::SUFFIX) - 2);
        for ($n = 1; ; $n++) {
            $try = $base . self::SUFFIX . ($n > 1 ? $n : '');
            if (!Item::where('item_code', $try)->exists()) {
                return $try;
            }
        }
    }
}
