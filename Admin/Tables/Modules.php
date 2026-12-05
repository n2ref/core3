<?php
namespace Rowan\Admin\Tables;
use Rowan\Classes\Db\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;


/**
 * @property int id
 * @property int name
 * @property int vendor
 * @property int title
 * @property int version
 * @property int icon
 * @property int description
 * @property int is_active
 * @property int is_visible
 * @property int is_visible_index
 * @property int install_type
 * @property int seq
 * @property int isset_updates
 * @property int created_at
 * @property int updated_at
 */
class Modules extends Table {

    protected $table = 'core_modules';

    protected $casts = [
        'is_active'        => 'boolean',
        'is_visible'       => 'boolean',
        'is_visible_index' => 'boolean',
        'isset_updates'    => 'boolean',
    ];


    /**
     * Получение модуля по имени
     * @param string $name
     * @return self|null
     */
    public function getRowByName(string $name):? self {

        return $this->fetchRow([ 'name' => $name ]);
    }


    /**
     * @return Collection
     */
    public function getRowsByActive(): Collection {

        $param_name = "active_modules";

        if ($this->hasStaticCache($param_name)) {
            $result = $this->getStaticCache($param_name);

        } else {
            $result = $this->fetchAll(function (Builder $select) {
                $select
                    ->where([
                        'is_active' => true,
                    ])
                    ->orderBy('seq');
            });

            $this->setStaticCache($param_name, $result);
        }

        return $result;
    }


    /**
     * @return int
     */
    public function getCount(): int {

        return $this->newQuery()
            ->count();
    }


    /**
     * @return Collection
     */
    public function getRowsByActiveVisible(): Collection {

        return $this->newQuery()
            ->where('is_active', true)
            ->where('is_visible', true)
            ->orderBy('seq')
            ->get();
    }


    /**
     * Получение текущего максимального порядкового номера у модуля
     * @return int
     */
    public function getMaxSeq(): int {

        $max = $this->newQuery()
            ->max('seq');

        return (int)$max ?: 0;
    }


    /**
     * Проверка повторения названия
     * @param string   $name
     * @param int|null $exclude_id
     * @return bool
     */
    public function isUniqueName(string $name, int|null $exclude_id = null): bool {

        $query = $this->newQuery()
            ->where('name', $name);

        if ($exclude_id) {
            $query->where('id', '!=', $exclude_id);
        }

        return $query->count() === 0;
    }
}