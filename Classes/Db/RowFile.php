<?php
namespace Rowan\Classes\Db;
use Illuminate\Database\Eloquent\Model;
use Rowan\Exceptions\Exception;


/**
 * Строка файла
 * @mixin Model
 */
class RowFile extends Model {

    /**
     * @var bool
     */
    public $timestamps = false;

    /**
     * @var bool
     */
    protected $guarded = false;

    /**
     * @var TableFiles
     */
    protected TableFiles $table_instance;

    /**
     * @var array
     */
    protected array $table_fields;

    /**
     * @var array
     */
    protected array $binary_fields = [];


    /**
     * @param TableFiles $table
     * @param array      $attributes
     */
    public function __construct(TableFiles $table, array $attributes = []) {

        $this->table_instance = $table;
        $this->table_fields   = $table->getFields();
        $this->binary_fields  = [$this->table_fields['thumb'], $this->table_fields['content']];

        $this->setTable($table->getTable());

        parent::__construct($attributes);
    }


    /**
     * Получение значения атрибута (декодирование bytea/JSON из PostgreSQL)
     * @param string $key
     * @return mixed
     */
    public function getAttribute($key) {

        $value = parent::getAttribute($key);

        if (is_null($value) || ! is_string($value)) {
            return $value;
        }

        if (in_array($key, $this->binary_fields, true)) {
            return $this->decodeJson($value);
        }

        if ($key == $this->table_fields['meta'] || $key == $this->table_fields['storage']) {
            return $this->decodeJson($value);
        }

        return $value;
    }


    /**
     * Подготовка значения атрибута к записи в базу
     * @param string $key
     * @param mixed  $value
     * @return mixed
     */
    public function setAttribute($key, $value) {

        if (is_null($value)) {
            return parent::setAttribute($key, $value);
        }

        if (in_array($key, $this->binary_fields, true)) {
            $value = $this->encodeBinary($value);
        }

        return parent::setAttribute($key, $value);
    }


    /**
     * Кодирование бинарных данных для PostgreSQL (bytea в hex-формате)
     * @param mixed $value
     * @return mixed
     */
    public function encodeBinary(mixed $value): mixed {

        if (is_array($value) || is_object($value)) {
            return $value;
        }

        return '\x' . bin2hex((string)$value);
    }


    /**
     * Декодирование JSON-поля
     * @param mixed $value
     * @return mixed
     */
    private function decodeJson(mixed $value): mixed {

        if ( ! is_string($value)) {
            return $value;
        }

        if (str_starts_with($value, '\\x')) {
            $decoded = hex2bin(substr($value, 2));

            return is_string($decoded) ? $decoded : $value;
        }

        return $value;
    }


    /**
     * @return TableFiles
     */
    public function getTableInstance(): TableFiles {

        return $this->table_instance;
    }


    /**
     * @return int
     */
    public function getRefId(): int {

        return (int)$this->{$this->table_fields['ref_id']};
    }


    /**
     * @return string|null
     */
    public function getName():? string {

        return $this->{$this->table_fields['name']};
    }


    /**
     * @return int|null
     */
    public function getSize():? int {

        return $this->{$this->table_fields['size']};
    }


    /**
     * @return string|null
     */
    public function getHash():? string {

        return $this->{$this->table_fields['hash']};
    }


    /**
     * @return string|null
     */
    public function getType():? string {

        return $this->{$this->table_fields['type']};
    }


    /**
     * @return bool
     */
    public function isTypeImage(): bool {

        return $this->{$this->table_fields['type']} &&
               is_string($this->{$this->table_fields['type']}) &&
               preg_match('~^image/.*~', strtolower($this->{$this->table_fields['type']})) !== false;
    }


    /**
     * @return bool
     */
    public function isTypePdf(): bool {

        return $this->{$this->table_fields['type']} &&
               is_string($this->{$this->table_fields['type']}) &&
               strtolower($this->{$this->table_fields['type']}) == 'application/pdf';
    }


    /**
     * @return string
     */
    public function getObjectType(): string {

        return $this->{$this->table_fields['object_type']};
    }


