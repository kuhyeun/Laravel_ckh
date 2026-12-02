<?php

namespace MesCore\Equip\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

// 계측기 점검 이력 ( 12-01 ) — 한 줄씩 쌓는다 ( 고치지 않음 · 잘못 넣으면 지우고 다시 )
class GaugeCheck extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'gauge_check';
    protected $primaryKey = 'gauge_check_idx';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = null;

    const TYPES   = ['REGULAR' => '정기점검', 'CALIBRATION' => '교정', 'REPAIR' => '수리', 'ETC' => '기타'];
    const RESULTS = ['PASS' => '합격', 'FAIL' => '불합격', 'ADJUSTED' => '조정 후 사용'];

    protected $fillable = ['gauge_idx', 'check_date', 'check_type', 'result', 'checker', 'content'];

    protected function casts(): array {
        return ['check_date' => 'date:Y-m-d'];
    }

    protected static function booted(): void {
        static::creating(fn (self $m) => $m->create_account_idx ??= Auth::id() ?? 0);
    }
}
