<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Game\Dispatcher;
use App\Game\Room;
use App\Protocol\Packet;
use Hyperf\Contract\OnCloseInterface;
use Hyperf\Contract\OnMessageInterface;
use Hyperf\Contract\OnOpenInterface;
use Hyperf\Engine\WebSocket\Frame;
use Hyperf\Engine\WebSocket\Response;
use Hyperf\WebSocketServer\Constant\Opcode;
use Hyperf\Redis\Redis;
use Hyperf\Di\Annotation\Inject;
/**
 * WebSocket：message 为 JSON，含 route（如 Dou.Land.Create）与 body
 * Dispatcher 按 route 转发到对应 Logic 方法；支持 _broadcast 向房间内其他连接推送
 */
class WebSocketController implements OnMessageInterface, OnOpenInterface, OnCloseInterface
{
    #[Inject]
    private Redis $redis;
    const USER_LOGIN_KEY = "uid:%d";
    /**
     * 收到 WebSocket 消息：解码 JSON → 按 route 派发 → 回包；若有 _broadcast 则向房间内其他 fd 推送
     * @param mixed $server Swoole Server
     * @param mixed $frame WebSocket Frame，含 fd、data
     */
    public function onMessage($server, $frame): void
    {
        $response = (new Response($server))->init($frame);
        if ($frame->opcode == Opcode::PING) {
            $response->push(new Frame(opcode: Opcode::PONG));
            return;
        }

        $payload = $frame->data;
        if ($payload === '' || $payload === null) {
            $response->push(new Frame(payloadData: (new Packet())->encode([
                'code' => 400,
                'message' => 'Empty message',
                'data' => null,
            ])));
            return;
        }

        try {
            $packet = new Packet();
            $message = $packet->decode($payload);
            $dispatcher = new Dispatcher();
            $result = $dispatcher->dispatch($message);

            $broadcast = $result['_broadcast'] ?? null;
            if ($broadcast !== null) {
                unset($result['_broadcast']);
            }

            $response->push(new Frame(payloadData: $packet->encode($result)));

            if ($broadcast !== null && isset($broadcast['payload'])) {
                $fds = isset($broadcast['targetFds']) ? $broadcast['targetFds'] : Room::getFdsInRoom((string) ($broadcast['roomId'] ?? ''));
                $encoded = $packet->encode($broadcast['payload']);
                $currentFd = $frame->fd ?? null;
                foreach ($fds as $targetFd) {
                    if ($currentFd !== null && $targetFd !== $currentFd) {
                        $server->push($targetFd, $encoded);
                    }
                }
            }
        } catch (\JsonException $e) {
            $response->push(new Frame(payloadData: (new Packet())->encode([
                'code' => 400,
                'message' => 'Invalid JSON',
                'data' => null,
            ])));
        } catch (\Throwable $e) {
            $response->push(new Frame(payloadData: (new Packet())->encode([
                'code' => 500,
                'message' => $e->getMessage(),
                'data' => null,
            ])));
        }
    }

    public function onClose($server, int $fd, int $reactorId): void
    {
        $roomId = Room::getRoomIdByFd($fd);
        if ($roomId !== null) {
            $room = Room::get($roomId);
            if ($room !== null) {
                $room->leaveByFd($fd);
            }
        }
    }

    /**
     * 连接建立：推送 Opened 确认
     * GET 参数：$request 为 Swoole\Http\Request
     * @param \Swoole\Server $server
     * @param \Swoole\Http\Request|object $request 握手时的 HTTP 请求，含 GET/query 参数
     */
    public function onOpen($server, $request): void
    {

        $query = $request->get;
        $uid = (int)$query['uid'] ?? 0;
        $loginKey = sprintf(self::USER_LOGIN_KEY, $uid);
        $lastFd = $this->redis->get($loginKey);
        $response = (new Response($server))->init($request);
        if ($lastFd) {
            if ($server->exist($lastFd) && $server->isEstablished($lastFd)) {
                  $this->redis->del($loginKey);
                $response->push(new Frame(payloadData: (new Packet())->encode([
                    'code' => 401,
                    'message' => 'logout',
                ])));
            }
        }

        $this->redis->set($loginKey, $request->fd);
        $response->push(new Frame(payloadData: (new Packet())->encode([
            'code' => 0,
            'message' => 'Opened',
        ])));
    }


}
