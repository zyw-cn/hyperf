<?php
namespace App\Dao;
use App\Model\Config;

class ConfigDao extends BaseDao
{

    protected function setModel(): string
    {
        return Config::class;
    }

    public function getList(array $where, string $field = '*', int $page = 0, int $limit = 0, mixed $order = [])
    {
        $order = $order ?: [$this->getPk()=>"desc"];
        $offset = ($page - 1) * $limit;
        return $this->search($where)->select($field)->offset($offset)->limit($limit)->orderBy("id","desc")->get()->toArray();
    }
}