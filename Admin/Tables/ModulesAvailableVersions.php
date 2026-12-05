<?php
namespace Rowan\Admin\Tables;
use Rowan\Classes\Db\Table;


/**
 *
 */
class ModulesAvailableVersions extends Table {

    const UPDATED_AT = null;

    protected $table = 'core_modules_available_versions';


    /**
     * @param array $modules_id
     * @return int
     */
    public function getCountByModulesId(array $modules_id): int {

        return $this->newQuery()
            ->whereIn('module_id', $modules_id)
            ->count();
    }
}
