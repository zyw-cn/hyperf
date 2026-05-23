<?php

declare(strict_types=1);

namespace App\Game\Logic;

use App\Game\Card\Landlord;
use App\Game\Player;
use App\Game\Room;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Redis\Redis;
use function Hyperf\Config\config;

/**
 * 斗地主 Logic
 *
 * 路由（route）与方法对应：
 * - Dou.Land.Create   → create()   创建房间
 * - Dou.Land.Join     → join()     加入房间
 * - Dou.Land.StartGame → startGame() 发牌、进入叫地主
 * - Dou.Land.Bid      → bid()      叫地主（0/1/2/3 分）
 * - Dou.Land.Play     → play()     出牌比大小，有人出完即结算；局数+1，达上限则解散房间
 */
class LandlordLogic
{
    private const PHASE_BID = 'bid';
    private const PHASE_PLAY = 'play';
    private const PHASE_SETTLED = 'settled';

    #[Inject]
    private Redis $redis;
    /**
     * 构建一副牌：3~15 各 4 张，16 小王 1 张，17 大王 1 张，洗牌后返回
     * @return list<int> 54 张牌面数字
     */
    private static function buildDeck(): array
    {
        $deck = [];
        for ($point = 3; $point <= 15; $point++) {
            for ($i = 0; $i < 4; $i++) {
                $deck[] = $point;
            }
        }
        $deck[] = 16;
        $deck[] = 17;
        shuffle($deck);
        return $deck;
    }

    /**
     * 发牌：3 人各 17 张，剩 3 张底牌
     * @return array{hands: array<int, list<int>>, remain: list<int>} hands 键为座位 0/1/2
     */
    private static function deal(): array
    {
        $deck = self::buildDeck();
        $hands = [
            0 => array_slice($deck, 0, 17),
            1 => array_slice($deck, 17, 17),
            2 => array_slice($deck, 34, 17),
        ];
        $remain = array_slice($deck, 51, 3);
        return ['hands' => $hands, 'remain' => $remain];
    }

    /**
     * 创建房间（路由 Dou.Land.Create）
     * @param array{maxRounds?: int, baseScore?: int} $body
     * @return array{code: int, message: string, data: array{roomId, maxRounds, baseScore, status}}
     */
    public function create(array $body): array
    {
        $maxRounds = (int) ($body['maxRounds'] ?? 10);
        $baseScore = (int) ($body['baseScore'] ?? 1);
        $room = Room::create('Dou', $maxRounds, $baseScore);
        return [
            'code' => 0,
            'message' => 'ok',
            'data' => [
                'roomId' => $room->roomId,
                'maxRounds' => $room->maxRounds,
                'baseScore' => $room->baseScore,
                'status' => $room->status,
            ],
        ];
    }

    /**
     * 加入房间（路由 Dou.Land.Join），一人一房校验，满 3 人不可再加
     * @param array{roomId: string, fd: int, uid?: string, nickname?: string} $body
     * @return array{code: int, message: string, data: array|null}
     */
    public function join(array $body): array
    {
        $roomKey= sprintf(config('constant.room_no'), $body['room_num']);

        $count = (int)$this->redis->scard($roomKey);
        if ($count >=3) {
            return ['code' => 401, 'message' => '房间已经满了', 'data' => null];
        } else {
            $this->redis->sadd($roomKey, );
        }
        $roomId = (string) ($body['roomId'] ?? '');
        $fd = (int) ($body['fd'] ?? 0);
        $uid = (string) ($body['uid'] ?? '');
        $nickname = (string) ($body['nickname'] ?? '玩家' . $fd);
        $memberKey = $uid !== '' ? $uid : 'fd_' . $fd;

        $err = Room::tryJoin($fd, $memberKey, $roomId);
        if ($err !== null) {
            return $err;
        }

        $room = Room::get($roomId);
        if ($room === null) {
            return ['code' => 404, 'message' => '房间不存在', 'data' => null];
        }
        if (count($room->players) >= 3) {
            return ['code' => 400, 'message' => '房间已满', 'data' => null];
        }

        $index = count($room->players);
        $player = new Player($index, $nickname, 'Dou', $fd, $uid);
        $room->registerPlayer($player);

        return [
            'code' => 0,
            'message' => 'ok',
            'data' => array_merge($room->toArray(), ['myIndex' => $index]),
        ];
    }

