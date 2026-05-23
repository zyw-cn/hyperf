<?php

declare(strict_types=1);

namespace App\Request;

use Hyperf\Validation\Request\FormRequest;

class LoginRequest extends FormRequest
{
    protected array $scenes = [
        'login'    => ['email', 'password', 'api_version'],
        'register' => ['email', 'password', 'password_confirmation', 'api_version'],
    ];



    /**
     * 将 header 中的字段合并到验证数据中
     */
    public function validationData(): array
    {
        return array_merge($this->all(), [
            'api_version' => $this->header('x-api-version')
        ]);
    }

    public function authorize(): bool
    {
        return true;
    }
    public function rules(): array
    {
        return [
            'email'                 => 'required|email',
            'password'              => 'required|string|min:6',
            'password_confirmation' => 'required|string|same:password',
            'api_version'           => 'required|string|in:v1,v2'
        ];
    }

    public function messages(): array
    {
        return [
            'email.required'                 => '邮箱不能为空',
            'email.email'                    => '邮箱格式不正确',
            'password.required'              => '密码不能为空',
            'password.min'                   => '密码长度不能少于6位',
            'password_confirmation.required' => '确认密码不能为空',
            'password_confirmation.same'     => '两次密码输入不一致',
            'api_version.required'           => '缺少 X-Api-Version 请求头',
            'api_version.in'                 => 'API 版本不支持，当前支持: v1, v2'
        ];
    }
}
