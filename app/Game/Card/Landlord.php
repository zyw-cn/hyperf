<?php

declare(strict_types=1);

namespace App\Game\Card;

/**
 * 斗地主扑克牌型识别与比较
 * 牌面编码：3~15 为 3到2（3,4,5...K,A,2），16=小王，17=大王
 */
class Landlord
{
    /** 牌型常量 */
    public const CARD_TYPE_SINGLE = '单张';
    public const CARD_TYPE_PAIR = '对子';
    public const CARD_TYPE_TRIPLE = '三张';
    public const CARD_TYPE_TRIPLE_ONE = '三带一';
    public const CARD_TYPE_STRAIGHT = '顺子';
    public const CARD_TYPE_SEQUENCE_PAIR = '连对';
    public const CARD_TYPE_PLANE = '飞机';
    public const CARD_TYPE_BOMB = '炸弹';
    public const CARD_TYPE_ROCKET = '王炸';
    public const CARD_TYPE_INVALID = '无效牌型';

    /** 牌面点数权重（用于比大小与排序），3最小、2=15、小王16、大王17 */
    private static array $weightMap = [
        3 => 3, 4 => 4, 5 => 5, 6 => 6, 7 => 7, 8 => 8, 9 => 9, 10 => 10,
        11 => 11, 12 => 12, 13 => 13, 14 => 14, 15 => 15, 16 => 16, 17 => 17,
    ];

    /** 牌面数字转可读字符串（用于日志/调试） */
    private static array $labelMap = [
        3 => '3', 4 => '4', 5 => '5', 6 => '6', 7 => '7', 8 => '8', 9 => '9',
        10 => '10', 11 => 'J', 12 => 'Q', 13 => 'K', 14 => 'A', 15 => '2',
        16 => '小王', 17 => '大王',
    ];

    /**
     * 按权重升序排序手牌（原地修改），3 最小、2=15、小王 16、大王 17
     * @param array<int, int> $cards 牌面数字数组，如 [3,15,16]
     * @return void
     */
    public static function sortCards(array &$cards): void
    {
        usort($cards, fn(int $a, int $b): int => self::$weightMap[$a] <=> self::$weightMap[$b]);
    }

    /**
     * 统计每张牌的点数及出现次数（不修改入参）
     * @param array<int, int> $cards 牌面数字数组
     * @return array<int, int> 点数 => 出现次数，如 [3=>2, 15=>1]
     */
    public static function countCardNumbers(array $cards): array
    {
        $copy = $cards;
        self::sortCards($copy);
        $count = [];
        foreach ($copy as $card) {
            $count[$card] = ($count[$card] ?? 0) + 1;
        }
        return $count;
    }

