<?php

use Hyperf\Context\ApplicationContext;

if (!function_exists('app')) {
    function app(string $service)
    {
        static $aliases = [
            "Json"=>\App\Utils\Json::class,
            'Request'       => \Hyperf\HttpServer\Contract\RequestInterface::class,
            'Response'      => \Hyperf\HttpServer\Contract\ResponseInterface::class,
            'Cache'         => \Hyperf\Cache\CacheManager::class,
            'Redis'         => \Hyperf\Redis\Redis::class,
            'Logger'        => \Hyperf\Logger\LoggerFactory::class,
            'Event'         => \Psr\EventDispatcher\EventDispatcherInterface::class,
            'Config'        => \Hyperf\Contract\ConfigInterface::class,
            'DB'            => \Hyperf\DbConnection\Db::class,
            'Snowflake'     => \Hyperf\Snowflake\IdGeneratorInterface::class,
            'AsyncQueue'    => \Hyperf\AsyncQueue\Driver\DriverFactory::class,
            'Guzzle'        => \Hyperf\Guzzle\ClientFactory::class,
            'Elasticsearch' => \Hyperf\Elasticsearch\ClientBuilderFactory::class,
        ];

        $service = $aliases[$service] ?? $service;

        $container = ApplicationContext::getContainer();
        if (!$container->has($service)) {
            throw new \InvalidArgumentException("Service not found: {$service}");
        }
        return $container->get($service);
    }
}