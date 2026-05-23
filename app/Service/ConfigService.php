<?php
namespace App\Service;
use App\Dao\ConfigDao;

class ConfigService extends BaseService
{
    public function __construct(ConfigDao $dao) {
        $this->dao = $dao;
    }

    public function getAll()
    {
        $list = $this->dao->getAll(["status"=>1]);
        $config = array();
        if($list && is_array($list)){
            foreach ($list as $value) {
                $config[$value['name']] = $this->parse($value['type'], $value['value']);
            }
        }
        return $config;
    }

    private  function parse($type, $value){
        switch ($type) {
            case 3: //解析数组
                $array = preg_split('/[,;\r\n]+/', trim($value, ",;\r\n"));
                if(strpos($value,':')){
                    $value  = array();
                    foreach ($array as $val) {
                        list($k, $v) = explode(':', $val);
                        $value[$k]   = $v;
                    }
                }else{
                    $value =    $array;
                }
                break;
        }
        return $value;
    }
}
