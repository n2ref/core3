<?php
namespace Rowan\Admin\Tables;
use Rowan\Classes\Db\RowFile;
use Rowan\Classes\Db\TableFiles;


/**
 *
 */
class UsersFiles extends TableFiles {

	protected $table = "core_users_files";


    /**
     * Получение файлов указанного пользователя
     * @param int         $user_id
     * @param string|null $object_type
     * @param int         $limit
     * @return RowFile|null
     */
	public function getRowsByUser(int $user_id, string $object_type = null, int $limit = 0):? RowFile {

        $query = $this->newQuery()->where('ref_id', $user_id);

        if ($object_type) {
            $query->where('object_type', $object_type);
        }

        if ($limit > 0) {
            $query->limit($limit);
        }

        return $query->first();
	}
}