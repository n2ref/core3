<?php
namespace Rowan\Classes\Db;
use Rowan\Classes\Db\Files\File;
use Rowan\Classes\Db\Files\S3;
use Rowan\Classes\Registry;
use Rowan\Classes\Config;
use Rowan\Exceptions\Exception;


/**
 *
 */
abstract class TableFiles extends TableAbstract {

    protected string $field_ref_id      = 'ref_id';
    protected string $field_name        = 'name';
    protected string $field_size        = 'size';
    protected string $field_hash        = 'hash';
    protected string $field_type        = 'type';
    protected string $field_object_type = 'object_type';
    protected string $field_meta        = 'meta';
    protected string $field_storage     = 'storage';
    protected string $field_thumb       = 'thumb';
    protected string $field_content     = 'content';


    /**
     * db, file, s3
     * @var string|null
     */
    protected ?string $storage_type = null;


    /**
     * @var Config|null
     */
    protected ?Config $config = null;


    /**
     *
     */
    public function __construct() {
        parent::__construct();

        if ($this->storage_type !== 'db' && Registry::has('config')) {
            $config = Registry::get('config');

            if ($config instanceof Config) {
                $this->config = $config;
            }
        }

        if (is_null($this->storage_type)) {
            if ($this->config) {
                $storage_type = $this->config?->system?->files?->type && is_string($this->config->system->files->type)
                    ? strtolower(trim($this->config->system->files->type))
                    : 'db';

                $this->storage_type = match ($storage_type) {
                    'file'  => 'file',
                    's3'    => 's3',
                    default => 'db',
                };

            } else {
                $this->storage_type = 'db';
            }
        }
    }


    /**
     * Создание экземпляра строки
     * @param array $attributes
     * @param bool  $exists
     * @return RowFile
     */
    public function newInstance($attributes = [], $exists = false) {

        $model = new RowFile($this, (array)$attributes);

        $model->exists = $exists;
        $model->setConnection($this->getConnectionName());
        $model->setTable($this->getTable());

        return $model;
    }


    /**
     * Создание экземпляра строки
     * @param array $attributes
     * @param bool  $exists
     * @return RowFile
     */
    public function newFromBuilder($attributes = [], $connection = null) {

        $model = new RowFile($this, (array)$attributes);

        if ( ! is_null($connection)) {
            $model->setConnection($connection);
        }

        $model->exists = true;

        return $model;
    }


    /**
     * @return string
     */
    public function getStorageType(): string {
        return $this->storage_type;
    }


    /**
     * @return array
     */
    public function getFields(): array {

        return [
            'ref_id'      => $this->field_ref_id,
            'name'        => $this->field_name,
            'size'        => $this->field_size,
            'hash'        => $this->field_hash,
            'type'        => $this->field_type,
            'object_type' => $this->field_object_type,
            'meta'        => $this->field_meta,
            'storage'     => $this->field_storage,
            'thumb'       => $this->field_thumb,
            'content'     => $this->field_content,
        ];
    }


    /**
     * Вставка строки из файла
     * @param int         $ref_id
     * @param string      $name
     * @param string      $path
     * @param string      $object_type
     * @param string|null $mime_type
     * @return int
     * @throws Exception
     */
    public function insertFile(int $ref_id, string $name, string $path, string $object_type, string $mime_type = null): int {

        if ( ! is_file($path) || ! is_readable($path)) {
            throw new Exception('File not found');
        }

        $set = [
            $this->field_ref_id      => $ref_id,
            $this->field_name        => $name,
            $this->field_size        => filesize($path),
            $this->field_hash        => md5_file($path),
            $this->field_type        => $mime_type ?: mime_content_type($path),
            $this->field_object_type => $object_type,
            $this->field_thumb       => null,
            $this->field_content     => file_get_contents($path),
        ];

        return (int)$this->newFileRow($set)->getKey();
    }


    /**
     * Вставка строки
     * @param array $set
     * @return RowFile|null
     * @throws Exception
     */
    public function insert($set = []) {

        return $this->newFileRow($set);
    }


    /**
     * Создание и сохранение строки файла с учетом места хранения содержимого
     * @param array $set
     * @return RowFile
     * @throws Exception
     */
    private function newFileRow(array $set): RowFile {

        if (array_key_exists($this->field_content, $set) && ! empty($set[$this->field_content])) {
            if ($this->storage_type === 'file') {
                $file_path = File::save($set, $this, $set[$this->field_content]);

                $set[$this->field_storage] = json_encode([
                    'type' => 'file',
                    'path' => $file_path
                ], JSON_UNESCAPED_UNICODE);

                $set[$this->field_content] = null;

            } elseif ($this->storage_type === 's3') {
                $option = S3::save($set, $this, $set[$this->field_content]);

                $set[$this->field_storage] = json_encode([
                    'type'   => 's3',
                    'bucket' => $option['bucket'],
                    'key'    => $option['key'],
                ], JSON_UNESCAPED_UNICODE);

                $set[$this->field_content] = null;
            }
        }

        return parent::create($set);
    }
}