    /**
     * 开始游戏（路由 Dou.Land.StartGame）：发牌，进入叫地主阶段，广播 StartGame
     * @param array{roomId: string, fd?: int} $body 传 fd 可返回该连接的手牌 myCards
     * @return array{code: int, message: string, data: array, _broadcast?: array}
     */
    public function startGame(array $body): array
    {
        $roomId = (string) ($body['roomId'] ?? '');
        $room = Room::get($roomId);
        if ($room === null) {
            return ['code' => 404, 'message' => '房间不存在', 'data' => null];
        }
        if (count($room->players) < 3) {
            return ['code' => 400, 'message' => '需要 3 人才能开始', 'data' => null];
        }

        foreach ($room->players as $player) {
            $player->resetRoundStatus();
        }

        $deal = self::deal();
        foreach ($room->players as $index => $player) {
            $player->cards = $deal['hands'][$index];
            Landlord::sortCards($player->cards);
        }

        $room->status = Room::STATUS_PLAYING;
        $room->gameData = [
            'phase' => self::PHASE_BID,
            'remain' => $deal['remain'],
            'landlordIndex' => null,
            'currentIndex' => 0,
            'lastPlayCards' => [],
            'lastPlayIndex' => null,
            'bombCount' => 0,
            'callScore' => 0,
            'bidHistory' => [],
        ];

        $myCards = [];
        $fd = (int) ($body['fd'] ?? 0);
        foreach ($room->players as $p) {
            if ($p->fd === $fd) {
                $myCards = $p->cards;
                break;
            }
        }

        return [
            'code' => 0,
            'message' => 'ok',
            'data' => [
                'roomId' => $roomId,
                'phase' => self::PHASE_BID,
                'myCards' => $myCards,
                'bidTurn' => 0,
                'baseScore' => $room->baseScore,
            ],
            '_broadcast' => [
                'roomId' => $roomId,
                'payload' => [
                    'code' => 0,
                    'message' => 'ok',
                    'data' => ['event' => 'Dou.Land.StartGame', 'phase' => self::PHASE_BID, 'bidTurn' => 0],
                ],
            ],
        ];
    }

