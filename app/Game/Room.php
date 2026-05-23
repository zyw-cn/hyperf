<?php

declare(strict_types=1);

namespace App\Game;

/**
 * 房间：管理房间状态、玩家列表、当前局游戏数据
 * route 中的 game 对应游戏目录（如 Dou），Logic 对应本房间承载的游戏逻辑
 */
class Room
{
    public const STATUS_WAITING = 'waiting';
    public const STATUS_PLAYING = 'playing';
    public const STATUS_DISSOLVED = 'dissolved';

    /** @var array<string, Room> roomId => Room（全局房间存储） */
    private static array $rooms = [];

    /** @var array<int, string> fd => roomId（断线时清理） */
    private static array $fdToRoom = [];

    /** @var array<string, string> 成员标识 => roomId（一人一房） */
    private static array $memberToRoom = [];

    public function __construct(
        public string $roomId,
        public string $gameName,
        public int $maxRounds = 10,
        public int $currentRound = 0,
        public string $status = self::STATUS_WAITING,
        /** @var array<int, Player> 座位索引 => Player（0,1,2） */
        public array $players = [],
        public int $baseScore = 1,
        /** 当前局：phase, landlordIndex, currentIndex, lastPlayCards, bombCount, callScore 等 */
        public array $gameData = [],
    ) {
    }

    /**
     * 创建房间并写入全局存储
     * @param string $gameName 游戏名，如 Dou
     * @param int $maxRounds 最大局数，达上限后解散
     * @param int $baseScore 底分
     * @return self 新房间实例
     */
    public static function create(string $gameName, int $maxRounds = 10, int $baseScore = 1): self
    {
        $roomId = 'R' . substr(uniqid('', true), -8) . mt_rand(100, 999);
        $room = new self($roomId, $gameName, $maxRounds, 0, self::STATUS_WAITING, [], $baseScore, []);
        self::$rooms[$roomId] = $room;
        return $room;
    }

    /**
     * 根据房间 ID 获取房间
     * @param string $roomId 房间 ID
     * @return self|null 房间实例，不存在则 null
     */
    public static function get(string $roomId): ?self
    {
        return self::$rooms[$roomId] ?? null;
    }

    /**
     * 移除房间并清理 fd/成员与房间的绑定（解散房间）
     * @param string $roomId 房间 ID
     */
    public static function remove(string $roomId): void
    {
        $room = self::$rooms[$roomId] ?? null;
        if ($room !== null) {
            foreach ($room->players as $player) {
                if ($player->fd !== null) {
                    unset(self::$fdToRoom[$player->fd]);
                }
                $key = $player->uid !== '' ? $player->uid : 'fd_' . $player->fd;
                unset(self::$memberToRoom[$key]);
            }
            unset(self::$rooms[$roomId]);
        }
    }

    /**
     * 获取房间内所有连接 fd（用于广播）
     * @param string $roomId 房间 ID
     * @return list<int> fd 列表
     */
    public static function getFdsInRoom(string $roomId): array
    {
        $room = self::$rooms[$roomId] ?? null;
        if ($room === null) {
            return [];
        }
        $fds = [];
        foreach ($room->players as $player) {
            if ($player->fd !== null) {
                $fds[] = $player->fd;
            }
        }
        return $fds;
    }

    /**
     * 根据连接 fd 获取所在房间 ID（断线时清理用）
     * @param int $fd WebSocket 连接 fd
     * @return string|null 房间 ID，未在任何房间则 null
     */
    public static function getRoomIdByFd(int $fd): ?string
    {
        return self::$fdToRoom[$fd] ?? null;
    }

    /**
     * 根据成员标识获取当前所在房间（一人一房校验用）
     * @param string $memberKey uid 或 fd_xxx
     * @return self|null 房间实例，未在任何房间则 null
     */
    public static function getRoomByMember(string $memberKey): ?self
    {
        $roomId = self::$memberToRoom[$memberKey] ?? null;
        return $roomId !== null ? (self::$rooms[$roomId] ?? null) : null;
    }

    /**
     * 尝试加入：一人一房校验，若已在其他房间则返回错误数组
     * @param int $fd 连接 fd
     * @param string $memberKey uid 或 fd_xxx
     * @param string $roomId 要加入的房间 ID
     * @return array{code, message, data}|null null 表示可加入，否则为错误响应
     */
    public static function tryJoin(int $fd, string $memberKey, string $roomId): ?array
    {
        $room = self::get($roomId);
        if ($room === null) {
            return ['code' => 404, 'message' => '房间不存在', 'data' => null];
        }
        $existing = self::getRoomByMember($memberKey);
        if ($existing !== null && $existing->roomId !== $roomId) {
            return [
                'code' => 400,
                'message' => '你已在其他房间中，请先离开',
                'data' => ['currentRoomId' => $existing->roomId],
            ];
        }
        return null;
    }

    /**
     * 登记玩家进入本房间（写入 fd/成员与房间的绑定）
     * @param Player $player 玩家实例
     */
    public function registerPlayer(Player $player): void
    {
        if ($player->fd !== null) {
            self::$fdToRoom[$player->fd] = $this->roomId;
        }
        $key = $player->uid !== '' ? $player->uid : 'fd_' . $player->fd;
        self::$memberToRoom[$key] = $this->roomId;
        $this->players[$player->index] = $player;
    }

    /**
     * 根据 fd 从本房间移除该玩家并清理 fd/成员绑定（主动离开或断线时调用）
     * @param int $fd 连接 fd
     * @return bool 是否找到并移除
     */
    public function leaveByFd(int $fd): bool
    {
        unset(self::$fdToRoom[$fd]);
        foreach ($this->players as $i => $player) {
            if ($player->fd === $fd) {
                $key = $player->uid !== '' ? $player->uid : 'fd_' . $fd;
                unset(self::$memberToRoom[$key]);
                unset($this->players[$i]);
                $this->players = array_values($this->players);
                foreach ($this->players as $newIndex => $p) {
                    $p->index = $newIndex;
                }
                return true;
            }
        }
        return false;
    }

    /**
     * 转为数组（不含玩家手牌，仅含 cardsCount 等摘要），用于返回前端
     * @return array{roomId, gameName, maxRounds, currentRound, status, players, baseScore, gameData}
     */
    public function toArray(): array
    {
        $playersData = [];
        foreach ($this->players as $i => $p) {
            $playersData[$i] = [
                'index' => $p->index,
                'nickname' => $p->nickname,
                'isMaster' => $p->isMaster,
                'callScore' => $p->callScore,
                'winCount' => $p->winCount,
                'cardsCount' => count($p->cards),
            ];
        }
        return [
            'roomId' => $this->roomId,
            'gameName' => $this->gameName,
            'maxRounds' => $this->maxRounds,
            'currentRound' => $this->currentRound,
            'status' => $this->status,
            'players' => $playersData,
            'baseScore' => $this->baseScore,
            'gameData' => $this->gameData,
        ];
    }
}
