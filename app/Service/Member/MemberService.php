<?php
namespace App\Service\Member;
use App\Dao\Member\MemberDao;
use App\Service\BaseService;

class MemberService extends BaseService
{
    public function __construct(MemberDao $dao)
    {
        $this->dao = $dao;
    }
}