    /**
     * 叫地主（路由 Dou.Land.Bid）：0=不叫，1/2/3=叫 1/2/3 分；满 3 人后定地主并进入出牌，广播 Bid
     * @param array{roomId: string, fd: int, score: int} $body
     * @return array{code: int, message: string, data: array, _broadcast?: array}
     */
    public function bid(array $body): array
    {
        $roomId = (string) ($body['roomId'] ?? '');
        $fd = (int) ($body['fd'] ?? 0);
        $score = (int) ($body['score'] ?? 0);

        $room = Room::get($roomId);
        if ($room === null) {
            return ['code' => 404, 'message' => '房间不存在', 'data' => null];
        }

        $gd = &$room->gameData;
        if (($gd['phase'] ?? '') !== self::PHASE_BID) {
            return ['code' => 400, 'message' => '当前不是叫地主阶段', 'data' => null];
        }

        $index = null;
        foreach ($room->players as $i => $p) {
            if ($p->fd === $fd) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            return ['code' => 403, 'message' => '你不在本局', 'data' => null];
        }
        if (($gd['bidTurn'] ?? 0) !== $index) {
            return ['code' => 400, 'message' => '未轮到你叫地主', 'data' => null];
        }
        if ($score < 0 || $score > 3) {
            return ['code' => 400, 'message' => '叫分只能 0/1/2/3', 'data' => null];
        }

        $gd['bidHistory'][] = ['index' => $index, 'score' => $score];
        $gd['bidTurn'] = ($index + 1) % 3;

        if (count($gd['bidHistory']) < 3) {
            $data = [
                'phase' => self::PHASE_BID,
                'bidHistory' => $gd['bidHistory'],
                'nextBidTurn' => $gd['bidTurn'],
                'lastBid' => ['index' => $index, 'score' => $score],
            ];
            return [
                'code' => 0,
                'message' => 'ok',
                'data' => $data,
                '_broadcast' => [
                    'roomId' => $roomId,
                    'payload' => ['code' => 0, 'message' => 'ok', 'data' => array_merge($data, ['event' => 'Dou.Land.Bid'])],
                ],
            ];
        }

        $landlordIndex = $this->decideLandlord($gd['bidHistory']);
        if ($landlordIndex === null) {
            $gd['phase'] = self::PHASE_SETTLED;
            $data = ['redraw' => true, 'phase' => self::PHASE_SETTLED];
            return [
                'code' => 0,
                'message' => '无人叫地主，重新发牌',
                'data' => $data,
                '_broadcast' => [
                    'roomId' => $roomId,
                    'payload' => ['code' => 0, 'message' => 'ok', 'data' => array_merge($data, ['event' => 'Dou.Land.Bid'])],
                ],
            ];
        }

        $landlord = $room->players[$landlordIndex];
        $landlord->isMaster = true;
        $landlord->callScore = $gd['bidHistory'][$landlordIndex]['score'] ?? 1;
        foreach ($gd['remain'] as $c) {
            $landlord->cards[] = $c;
        }
        Landlord::sortCards($landlord->cards);
        $gd['callScore'] = $landlord->callScore;
        $gd['landlordIndex'] = $landlordIndex;
        $gd['phase'] = self::PHASE_PLAY;
        $gd['currentIndex'] = $landlordIndex;
        $gd['lastPlayCards'] = [];
        $gd['lastPlayIndex'] = null;
        $gd['remain'] = [];

        $data = [
            'phase' => self::PHASE_PLAY,
            'landlordIndex' => $landlordIndex,
            'callScore' => $gd['callScore'],
            'currentIndex' => $landlordIndex,
            'event' => 'Dou.Land.Bid',
        ];
        $myCards = $room->players[$index]->cards ?? [];
        return [
            'code' => 0,
            'message' => 'ok',
            'data' => array_merge($data, ['myCards' => $myCards]),
            '_broadcast' => [
                'roomId' => $roomId,
                'payload' => ['code' => 0, 'message' => 'ok', 'data' => $data],
            ],
        ];
    }

