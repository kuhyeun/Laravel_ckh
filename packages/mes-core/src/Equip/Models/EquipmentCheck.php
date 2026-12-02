<?php

namespace MesCore\Equip\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

// 설비 점검 이력 ( 12-01 · 설비관리 > 설비보전관리 ) — 설비 등록은 기준정보관리 · 여기서는 이력만 한 줄씩 ( 고치지 않음 — 지우고 다시 )
class EquipmentCheck extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'equipment_check';
    protected $primaryKey = 'equipment_check_idx';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = null;

    const TYPES   = ['REGULAR' => '정기점검', 'REPAIR' => '수리', 'PART' => '부품 교체', 'ETC' => '기타'];
    const RESULTS = ['NORMAL' => '정상', 'ABNORMAL' => '이상', 'FIXED' => '조치 완료'];

    protected $fillable = ['equipment_idx', 'check_date', 'check_type', 'result', 'checker', 'content'];

    protected function casts(): array {
        return ['check_date' => 'date:Y-m-d'];
    }

    protected static function booted(): void {
        static::creating(fn (self $m) => $m->create_account_idx ??= Auth::id() ?? 0);
    }
}
