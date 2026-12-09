<?php

namespace MesCore\Config\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

// 공정 ( BAS-04 )
class Process extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'process';
    protected $primaryKey = 'process_idx';
    public $incrementing  = true;

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    const TYPES            = ['PRODUCTION', 'INSPECTION', 'EQUIPMENT', 'SUBCON'];
    const TYPE_INSPECTION  = 'INSPECTION';
    const TYPE_EQUIPMENT   = 'EQUIPMENT';
    const TYPE_SUBCON      = 'SUBCON';      // 외주 : 실적은 외주 입고로만 ( 외주관리 14000 )   // 설비생산 : 사용 가능 설비 1개 이상 필수
    const INSPECTION_KINDS = ['NORMAL', 'IFL'];

    // 시스템 공정 system_key ( ProcessSeeder ) — 원자재출고 : 완료할 때 지시 자재가 다 출고됐는지 본다 / 포장 : 수량을 쌓는다
    const SYS_RM_OUT = 'RM_OUT';
    const SYS_PACK   = 'PACK';

    protected $fillable = [
        'process_code',
        'process_name',
        'process_type',
        'class_code',
        'inspection_kind',
        'insp_first', 'insp_middle', 'insp_last',   // 초 · 중 · 종 검사 기본값 ( 생산 공정 · 11-18 )
        'default_partner_idx',   // 기본 외주처 ( 외주 공정만 · 11-25 )
        'is_system',
        'system_key',
        'is_use',
        'remark',
        'create_account_idx',
        'update_account_idx',
    ];

    protected $attributes = [
        'is_system' => 'N',
        'is_use'    => 'Y',
    ];

    protected static function booted(): void {
        static::creating(function (self $m) {
            if (empty($m->create_account_idx)) {
                $m->create_account_idx = Auth::id() ?? 0;
            }
        });
        static::updating(function (self $m) {
            $m->update_account_idx = Auth::id();
        });
    }

    // 시스템 기본 공정 여부 ( 표시용. 작업지시·실적에서 "완료만 처리" 판단 기준으로 사용 예정 )
    public function isSystem(): bool {
        return $this->is_system === 'Y';
    }

    // 수량 공정 : 실적 수량을 쌓는 공정 — 검사 · 시스템 공정이 아닌 공정 + 시스템 공정 중 포장
    public function isQtyProcess(): bool {
        if ($this->process_type === self::TYPE_INSPECTION) {
            return false;
        }
        return !$this->isSystem() || $this->system_key === self::SYS_PACK;
    }

    public function isSubcon(): bool {
        return $this->process_type === self::TYPE_SUBCON;
    }

    public function isInspection(): bool {
        return $this->process_type === self::TYPE_INSPECTION;
    }

    // 초 · 중 · 종 검사를 붙일 수 있는 공정 ( 11-18 ) — 생산 · 설비생산 ( 시스템 공정 · 검사 · 외주 제외 )
    //   전에는 검사 공정의 한 종류( inspection_kind IFL )였다 — 이제 검사 공정은 일반 검사뿐이고, 초중종은 생산 공정의 옵션
    public function isIfl(): bool {
        return in_array($this->process_type, ['PRODUCTION', self::TYPE_EQUIPMENT], true) && !$this->isSystem();
    }

    public function isRmOut(): bool {
        return $this->isSystem() && $this->system_key === self::SYS_RM_OUT;
    }

    // 기본 외주처 ( 외주 공정만 · 11-25 )
    public function defaultPartner(): BelongsTo {
        return $this->belongsTo(Partner::class, 'default_partner_idx', 'partner_idx');
    }

    public function equipments(): HasMany {
        return $this->hasMany(ProcessEquipment::class, 'process_idx', 'process_idx')
            ->orderBy('sort_order')->orderBy('process_equipment_idx');
    }
}