    /**
     * 分析牌型
     * @param array<int, int> $cards 牌面数字数组
     * @return array{0: string, 1: int, 2: int} [牌型名称, 主牌权重(比大小时用), 牌张数]
     */
    public static function analyzeCards(array $cards): array
    {
        if ($cards === []) {
            return [self::CARD_TYPE_INVALID, 0, 0];
        }

        $countMap = self::countCardNumbers($cards);
        $values = array_keys($countMap);   // 出现的点数列表
        $counts = array_values($countMap); // 各点数的张数
        $len = count($cards);

        // 王炸：仅 16+17 两张
        if ($len === 2 && $values === [16, 17]) {
            return [self::CARD_TYPE_ROCKET, 17, 2];
        }

        // 炸弹：四张相同
        if ($len === 4 && count($countMap) === 1 && $counts[0] === 4) {
            return [self::CARD_TYPE_BOMB, $values[0], 4];
        }

        // 单张
        if ($len === 1) {
            return [self::CARD_TYPE_SINGLE, $values[0], 1];
        }

        // 对子：两张相同
        if ($len === 2 && count($countMap) === 1 && $counts[0] === 2) {
            return [self::CARD_TYPE_PAIR, $values[0], 2];
        }

        // 三张：三张相同
        if ($len === 3 && count($countMap) === 1 && $counts[0] === 3) {
            return [self::CARD_TYPE_TRIPLE, $values[0], 3];
        }

        // 三带一：一个三张 + 一张单（共 4 张，两种点数）
        if ($len === 4 && count($countMap) === 2 && in_array(3, $counts, true)) {
            $base = array_search(3, $countMap, true); // 三张的那张点数
            return [self::CARD_TYPE_TRIPLE_ONE, (int) $base, 4];
        }

        // 顺子：5 张起，连续点数且不含 2/王（max<=15）
        if ($len >= 5 && count($countMap) === $len) {
            $min = min($values);
            $max = max($values);
            if ($max - $min + 1 === $len && $max <= 15) {
                return [self::CARD_TYPE_STRAIGHT, $max, $len];
            }
        }

        // 连对：3 对起，连续点数且不含 2/王
        if ($len >= 6 && $len % 2 === 0) {
            $allPair = true;
            foreach ($counts as $c) {
                if ($c !== 2) {
                    $allPair = false;
                    break;
                }
            }
            if ($allPair) {
                $min = min($values);
                $max = max($values);
                $pairCount = $len / 2;
                if ($max - $min + 1 === $pairCount && $max <= 15) {
                    return [self::CARD_TYPE_SEQUENCE_PAIR, $max, $len];
                }
            }
        }

        // 飞机：至少两套连续的三张（如 333444）
        if (count($countMap) >= 2 && max($counts) === 3) {
            $tripleValues = [];
            foreach ($countMap as $point => $cnt) {
                if ($cnt === 3) {
                    $tripleValues[] = $point;
                }
            }
            sort($tripleValues);
            $tripleLen = count($tripleValues);
            if ($tripleLen >= 2 && max($tripleValues) - min($tripleValues) + 1 === $tripleLen) {
                return [self::CARD_TYPE_PLANE, max($tripleValues), $len];
            }
        }

        return [self::CARD_TYPE_INVALID, 0, $len];
    }

    /**
     * 判断当前出的牌是否大于上一手（能管上）：王炸最大，炸弹压非炸弹，同类型同长度比主牌权重
     * @param array<int, int> $current 当前出的牌
     * @param array<int, int> $last 上一手牌，空表示首家出牌
     * @return bool 能否管上
     */
    public static function isBigger(array $current, array $last): bool
    {
        if ($last === []) {
            return true; // 首家出牌，任意合法牌型都算“大”
        }

        [$curType, $curWeight, $curLen] = self::analyzeCards($current);
        [$lastType, $lastWeight, $lastLen] = self::analyzeCards($last);

        if ($curType === self::CARD_TYPE_INVALID) {
            return false;
        }
        if ($lastType === self::CARD_TYPE_INVALID) {
            return true;
        }

        // 王炸最大
        if ($curType === self::CARD_TYPE_ROCKET) {
            return true;
        }
        if ($lastType === self::CARD_TYPE_ROCKET) {
            return false;
        }

        // 炸弹可压非炸弹
        if ($curType === self::CARD_TYPE_BOMB && $lastType !== self::CARD_TYPE_BOMB) {
            return true;
        }
        if ($lastType === self::CARD_TYPE_BOMB && $curType !== self::CARD_TYPE_BOMB) {
            return false;
        }

        // 同类型、同长度才比主牌权重
        if ($curType === $lastType && $curLen === $lastLen) {
            return $curWeight > $lastWeight;
        }

        return false;
    }

    /**
     * 将牌面数字数组格式化为可读字符串（调试/日志用）
     * @param array<int, int> $cards 牌面数字，如 [3,11,15]
     * @return string 如 "3 J 2"
     */
    public static function formatCards(array $cards): string
    {
        $str = [];
        foreach ($cards as $c) {
            $str[] = self::$labelMap[$c] ?? (string) $c;
        }
        return implode(' ', $str);
    }
}
