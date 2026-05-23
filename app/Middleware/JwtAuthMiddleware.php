<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Facades\Log;
use Hyperf\Context\Context;
use HyperfExtension\Jwt\Contracts\JwtFactoryInterface;
use HyperfExtension\Jwt\Exceptions\JwtException;
use HyperfExtension\Jwt\Exceptions\TokenBlacklistedException;
use HyperfExtension\Jwt\Exceptions\TokenExpiredException;
use HyperfExtension\Jwt\Jwt;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class JwtAuthMiddleware implements MiddlewareInterface
{
    protected Jwt $jwt;

    public function __construct(JwtFactoryInterface $jwtFactory)
    {
        $this->jwt = $jwtFactory->make();
    }

    /**
     * 业务码约定:
     *  4011 - access_token 过期，前端应自动用 refresh_token 换取新令牌
     *  4012 - refresh_token 过期或无效，前端应跳转登录页
     *  4013 - token 无效（签名错误、格式错误等），前端应跳转登录页
     *  4014 - token 类型错误（如用 refresh_token 访问业务接口）
     *  4015 - token 已登出（已加入黑名单），前端应跳转登录页
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            $this->jwt->parseToken();
            $payload = $this->jwt->getPayload();
        } catch (TokenExpiredException $e) {
            return app('Json')->fail('token 已过期', [], 4011);
        } catch (TokenBlacklistedException $e) {
            return app('Json')->fail('token 已失效，请重新登录', [], 4015);
        } catch (JwtException $e) {
            return app('Json')->fail('token 无效，请重新登录', [], 4013);
        } catch (\Throwable $e) {
            Log::error('JwtAuthMiddleware', ['error' => $e->getMessage()]);
            return app('Json')->fail('身份认证失败', [], 4013);
        }

        if ($payload->get('token_type') !== 'access') {
            return app('Json')->fail('请使用 access_token 访问', [], 4014);
        }

        $memberId = $payload->get('sub');
        Context::set('member_id', (int) $memberId);

        return $handler->handle($request);
    }

}
