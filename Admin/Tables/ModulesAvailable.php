<?php
namespace Rowan\Admin\Tables;
use Rowan\Classes\Db\Table;
use Illuminate\Database\Eloquent\Collection;


/**
 *
 */
class ModulesAvailable extends Table {

    protected $table = 'core_modules_available';


    /**
     * @param string      $name
     * @param string|null $vendor
     * @return Collection
     */
    public function getRowsByNameVendor(string $name, ?string $vendor = null): Collection {

        return $this->newQuery()
            ->where('name', $name)
            ->when($vendor, function ($query) use ($vendor) {
                $query->where('vendor', $vendor);
            })
            ->get();
    }


    /**
     * @return int
     */
    public function getCount(): int {

        return $this->newQuery()->count();
    }
}
