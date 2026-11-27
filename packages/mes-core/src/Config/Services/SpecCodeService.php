<?php

namespace MesCore\Config\Services;

use Illuminate\Support\Facades\Auth;
use MesCore\Basic\Models\SystemCode;
use MesCore\Config\Models\Item;

// 규격 코드 ( 코드관리 그룹 SPEC ) — 품목 규격의 기준 목록 ( docs/품목-규격구분-설계.md §5 )
//   코드키 = 규격 비교 값( Item::specKey — 공백 · 대소문자 · x/× 무시 ) → 같은 규격이 두 번 등록되지 않는다 · 코드명 = 입력한 그대로
//   품목 규격은 목록에 없어도 넣을 수 있다 → 품목 저장 · 엑셀 등록 · 새 자재 등록 때 없는 규격은 여기에 자동으로 더한다
//   재질 ( 코드관리 그룹 MATERIAL · 11-27 ) 도 같은 방식 — 코드키 = 같은 비교 값 · 품목 저장 · 엑셀 등록 때 없는 재질은 자동으로 더한다
class SpecCodeService {

    public const GROUP          = 'SPEC';
    public const MATERIAL_GROUP = 'MATERIAL';
    public const GROUPS         = [self::GROUP, self::MATERIAL_GROUP];   // 코드키를 비교 값으로 맞추는 그룹 ( 코드관리 저장 )

    // 없으면 더한다 ( 이미 있으면 그대로 — 미사용이어도 다시 켜지 않는다 ) → 그 코드
    public function ensure(?string $spec, string $group = self::GROUP): ?SystemCode {
        $spec = trim((string) $spec);
        if ($spec === '') {
            return null;
        }
        $key = Item::specKey($spec);
        return SystemCode::where('system_code_group_key', $group)->where('system_code_key', $key)->first()
            ?? SystemCode::create([
                'system_code_group_key' => $group,
                'system_code_key'       => $key,
                'system_code_name'      => mb_substr($spec, 0, 200),
                'is_use'                => 'Y',
                'sort_order'            => min(9999, (int) SystemCode::where('system_code_group_key', $group)->max('sort_order') + 1),
                'create_account_idx'    => Auth::id() ?? 0,
            ]);
    }

    // 재질 ( 11-27 )
    public function ensureMaterial(?string $material): ?SystemCode {
        return $this->ensure($material, self::MATERIAL_GROUP);
    }
}
