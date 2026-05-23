<?php
declare(strict_types=1);

namespace App\Service;

use App\Protocol\PomeloMessage;
use App\Protocol\PomeloPackage;
use Hyperf\Logger\LoggerFactory;
use Psr\Log\LoggerInterface;

/**
 * Pomelo 协议服务类
 * 
 * 整合 Package 层和 Message 层的处理逻辑
 */
class PomeloService
{
    private LoggerInterface $logger;

    public function __construct(LoggerFactory $loggerFactory)
    {
        $this->logger = $loggerFactory->get('pomelo');
    }

    /**
     * 处理接收到的数据
     * 
     * @param string $data 原始二进制数据
     * @return array{type: int, message: array|null, body: string}|null 解析结果
     */
    public function handleIncomingData(string $data): ?array
    {
        $package = PomeloPackage::decode($data);
        if ($package === null) {
            $this->logger->warning('Failed to decode Pomelo package', ['data_length' => strlen($data)]);
            return null;
        }

        $result = [
            'type' => $package['type'],
            'message' => null,
            'body' => $package['body'],
        ];

        // 如果是数据包，解析 Message 层
        if ($package['type'] === PomeloPackage::TYPE_DATA) {
            $message = PomeloMessage::decode($package['body']);
            if ($message !== null) {
                $result['message'] = $message;
            } else {
                $this->logger->warning('Failed to decode Pomelo message', ['body' => $package['body']]);
            }
        }

        return $result;
    }

    /**
     * 创建握手响应
     * 
     * @param array $sys 系统信息
     * @param array $user 用户信息（可选）
     * @return string 编码后的 Package
     */

    public function createHandshakeResponse(array $data): string
    {
        // 确保包含必要的字段
        if (!isset($data['code'])) {
            $data['code'] = 200;
        }

        if (!isset($data['sys'])) {
            $data['sys'] = [];
        }

        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return PomeloPackage::encode(PomeloPackage::TYPE_HANDSHAKE, $body);
    }

    /**
     * 创建心跳响应
     * 
     * @return string 编码后的 Package
     */
    public function createHeartbeatResponse(): string
    {
        return PomeloPackage::encode(PomeloPackage::TYPE_HEARTBEAT);
    }

    /**
     * 创建数据包响应
     * 
     * @param string $route 路由字符串
     * @param array $body 消息体
     * @param int|null $id 消息ID（可选，用于响应请求）
     * @return string 编码后的 Package
     */
    public function createDataResponse(string $route, array $body = [], ?int $id = null): string
    {
        $message = PomeloMessage::encode($route, $body, $id);
        return PomeloPackage::encode(PomeloPackage::TYPE_DATA, $message);
    }

    /**
     * 创建断开连接通知
     * 
     * @param string $reason 断开原因
     * @return string 编码后的 Package
     */
    public function createKickResponse(string $reason = ''): string
    {
        $body = $reason ? json_encode(['reason' => $reason], JSON_UNESCAPED_UNICODE) : '';
        return PomeloPackage::encode(PomeloPackage::TYPE_KICK, $body);
    }

    /**
     * 解析握手请求
     * 
     * @param string $body 握手包体
     * @return array{sys: array, user: array}|null 解析结果
     */
    public function parseHandshake(string $body): ?array
    {
        try {
            $data = json_decode($body, true);
            if (!is_array($data) || !isset($data['sys'])) {
                return null;
            }

            return [
                'sys' => $data['sys'],
                'user' => $data['user'] ?? [],
            ];
        } catch (\Throwable $e) {
            $this->logger->error('Failed to parse handshake', ['error' => $e->getMessage()]);
            return null;
        }
    }
}
