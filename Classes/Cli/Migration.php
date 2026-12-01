<?php
namespace Rowan\Classes\Cli;

use Rowan\Classes\Common;
use Rowan\Exceptions\Exception;

/**
 * Миграции ядра системы
 */
class Migration extends Common {


    /**
     * Установка ядра системы (миграции Rowan/Migrate) в базу данных из конфига
     * @return string
     * @throws Exception
     */
    public function install(): string {

        if ($this->isReadOnlyDb('main')) {
            throw new Exception($this->_('База данных находится в режиме только для чтения. Установка ядра невозможна.'));
        }

        [$migration_path, $connection, $schema, $database] = $this->initMigrations();

        $migrations = $this->runPending($migration_path, $connection, $schema);

        if (empty($migrations)) {
            return $this->_('Ядро уже установлено в базе данных %s.', [$database]);
        }

        return $this->_('Ядро установлено в базу данных %s. Выполненные миграции: %s', [
            $database,
            implode(', ', $migrations),
        ]);
    }


    /**
     * Обновление ядра системы (запуск новых миграций Rowan/Migrate)
     * @return string
     * @throws Exception
     */
    public function update(): string {

        if ($this->isReadOnlyDb('main')) {
            throw new Exception($this->_('База данных находится в режиме только для чтения. Обновление ядра невозможно.'));
        }

        [$migration_path, $connection, $schema, $database] = $this->initMigrations();

        if ( ! $schema->hasTable('core_migrations') || ! $schema->hasTable('core_modules')) {
            throw new Exception($this->_('Ядро не установлено в базе данных %s. Сначала выполните установку.', [$database]));
        }

        $migrations = $this->runPending($migration_path, $connection, $schema);

        if (empty($migrations)) {
            return $this->_('Ядро уже обновлено. В базе данных %s нет новых миграций.', [$database]);
        }

        return $this->_('Ядро обновлено в базе данных %s. Выполненные миграции: %s', [
            $database,
            implode(', ', $migrations),
        ]);
    }


    /**
     * Удаление ядра системы из базы данных из конфига (откат установленных миграций)
     * @return string
     * @throws Exception
     */
    public function uninstall(): string {

        if ($this->isReadOnlyDb('main')) {
            throw new Exception($this->_('База данных находится в режиме только для чтения. Удаление ядра невозможно.'));
        }

        [$migration_path, $connection, $schema, $database] = $this->initMigrations();

        if ( ! $schema->hasTable('core_migrations')) {
            return $this->_('Ядро не установлено в базе данных %s.', [$database]);
        }

        $migration_files = $this->getMigrationFiles($migration_path);
        $files_by_name   = [];

        foreach ($migration_files as $file) {
            $files_by_name[basename($file, '.php')] = $file;
        }

        $ran = $connection->table('core_migrations')
            ->orderBy('id', 'desc')
            ->pluck('migration')
            ->all();

        if (empty($ran)) {
            return $this->_('Ядро не установлено в базе данных %s.', [$database]);
        }

        $migrations = [];

        foreach ($ran as $name) {
            if (empty($files_by_name[$name])) {
                throw new Exception($this->_('Не найден файл миграции ядра: %s', [$name]));
            }

            $migration = require $files_by_name[$name];

            if ( ! is_object($migration) || ! method_exists($migration, 'down')) {
                throw new Exception($this->_('Некорректный файл миграции ядра: %s', [$files_by_name[$name]]));
            }

            $migration->down();

            $connection->table('core_migrations')->where('migration', $name)->delete();

            $migrations[] = $name;
        }

        return $this->_('Ядро удалено из базы данных %s. Отменённые миграции: %s', [
            $database,
            implode(', ', $migrations),
        ]);
    }


    /**
     * Инициализация соединения и Schema-фасада для миграций ядра
     * @return array
     * @throws Exception
     */
    private function initMigrations(): array {

        $migration_path = realpath(__DIR__ . '/../../Migrate');

        if ( ! $migration_path || ! is_dir($migration_path)) {
            throw new Exception($this->_('Не найдена директория миграций ядра: %s', [__DIR__ . '/../../Migrate']));
        }

        $manager    = $this->db->getManager();
        $container  = $manager->getContainer();
        $connection = $manager->getConnection();
        $schema     = $connection->getSchemaBuilder();
        $database   = $connection->getDatabaseName();

        $container->instance('db.schema', $schema);
        \Illuminate\Support\Facades\Facade::setFacadeApplication($container);

        return [$migration_path, $connection, $schema, $database];
    }


    /**
     * Запуск невыполненных миграций ядра
     * @param string                              $migration_path
     * @param \Illuminate\Database\Connection     $connection
     * @param \Illuminate\Database\Schema\Builder $schema
     * @return array
     * @throws Exception
     */
    private function runPending(string $migration_path, $connection, $schema): array {

        $migration_files = $this->getMigrationFiles($migration_path);

        if (empty($migration_files)) {
            throw new Exception($this->_('В директории миграций ядра не найдено файлов: %s', [$migration_path]));
        }

        if ( ! $schema->hasTable('core_migrations')) {
            $schema->create('core_migrations', function ($table) {
                $table->increments('id');
                $table->string('migration');
                $table->integer('batch');
            });
        }

        $ran        = $connection->table('core_migrations')->pluck('migration')->all();
        $migrations = [];

        foreach ($migration_files as $file) {
            $name = basename($file, '.php');

            if (in_array($name, $ran, true)) {
                continue;
            }

            $migration = require $file;

            if ( ! is_object($migration) || ! method_exists($migration, 'up')) {
                throw new Exception($this->_('Некорректный файл миграции ядра: %s', [$file]));
            }

            $migration->up();

            $connection->table('core_migrations')->insert([
                'migration' => $name,
                'batch'     => 1,
            ]);

            $migrations[] = $name;
        }

        return $migrations;
    }


    /**
     * Рекурсивный поиск файлов миграций ядра
     * @param string $path
     * @return array
     */
    private function getMigrationFiles(string $path): array {

        $files    = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ( ! $file->isFile()) {
                continue;
            }

            $file_name = $file->getFilename();

            if (str_ends_with($file_name, '.php') && str_contains($file_name, '_')) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
