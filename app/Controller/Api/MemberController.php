<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AbstractController;
use App\Middleware\JwtAuthMiddleware;
use App\Service\Member\MemberService;
use App\Service\Sys\ConfigService;
use App\Service\Sys\QueueService;
use Hyperf\Context\Context;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\AutoController;
use Hyperf\HttpServer\Annotation\Middleware;
use Psr\Http\Message\ResponseInterface;

use function Hyperf\Support\env;

#[AutoController]
#[Middleware(JwtAuthMiddleware::class)]
class MemberController extends AbstractController
{
    #[Inject]
    protected MemberService $memberService;

    #[Inject]
    protected ConfigService $configService;
    #[Inject]
    protected QueueService $queueService;
    public function index(): ResponseInterface
    {
        $memberId = Context::get('member_id');
        $member = $this->memberService->get($memberId, ['id', 'email', 'avatar', 'points', 'level', 'invite_code']);

        if (!$member) {
            return app('Json')->fail('用户不存在');
        }

        $data = $member->toArray();
        $data['company_name'] = $this->configService->getDictByKey('COMPANY_NAME');

        $this->queueService->push($data);
        return app('Json')->success('success', $data);
    }

    public function logout(): ResponseInterface
    {
        try {
            $jwt = $this->container->get(\HyperfExtension\Jwt\Contracts\JwtFactoryInterface::class)->make();
            $jwt->parseToken()->invalidate();
        } catch (\Throwable $e) {
            // Token 已失效或解析失败，视为已登出
        }

        return app('Json')->success('登出成功');
    }
}