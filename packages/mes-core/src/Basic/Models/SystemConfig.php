<?php

namespace MesCore\Basic\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * 시스템 환경설정 ( group_key + key 단위 로우 )
 *
 * 복합 PK( system_config_group_key + system_config_key ) 테이블이라
 * "PK 는 단일 컬럼"이라는 Eloquent 기본 가정을 두 곳에서 풀어준다:
 *   1) $incrementing=false / $keyType='string' → 자동증가 정수 id 가정 해제
 *   2) setKeysForSaveQuery() 오버라이드 → save()/updateOrCreate()/delete() 가
 *      두 컬럼을 WHERE 조건으로 쓰도록 교정 ( 이게 없으면 한 컬럼만으로 갱신/삭제됨 )
 */
class SystemConfig extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table = 'system_config';

    // 복합키 : 단일 auto-increment PK 가정 해제
    public $incrementing = false;
    protected $keyType   = 'string';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    protected $fillable = [
        'system_config_group_key',
        'system_config_key',
        'system_config_name',
        'system_config_value',
        'system_config_remark',
        'system_config_etc',
        // 정책 정의 ( 시더가 Core config/system_config.php + 업체 config/system_config.php 로 동기화 )
        'system_config_category',
        'system_config_value_type',
        'system_config_default_value',
        'system_config_allowed_scopes',
        'system_config_merge_strategy',
        'system_config_exempt_value',
        'system_config_exempt_scope',
        'system_config_priority_scope',
        'system_config_depends_on_key',
        'system_config_depends_on_value',
        'system_config_editable_by',
        'system_config_sort',
        'system_config_is_visible',
        'create_account_idx',
        'update_account_idx',
    ];


    // etc 는 UI 메타( type, options 등 )를 담는 JSON → 배열로 자동 변환
    protected $casts = [
        'system_config_etc' => 'array',
    ];

    // 등록자/수정자 자동 채움 ( Auth 없으면 0 = 시스템, 시더 등에서 안전 )
    protected static function booted(): void {
        static::creating(function (self $model) {
            if (empty($model->create_account_idx)) {
                $model->create_account_idx = Auth::id() ?? 0;
            }
        });
        static::updating(function (self $model) {
            $model->update_account_idx = Auth::id();
        });
    }

    /**
     * 복합키 교정 : save()/delete() 가 두 컬럼으로 로우를 특정하도록 한다.
     * 키가 변경된 경우에도 "원래 로우"를 갱신하도록 original 값을 우선 사용.
     */
    protected function setKeysForSaveQuery($query) {
        return $query
            ->where('system_config_group_key', $this->keyValue('system_config_group_key'))
            ->where('system_config_key',       $this->keyValue('system_config_key'));
    }

    private function keyValue(string $column) {
        return $this->original[$column] ?? $this->getAttribute($column);
    }

    /**
     * 단일 설정값 ( 설정값 → 기본값 → $default )
     * 정책( FEATURE · RULE )은 PolicyService 로 읽을 것 — 스코프 · 선행 조건 · 형 변환을 거친다
     */
    public static function get(string $group, string $key, $default = null) {
        $row = static::query()
            ->where('system_config_group_key', $group)
            ->where('system_config_key', $key)
            ->first();

        return $row?->system_config_value ?? $row?->system_config_default_value ?? $default;
    }

    /** 그룹 전체 → [ key => value ] */
    public static function getGroup(string $group): array {
        return static::query()
            ->where('system_config_group_key', $group)
            ->pluck('system_config_value', 'system_config_key') // SQL 빌더가 사용하는 pluck ( query를 실행하기때문에 ->get() 대체 )
            ->toArray();
    }

    /** 전체 설정 → { 그룹: { 키: 값 } } ( 화면이 기대하는 중첩 형태 ) */
    public static function getAll(): array {
        return static::query()
            ->orderBy('system_config_group_key')
            ->get()
            ->groupBy('system_config_group_key') // SQL GROUP_BY 가 아닌 laravel 메서드 groupBy 이므로 참고
            ->map(fn ($rows) => $rows->pluck('system_config_value', 'system_config_key')) // SQL 빌더 pluck 과 별개, 배열 가공 메서드
            ->toArray();
    }

    /**
     * 있으면 수정, 없으면 삽입.
     * @param array $extra remark/etc 등 추가로 넣을 컬럼
     */
    public static function put(string $group, string $key, mixed $value, array $extra = []): self {
        return static::updateOrCreate(
            [
                'system_config_group_key' => $group,
                'system_config_key'       => $key,
            ],
            array_merge(['system_config_value' => (string) $value], $extra)
        );
    }

    // ---- 스코프 ( 편의 ) ----
    public function scopeGroup(Builder $query, string $group): Builder {
        return $query->where('system_config_group_key', $group);
    }
}