    /**
     * 出牌（路由 Dou.Land.Play）：cards 为空表示过（仅当上家出过牌时可过）；炸弹/王炸会翻倍并推送 isBomb、multiplier
     * @param array{roomId: string, fd: int, cards: array<int>} $body 牌面数字 3~17
     * @return array{code: int, message: string, data: array, _broadcast?: array} 有人出完则 data 含 settle，达局数上限则解散房间
     */
    public function play(array $body): array
    {
        $roomId = (string) ($body['roomId'] ?? '');
        $fd = (int) ($body['fd'] ?? 0);
        $cards = $body['cards'] ?? [];
        if (!is_array($cards)) {
            $cards = [];
        }
        $cards = array_values(array_map('intval', $cards));

        $room = Room::get($roomId);
        if ($room === null) {
            return ['code' => 404, 'message' => '房间不存在', 'data' => null];
        }

        $gd = &$room->gameData;
        if (($gd['phase'] ?? '') !== self::PHASE_PLAY) {
            return ['code' => 400, 'message' => '当前不是出牌阶段', 'data' => null];
        }

        $currentIndex = (int) ($gd['currentIndex'] ?? 0);
        $player = null;
        $myIndex = null;
        foreach ($room->players as $i => $p) {
            if ($p->fd === $fd) {
                $player = $p;
                $myIndex = $i;
                break;
            }
        }
        if ($player === null || $myIndex !== $currentIndex) {
            return ['code' => 400, 'message' => '未轮到你出牌', 'data' => null];
        }

        $lastPlayCards = $gd['lastPlayCards'] ?? [];
        $lastPlayIndex = $gd['lastPlayIndex'] ?? null;

        if (count($cards) === 0) {
            if ($lastPlayIndex === null) {
                return ['code' => 400, 'message' => '首家不能过', 'data' => null];
            }
            $nextIndex = ($currentIndex + 1) % 3;
            $gd['currentIndex'] = $nextIndex;
            if ($nextIndex === $lastPlayIndex) {
                $gd['lastPlayCards'] = [];
                $gd['lastPlayIndex'] = null;
            }
            $nextFd = $room->players[$nextIndex]->fd ?? null;
            return [
                'code' => 0,
                'message' => 'ok',
                'data' => [
                    'action' => 'pass',
                    'currentIndex' => $nextIndex,
                    'currentFd' => $nextFd,
                    'lastPlayCards' => $gd['lastPlayCards'],
                ],
                '_broadcast' => [
                    'roomId' => $roomId,
                    'payload' => [
                        'code' => 0,
                        'message' => 'ok',
                        'data' => [
                            'event' => 'Dou.Land.Play',
                            'action' => 'pass',
                            'passIndex' => $myIndex,
                            'currentIndex' => $nextIndex,
                        ],
                    ],
                ],
            ];
        }

        foreach ($cards as $c) {
            if (!in_array($c, $player->cards, true)) {
                return ['code' => 400, 'message' => '手牌中没有这些牌', 'data' => null];
            }
        }
        [$type] = Landlord::analyzeCards($cards);
        if ($type === Landlord::CARD_TYPE_INVALID) {
            return ['code' => 400, 'message' => '牌型不合法', 'data' => null];
        }
        if (count($lastPlayCards) > 0 && !Landlord::isBigger($cards, $lastPlayCards)) {
            return ['code' => 400, 'message' => '管不上上家的牌', 'data' => null];
        }

        $player->removeCards($cards);
        $isBomb = $type === Landlord::CARD_TYPE_BOMB || $type === Landlord::CARD_TYPE_ROCKET;
        if ($isBomb) {
            $gd['bombCount'] = ($gd['bombCount'] ?? 0) + 1;
        }
        $gd['lastPlayCards'] = $cards;
        $gd['lastPlayIndex'] = $myIndex;
        $nextIndex = ($currentIndex + 1) % 3;
        $gd['currentIndex'] = $nextIndex;

        $bombCount = $gd['bombCount'] ?? 0;
        $multiplier = 2 ** $bombCount;

        $result = [
            'code' => 0,
            'message' => 'ok',
            'data' => [
                'action' => 'play',
                'playIndex' => $myIndex,
                'cards' => $cards,
                'handCount' => count($player->cards),
                'currentIndex' => $nextIndex,
                'bombCount' => $bombCount,
                'isBomb' => $isBomb,
                'multiplier' => $multiplier,
            ],
        ];

        if ($player->isWin()) {
            $settle = $this->settle($room, $myIndex);
            $gd['phase'] = self::PHASE_SETTLED;
            $dissolved = false;
            $targetFds = null;
            if ($room->currentRound >= $room->maxRounds) {
                $targetFds = Room::getFdsInRoom($roomId);
                Room::remove($roomId);
                $dissolved = true;
                $settle['dissolved'] = true;
                $settle['message'] = '房间已达到局数上限，已解散';
            }
            $result['data']['settle'] = $settle;
            $broadcastPayload = [
                'roomId' => $roomId,
                'payload' => [
                    'code' => 0,
                    'message' => 'ok',
                    'data' => [
                        'event' => 'Dou.Land.Play',
                        'action' => 'play',
                        'playIndex' => $myIndex,
                        'cards' => $cards,
                        'winnerIndex' => $myIndex,
                        'settle' => $settle,
                        'dissolved' => $dissolved,
                        'isBomb' => $isBomb,
                        'bombCount' => $bombCount,
                        'multiplier' => $multiplier,
                    ],
                ],
            ];
            if ($targetFds !== null) {
                $broadcastPayload['targetFds'] = $targetFds;
            }
            $result['_broadcast'] = $broadcastPayload;
        } else {
            $broadcastData = [
                'event' => 'Dou.Land.Play',
                'action' => 'play',
                'playIndex' => $myIndex,
                'cards' => $cards,
                'handCount' => count($player->cards),
                'currentIndex' => $nextIndex,
                'bombCount' => $bombCount,
                'isBomb' => $isBomb,
                'multiplier' => $multiplier,
            ];
            $result['_broadcast'] = [
                'roomId' => $roomId,
                'payload' => [
                    'code' => 0,
                    'message' => 'ok',
                    'data' => $broadcastData,
                ],
            ];
        }

        return $result;
    }

