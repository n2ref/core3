<?php
namespace Rowan\Admin\Tables;
use Rowan\Classes\Db\Dialect;
use Rowan\Classes\Db\Table;


/**
 *
 */
class Settings extends Table {

	protected $table = 'core_settings';

    protected $casts = [
        'is_active' => 'boolean',
        'is_hidden' => 'boolean',
    ];

    private static mixed $row_old = null;


    /**
     * @param string      $code
     * @param string|null $module
     * @return self|null
     */
    public function getRowByCodeModule(string $code, ?string $module):? self {

        return $this->newQuery()
            ->where('code', $code)
            ->when($module, function ($query) use ($module) {
                $query->where('module', $module);
            })
            ->limit(1)
            ->first();
    }


    /**
     * Проверка повторения кода
     * @param string      $code
     * @param string|null $module
     * @param int|null    $exception_id
     * @return bool
     */
    public function isUniqueCode(string $code, string $module = null, int $exception_id = null): bool {

        $query = $this->newQuery()
            ->where('code', $code);

        if ($module) {
            $query->where('module', $module);
        }

        if ($exception_id) {
            $query->where('id', '!=', $exception_id);
        }

        return $query->count() == 0;
    }


    /**
     * @return void
     */
    protected static function booted(): void {

        static::updating(function (Settings $row) {

            self::$row_old = $row->getOriginal();

            $is_active_old = is_array(self::$row_old) && array_key_exists('is_active', self::$row_old)
                ? self::$row_old['is_active']
                : null;

            if ($row->isDirty('is_active') && $is_active_old !== $row->is_active) {
                $row->event('core_settings_pre_active', [
                    'setting' => $row->toArray(),
                ]);
            }

            $row->event('core_settings_pre_update', [
                'setting' => $row->toArray(),
            ]);
        });


        static::updated(function (Settings $row) {

            $is_active_old = is_array(self::$row_old) && array_key_exists('is_active', self::$row_old)
                ? self::$row_old['is_active']
                : null;

            if ($row->isDirty('is_active') && $is_active_old !== self::$row_old['is_active']) {
                $row->event('core_settings_post_active', [
                    'setting' => $row->toArray(),
                ]);
            }

            $row->event('core_settings_post_update', [
                'setting' => $row->toArray(),
            ]);
        });


        static::deleting(function (Settings $row) {
            $row->event('core_settings_pre_delete', [
                'setting' => $row->toArray(),
            ]);
        });


        static::deleted(function (Settings $row) {
            $row->event('core_settings_post_delete', [
                'setting' => $row->toArray(),
            ]);
        });
    }
}
