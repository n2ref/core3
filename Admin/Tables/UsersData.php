<?php
namespace Rowan\Admin\Tables;
use Rowan\Classes\Db\Table;


/**
 *
 */
class UsersData extends Table {


	protected $table = "core_users_data";


    /**
     * Получение данных пользователя
     * @param int $user_id
     * @param string $name
     * @return self|null
     */
    public function getRowByUserName(int $user_id, string $name):? self {

        return $this->newQuery()
            ->where('user_id', $user_id)
            ->where('name', $name)
            ->limit(1)
            ->first();
    }
}