    /**
     * 结算：判断输赢，底分 × 叫分 × 2^炸弹数；地主赢/农民赢分别计分，winner 胜局+1，房间局数+1
     * @param Room $room 当前房间
     * @param int $winnerIndex 获胜者座位索引 0/1/2
     * @return array{winnerIndex, landlordIndex, landlordWin, baseScore, callScore, bombCount, multiplier, scoreUnit, scores}
     */
    private function settle(Room $room, int $winnerIndex): array
    {
        $gd = $room->gameData;
        $landlordIndex = (int) ($gd['landlordIndex'] ?? 0);
        $callScore = (int) ($gd['callScore'] ?? 1);
        $bombCount = (int) ($gd['bombCount'] ?? 0);
        $multiplier = 2 ** $bombCount;
        $scoreUnit = $room->baseScore * $callScore * $multiplier;

        $scores = [0 => 0, 1 => 0, 2 => 0];
        if ($winnerIndex === $landlordIndex) {
            $scores[$landlordIndex] = $scoreUnit * 2;
            $scores[($landlordIndex + 1) % 3] = -$scoreUnit;
            $scores[($landlordIndex + 2) % 3] = -$scoreUnit;
        } else {
            $scores[$landlordIndex] = -$scoreUnit * 2;
            $scores[($landlordIndex + 1) % 3] = $scoreUnit;
            $scores[($landlordIndex + 2) % 3] = $scoreUnit;
        }

        $winner = $room->players[$winnerIndex] ?? null;
        if ($winner !== null) {
            $winner->addWinCount();
        }

        $room->currentRound++;

        return [
            'winnerIndex' => $winnerIndex,
            'landlordIndex' => $landlordIndex,
            'landlordWin' => $winnerIndex === $landlordIndex,
            'baseScore' => $room->baseScore,
            'callScore' => $callScore,
            'bombCount' => $bombCount,
            'multiplier' => $multiplier,
            'scoreUnit' => $scoreUnit,
            'scores' => $scores,
        ];
    }

    /**
     * 根据叫分历史决定地主：叫分最高者；同分取先叫到该分的座位
     * @param array<int, array{index: int, score: int}> $bidHistory 按出牌顺序的叫分记录
     * @return int|null 地主座位索引，无人叫则 null
     */
    private function decideLandlord(array $bidHistory): ?int
    {
        $maxScore = 0;
        $firstIndex = null;
        foreach ($bidHistory as $b) {
            $s = (int) ($b['score'] ?? 0);
            if ($s > $maxScore) {
                $maxScore = $s;
                $firstIndex = (int) ($b['index'] ?? 0);
            }
        }
        return $maxScore > 0 ? $firstIndex : null;
    }
}