    /**
     * @return array
     */
    public function getMeta(): array {

        $meta = $this->{$this->table_fields['meta']};

        if (empty($meta)) {
            return [];
        }

        $meta = is_string($meta) ? @json_decode($meta, true) : $meta;

        return is_array($meta) ? $meta : [];
    }


    /**
     * @return string[]
     */
    public function getStorage(): array {

        $storage = $this->{$this->table_fields['storage']};

        if (empty($storage)) {
            return ['type' => 'db'];
        }

        $storage = is_string($storage) ? @json_decode($storage, true) : $storage;

        if (empty($storage) || ! is_array($storage) || empty($storage['type'])) {
            return ['type' => 'db'];
        }

        return $storage;
    }


    /**
     * @return string|null
     */
    public function getThumb():? string {

        return $this->{$this->table_fields['thumb']};
    }


    /**
     * Содержимое файла
     * @return string|null
     */
    public function getContent():? string {

        return $this->{$this->table_fields['content']};
    }


    /**
     * @return void
     * @throws Exception
     */
    public function deleteContent(): void {

        $storage = $this->getStorage();

        if ($storage['type'] == 'file' &&
            ! empty($storage['path']) &&
            is_string($storage['path'])
        ) {
            Files\File::delete($storage['path']);

        } elseif ($storage['type'] == 's3' &&
                  ! empty($storage['bucket']) &&
                  ! empty($storage['key']) &&
                  is_string($storage['bucket']) &&
                  is_string($storage['key'])
        ) {
            Files\S3::delete($storage['bucket'], $storage['key']);
        }
    }


    /**
     * Загрузка содержимого файла из файлового хранилища или S3
     * @return string|null
     * @throws Exception
     */
    public function fetchContent():? string {

        $storage = $this->getStorage();

        if ($storage['type'] == 'file' && ! empty($storage['path']) && is_string($storage['path'])) {
            return Files\File::fetch($storage['path']);
        }

        if ($storage['type'] == 's3' &&
            ! empty($storage['bucket']) &&
            ! empty($storage['key']) &&
            is_string($storage['bucket']) &&
            is_string($storage['key'])
        ) {
            return Files\S3::fetch($storage['bucket'], $storage['key']);
        }

        return $this->getContent();
    }


    /**
     * Удаление записи
     * @return bool|null
     * @throws \Rowan\Exceptions\Exception
     */
    public function delete() {

        $storage = $this->getStorage();

        if ($storage['type'] !== 'db') {
            $this->deleteContent();
        }

        return parent::delete();
    }


    /**
     * Сохранение записи
     * @param array $options
     * @return bool
     * @throws \Rowan\Exceptions\Exception
     */
    public function save(array $options = []): bool {

        $storage = $this->getStorage();

        if ($storage['type'] === 'db') {
            $content = $this->{$this->table_fields['content']};

            if ( ! is_null($content)) {
                $md5_content = md5($content);

                if ($md5_content != $this->{$this->table_fields['hash']}) {
                    $this->{$this->table_fields['hash']} = $md5_content;
                    $this->{$this->table_fields['size']} = strlen($content);
                }
            }

        } elseif ( ! empty($this->{$this->table_fields['content']})) {
            switch ($storage['type']) {
                case 'file':
                    if ( ! empty($storage['path']) && is_string($storage['path'])) {
                        $content = $this->{$this->table_fields['content']};

                        Files\File::delete($storage['path']);
                        Files\File::save($this->toArray(), $this->table_instance, $content);

                        $this->{$this->table_fields['hash']}    = md5($content);
                        $this->{$this->table_fields['size']}    = strlen($content);
                        $this->{$this->table_fields['content']} = null;
                    }
                    break;

                case 's3':
                    if ( ! empty($storage['bucket']) && ! empty($storage['key']) &&
                         is_string($storage['bucket']) && is_string($storage['key'])
                    ) {
                        $content = $this->{$this->table_fields['content']};

                        Files\S3::delete($storage['bucket'], $storage['key']);
                        Files\S3::save($this->toArray(), $this->table_instance, $content);

                        $this->{$this->table_fields['hash']}    = md5($content);
                        $this->{$this->table_fields['size']}    = strlen($content);
                        $this->{$this->table_fields['content']} = null;
                    }
                    break;
            }
        }

        return parent::save($options);
    }
}
