<?php
namespace App\Service;
use App\Dao\ArticleDao;


class ArticleService extends BaseService
{
    public function __construct(ArticleDao $dao)
    {
        $this->dao = $dao;
    }
}