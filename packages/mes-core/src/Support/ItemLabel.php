<?php

namespace MesCore\Support;

use MesCore\Basic\Services\PolicyService;

// 품목 표시 ( 12-16 ) — 품목명 · 품목코드를 한 글자로 보이는 모든 곳이 이 규칙을 쓴다
//   형식 = 시스템 설정 Common.item_label_format ( 품목 표시형식 ) : NAME_CODE 「품명 [품번]」 · CODE_NAME 「품번 [품명]」 · NAME 「품명」 · CODE 「품번」
//   고른 값이 비어 있으면 있는 쪽을 보인다 ( 빈칸이 되지 않게 )
//   화면 쪽 같은 규칙 : resources/js/Utils/format.js itemLabel() · itemMain() / Components/Common/ItemName.vue
//   품번 · 품명이 따로 열인 표 · 출력물 · 라벨은 이 설정과 상관없다
final class ItemLabel {

    const DEFAULT = 'NAME_CODE';
    const FORMATS = ['NAME_CODE', 'CODE_NAME', 'NAME', 'CODE'];

    public static function format(): string {
        try {
            $v = (string) app(PolicyService::class)->get('Common.item_label_format');
        } catch (\Throwable $e) {
            $v = '';   // 설정 정의가 아직 없는 DB ( 시더 전 )
        }
        return in_array($v, self::FORMATS, true) ? $v : self::DEFAULT;
    }

    // 품목 글자 — 품번 · 품명을 준다
    public static function text(?string $code, ?string $name): string {
        [$main, $sub] = self::parts($code, $name);
        return $main . ($sub !== '' ? " [{$sub}]" : '');
    }

    // 품목 글자 — item_code · item_name 이 있는 모델 · 조회 행 · 배열
    public static function of(object|array|null $row): string {
        return $row ? self::text(data_get($row, 'item_code'), data_get($row, 'item_name')) : '';
    }

    // 좁은 곳( 알림 · 막대 ) — 앞에 오는 값 하나만
    public static function main(object|array|null $row): string {
        return $row ? self::parts(data_get($row, 'item_code'), data_get($row, 'item_name'))[0] : '';
    }

    // 조회문 안에서 같은 글자를 만드는 식 ( $alias = 품목 테이블 별칭 — 코드에서 주는 값만 )
    public static function sql(string $alias): string {
        $code = "NULLIF({$alias}.item_code, '')";
        $name = "NULLIF({$alias}.item_name, '')";
        return match (self::format()) {
            'NAME'      => "COALESCE({$name}, {$code}, '')",
            'CODE'      => "COALESCE({$code}, {$name}, '')",
            'CODE_NAME' => "COALESCE(CONCAT({$code}, ' [', {$name}, ']'), {$code}, {$name}, '')",
            default     => "COALESCE(CONCAT({$name}, ' [', {$code}, ']'), {$name}, {$code}, '')",
        };
    }

    // [ 앞 글자, 대괄호 안 글자 ]
    private static function parts(?string $code, ?string $name): array {
        $code   = trim((string) $code);
        $name   = trim((string) $name);
        $format = self::format();
        [$main, $sub] = in_array($format, ['CODE_NAME', 'CODE'], true) ? [$code, $name] : [$name, $code];
        if ($main === '') {
            return [$sub, ''];
        }
        return [$main, in_array($format, ['NAME', 'CODE'], true) ? '' : $sub];
    }
}
