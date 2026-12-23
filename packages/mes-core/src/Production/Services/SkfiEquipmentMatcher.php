<?php

namespace MesCore\Production\Services;

final class SkfiEquipmentMatcher
{
    public static function key(mixed $value): string
    {
        return is_string($value) || is_int($value) ? mb_strtolower(trim((string) $value)) : '';
    }

    // 사용 중인 MES 설비와 SKFI 설비가 PLC 코드로 1:1인 경우만 허용한다.
    // 중복을 판별할 수 있도록 키를 기준으로 묶기 전의 원본 목록을 받는다.
    public static function match(array $equipment, array $machines, ?array $allowedIds = null): array
    {
        $matches = [];
        foreach ($equipment as $index => $row) {
            $key = self::key($row['plc_code'] ?? '');
            if ($key !== '' && ($row['is_use'] ?? 'Y') === 'Y') {
                $matches[$key] = array_key_exists($key, $matches) ? null : $index;
            }
        }

        $counts = array_count_values(array_map(self::key(...), array_column($machines, 'machine_id')));
        $scope = $allowedIds === null ? $counts : array_count_values(array_map(self::key(...), $allowedIds));

        return array_filter($matches, static fn ($index, $key) => $index !== null && ($counts[$key] ?? 0) === 1 && ($scope[$key] ?? 0) === 1, ARRAY_FILTER_USE_BOTH);
    }
}
