<?php

declare(strict_types=1);

namespace App\Game;

/**
 * 玩家：座位、手牌、是否地主、叫分、胜局数等；与房间绑定（通过 Room 的 players）
 */
class Player
{
    public int $index = 0;
    public bool $isMaster = false;
    /** @var array<int> 手牌（牌面数字 3~17） */
    public array $cards = [];
    public int $callScore = 0;
    public int $winCount = 0;
    public string $game = 'Dou';
    public string $nickname = '';
    /** WebSocket 连接 fd */
    public ?int $fd = null;
    /** 用户唯一标识（一人一房用） */
    public string $uid = '';

    /**
     * @param int $index 座位索引 0/1/2
     * @param string $nickname 昵称
     * @param string $game 游戏名，如 Dou
     * @param int|null $fd WebSocket 连接 fd
     * @param string $uid 用户唯一标识（一人一房用），空则用 fd_xxx
     */
    public function __construct(int $index, string $nickname, string $game = 'Dou', ?int $fd = null, string $uid = '')
    {
        $this->index = $index;
        $this->nickname = $nickname;
        $this->game = $game;
        $this->fd = $fd;
        $this->uid = $uid !== '' ? $uid : ($fd !== null ? 'fd_' . $fd : '');
    }

    /**
     * 是否已出完手牌（本局获胜）
     * @return bool
     */
    public function isWin(): bool
    {
        return empty($this->cards);
    }

    /**
     * 从手牌中移除已出的牌
     * @param array<int> $playedCards 牌面数字数组
     */
    public function removeCards(array $playedCards): void
    {
        foreach ($playedCards as $card) {
            $index = array_search($card, $this->cards);
            if ($index !== false) array_splice($this->cards, $index, 1);
        }

    }

    /**
     * 玩家胜局数 +1（结算时调用）
     */
    public function addWinCount(): void
    {
        $this->winCount++;
    }

    /**
     * 重置玩家单局状态（重新开局时调用）：地主、手牌、叫分清空
     */
    public function resetRoundStatus(): void
    {
        $this->isMaster = false;
        $this->cards = [];
        $this->callScore = 0;
    }
}