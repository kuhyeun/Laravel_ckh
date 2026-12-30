<?php

namespace MesCore\Support;

// 금액 반올림 ( 12-30 ) — float 곱셈의 오차 없이 십진수로 계산한다
//   round( 0.285 * 100 ) 은 28.4999… 로 계산돼 28 이 된다 ( PHP 8.4 부터 round 의 보정이 없어짐 ) → 여기서는 29
//   반올림 = 0.5 는 0 에서 멀어지게 ( 음수도 같은 크기 ) · bcmath 사용 ( Dockerfile 에 설치 )
final class Money
{
    // a × b 를 scale 자리에서 반올림 ( 수량 × 단가 = 금액 ) — 문자열 ( decimal 칸에 그대로 저장 )
    public static function mulRound(int|float|string|null $a, int|float|string|null $b, int $scale = 0): string
    {
        return self::roundDec(bcmul(self::dec($a), self::dec($b), 12), $scale);
    }

    // 이미 계산된 값을 scale 자리에서 반올림 ( 나눗셈 · 비율 결과 등 — 소수 9자리 아래 오차는 버리고 반올림 )
    public static function round(int|float|string|null $v, int $scale = 0): string
    {
        return self::roundDec(self::dec($v, 9), $scale);
    }

    // 십진수 문자열 반올림 : 0.5 단위를 더한 뒤( 음수는 뺀 뒤 ) scale 자리에서 자른다 ( bcadd 는 자르기 )
    private static function roundDec(string $v, int $scale): string
    {
        $half = '0.' . str_repeat('0', $scale) . '5';
        return str_starts_with($v, '-') ? bcsub($v, $half, $scale) : bcadd($v, $half, $scale);
    }

    // 숫자 → bcmath 가 받는 문자열 ( 1.0E-7 같은 지수 표기를 피한다 )
    private static function dec(int|float|string|null $v, int $digits = 12): string
    {
        if ($v === null || $v === '') return '0';
        if (is_string($v) && preg_match('/^-?\d+(\.\d+)?$/', trim($v))) return trim($v);
        return sprintf('%.' . $digits . 'F', (float) $v);
    }
}
