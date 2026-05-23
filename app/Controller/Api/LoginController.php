<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AbstractController;
use App\Request\LoginRequest;
use App\Service\Member\LoginService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\AutoController;
use Hyperf\Validation\Annotation\Scene;

#[AutoController]
class LoginController extends AbstractController
{
    #[Inject]
    protected LoginService $loginService;

    #[Scene(scene: 'login')]
    public function login(LoginRequest $request)
    {
        $data = $this->loginService->login(
            $request->input('email'),
            $request->input('password'),
            $this->getClientIp(),
        );

        return app("JSON")->success("登录成功",$data);
    }

    #[Scene(scene: 'register')]
    public function register(LoginRequest $request): array
    {
        $this->loginService->register(
            $request->input('email'),
            $request->input('password'),
            $this->getClientIp(),
        );

        return ['code' => 0, 'msg' => '注册成功', 'data' => []];
    }

    public function refreshToken(): array
    {
        $data = $this->loginService->refreshToken(
            $this->request->input('refresh_token', ''),
        );

        return ['code' => 0, 'msg' => '刷新成功', 'data' => $data];
    }

    protected function getClientIp(): string
    {
        $headers = ['x-real-ip', 'x-forwarded-for'];

        foreach ($headers as $header) {
            $value = $this->request->header($header, '');
            if ($value !== '') {
                return trim(explode(',', $value)[0]);
            }
        }

        return (string) $this->request->server('remote_addr', '');
    }
}
