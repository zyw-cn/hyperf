<?php
namespace App\Cron;

use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Crontab\Annotation\Crontab;
use Hyperf\Di\Annotation\Inject;

class Foo
{
    #[Inject]
    private StdoutLoggerInterface $logger;

    #[Crontab(rule: "*/2 * * * * *", memo: "这是一个示例的定时任务")]
    public function execute()
    {
        $this->logger->info(date('Y-m-d H:i:s', time()));
    }

    #[Crontab(rule: "*/3 * * * * *", memo: "foo")]
    public function foo()
    {
        var_dump('foo');
    }
}
