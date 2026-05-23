<?php

declare(strict_types=1);

namespace App\Game;

/**
 * 根据 message 中的 route 转发到对应游戏的 Logic 方法
 *
 * route 格式：game.logic.action
 * - game：游戏目录（Dou=斗地主）
 * - logic：Logic 类名（Land=斗地主逻辑 LandlordLogic）
 * - action：方法名（Create → create）
 *
 * ========== 斗地主完整路由列表 ==========
 *
 * 1. Dou.Land.Create  — 创建房间
 *    body: { maxRounds?: int, baseScore?: int }
 *    返回: roomId, maxRounds, baseScore, status
 *
 * 2. Dou.Land.Join  — 加入房间（一人一房校验，满 3 人不可再加）
 *    body: { roomId: string, fd: int, uid?: string, nickname?: string }
 *    返回: 房间信息 + myIndex
 *
 * 3. Dou.Land.StartGame  — 开始游戏（发牌，进入叫地主阶段）
 *    body: { roomId: string, fd?: int }
 *    返回: phase=bid, myCards, bidTurn, baseScore；广播 StartGame
 *
 * 4. Dou.Land.Bid  — 叫地主（0=不叫，1/2/3=叫 1/2/3 分）
 *    body: { roomId: string, fd: int, score: int }
 *    返回: phase、bidHistory、nextBidTurn 或 定地主后 phase=play；广播 Bid
 *
 * 5. Dou.Land.Play  — 出牌（牌面数字 3~17，空数组表示过）
 *    body: { roomId: string, fd: int, cards: int[] }
 *    返回: action=play/pass、currentIndex、handCount、bombCount；有人出完则带 settle；广播 Play
 *
 * 流程：Create → Join×3 → StartGame → Bid×3（定地主）→ Play 轮流出牌 → 有人出完即结算；
 * 局数+1，若 currentRound >= maxRounds 则解散房间。
 */
class Dispatcher
{
    /** game.logic => Logic 类名 */
    private static array $logicMap = [
        'Dou.Land' => \App\Game\Dou\Logic\LandlordLogic::class,
    ];

    /**
     * 根据 message 中的 route 转发到对应 Logic 方法并返回结果
     * @param array{route: string, body: array} $message 解码后的消息，含 route 与 body
     * @return array{code: int, message: string, data: mixed, _broadcast?: array} 若 Logic 返回 _broadcast 则一并带回供 WebSocket 广播
     */
    public function dispatch(array $message): array
    {
        $route = $message['route'] ?? '';
        $body = $message['body'] ?? [];
        $parts = array_filter(explode('.', $route));
        if (count($parts) < 3) {
            return ['code' => 400, 'message' => 'Invalid route, expected game.logic.action', 'data' => null];
        }
        $game = $parts[0] ?? '';
        $logic = $parts[1] ?? '';
        $action = $parts[2] ?? '';
        $key = $game . '.' . $logic;
        $class = self::$logicMap[$key] ?? null;
        if ($class === null) {
            return ['code' => 404, 'message' => 'Unknown route: ' . $route, 'data' => null];
        }
        $method = $this->actionToMethod($action);
        if (!method_exists($class, $method)) {
            return ['code' => 404, 'message' => 'Unknown action: ' . $action, 'data' => null];
        }
        try {
            $logicInstance = new $class();
            $result = $logicInstance->$method($body);
            return is_array($result) && array_key_exists('code', $result) ? $result : [
                'code' => 0,
                'message' => 'ok',
                'data' => $result,
            ];
        } catch (\Throwable $e) {
            return ['code' => 500, 'message' => $e->getMessage(), 'data' => null];
        }
    }

    /**
     * 将路由中的 action 转为方法名：Create → create，StartGame → startGame
     * @param string $action 如 Create、StartGame
     * @return string 如 create、startGame
     */
    private function actionToMethod(string $action): string
    {
        return lcfirst(str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $action))));
    }
}
