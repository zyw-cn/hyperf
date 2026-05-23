<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AbstractController;

use App\Service\ArticleService;
use App\Utils\Log;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\AutoController;



use App\Utils\Json;
#[AutoController]
class TestController extends AbstractController
{


    protected $service;
    public function __construct(ArticleService $service)
    {
        $this->service = $service;
    }
    public function index()
    {
           $data = $this->service->getList(["status"=>1],"*",1,10);
           $log = Log::get("app");
           $log->info("fuck");
          return Json::success("ok",$data);
    }
}
