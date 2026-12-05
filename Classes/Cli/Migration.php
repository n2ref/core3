<?php
namespace Rowan\Classes\Cli;

use Rowan\Classes\Common;
use Rowan\Exceptions\Exception;

/**
 * Миграции ядра системы и модулей
 */
class Migration extends Common {


    /**
     * Установка ядра системы или модуля
     * @param array $options
     * @return string
     * @throws Exception
     */
    public function install(array $options = []): string {

        if ($this->isReadOnlyDb('main')) {
            throw new Exception($this->_('База данных находится в режиме только для чтения. Установка невозможна.'));
        }

        [$connection, $schema, $database] = $this->getConnection();

        $scope = $this->resolveScope($options, $connection);

        $this->ensureMigrationsTable($schema);

        if ($this->migrationsQuery($connection, $scope['module'])->count() > 0) {
            return $scope['module'] === null
                ? $this->_('Ядро уже установлено в базе данных %s.', [$database])
                : $this->_('Модуль %s уже установлен в базе данных %s.', [$scope['module'], $database]);
        }

        if ($scope['install_file'] === null) {
            return $this->_('У модуля %s нет установочного файла. Установка не требуется.', [$scope['module']]);
        }

        $migration = require $scope['install_file'];

        if ( ! is_object($migration) || ! method_exists($migration, 'up')) {
            throw new Exception($this->_('Некорректный файл установки: %s', [$scope['install_file']]));
        }

        if (isset($options['pretend'])) {
            $queries = $connection->pretend(function () use ($migration) {
                $migration->up();
            });

            $lines = [$this->_('Режим pretend (%s). Будет выполнено:', [$this->scopeLabel($scope)])];

            foreach ($queries as $query) {
                $lines[] = '  ' . $query['query'];
            }

            return implode(PHP_EOL, $lines);
        }

        $migration->up();

        $this->record($connection, $scope['module'], 'install', 1);

        return $scope['module'] === null
            ? $this->_('Ядро установлено в базу данных %s.', [$database])
            : $this->_('Модуль %s установлен в базу данных %s.', [$scope['module'], $database]);
    }


    /**
     * Накат и откат миграций ядра системы или модуля
     * @param array $options
     * @return string
     * @throws Exception
     */
    public function migrate(array $options): string {

        if ($this->isReadOnlyDb('main')) {
            throw new Exception($this->_('База данных находится в режиме только для чтения. Миграции невозможны.'));
        }

        [$connection, $schema, $database] = $this->getConnection();

        $scope = $this->resolveScope($options, $connection);

        if ($scope['module'] === null) {
            if ( ! $schema->hasTable('core_modules')) {
                throw new Exception($this->_('Ядро не установлено в базе данных %s. Сначала выполните установку.', [$database]));
            }

            $this->ensureMigrationsTable($schema);

        } else {
            $this->ensureMigrationsTable($schema);

            if ($scope['install_file'] !== null &&
                $this->migrationsQuery($connection, $scope['module'])->count() === 0
            ) {
                throw new Exception($this->_('Модуль %s не установлен в базе данных %s. Сначала выполните установку.', [$scope['module'], $database]));
            }
        }

        $limit   = isset($options['limit']) ? max(1, (int)$options['limit']) : null;
        $file    = isset($options['file']) && is_string($options['file']) && $options['file'] !== ''
            ? $options['file']
            : null;
        $pretend = isset($options['pretend']);

        if (isset($options['rollback'])) {
            return $this->rollback($scope, $connection, $limit, $file, $database, $pretend);
        }

        return $this->run($scope, $connection, $limit, $file, $database, $pretend);
    }


    /**
     * Накат миграций ядра и всех модулей до последней версии
     * @param array $options
     * @return string
     * @throws Exception
     */
    public function migrateAll(array $options = []): string {

        if ($this->isReadOnlyDb('main')) {
            throw new Exception($this->_('База данных находится в режиме только для чтения. Миграции невозможны.'));
        }

        [$connection, $schema, $database] = $this->getConnection();

        if ( ! $schema->hasTable('core_modules')) {
            throw new Exception($this->_('Ядро не установлено в базе данных %s. Сначала выполните установку.', [$database]));
        }

        $this->ensureMigrationsTable($schema);

        $pretend = isset($options['pretend']);
        $results = [];

        // Ядро
        $core_scope = $this->resolveScope([], $connection);
        $results[]  = $this->run($core_scope, $connection, null, null, $database, $pretend);

        // Все модули из core_modules (независимо от активности/видимости)
        $modules = $connection->table('core_modules')->orderBy('id')->pluck('name')->all();

        foreach ($modules as $module) {
            $module = strtolower((string)$module);

            if ($module === '' || $module === 'admin') {
                continue;
            }

            try {
                $scope = $this->resolveScope(['module' => $module], $connection);

                // Модуль с установочным файлом, но ещё не установленный
                if ($scope['install_file'] !== null &&
                    $this->migrationsQuery($connection, $scope['module'])->count() === 0
                ) {
                    $results[] = $this->install(['module' => $module, 'pretend' => $pretend]);
                }

                $results[] = $this->run($scope, $connection, null, null, $database, $pretend);

            } catch (\Throwable $e) {
                $results[] = $this->_('Модуль %s: %s', [$module, $e->getMessage()]);
            }
        }

        return implode(PHP_EOL, $results);
    }


    /**
     * Накат невыполненных миграций
     * @param array                           $scope
     * @param \Illuminate\Database\Connection $connection
     * @param int|null                        $limit
     * @param string|null                     $file
     * @param string                          $database
     * @return string
     * @throws Exception
     */
    private function run(array $scope, \Illuminate\Database\Connection $connection, ?int $limit, ?string $file, string $database, bool $pretend = false): string {

        $migration_files = $this->getMigrationFiles($scope['migration_path']);

        $ran     = $this->migrationsQuery($connection, $scope['module'])->pluck('migration')->all();
        $pending = [];

        foreach ($migration_files as $path) {
            $name = basename($path, '.php');

            if (in_array($name, $ran, true)) {
                continue;
            }

            $pending[] = $path;
        }

        if ($file !== null) {
            $target_name = basename($this->resolveFile($scope['migration_path'], $file), '.php');

            $pending = array_values(array_filter($pending, function ($path) use ($target_name) {
                return strcmp(basename($path, '.php'), $target_name) <= 0;
            }));
        }

        if ($limit !== null) {
            $pending = array_slice($pending, 0, $limit);
        }

        if (empty($pending)) {
            return $scope['module'] === null
                ? $this->_('В базе данных %s нет новых миграций.', [$database])
                : $this->_('У модуля %s нет новых миграций в базе данных %s.', [$scope['module'], $database]);
        }

        if ($pretend) {
            return $this->_('Режим pretend (%s). Будет выполнено:', [$this->scopeLabel($scope)]) . PHP_EOL
                . $this->pretendFiles($connection, $pending, 'up');
        }

        $batch      = $this->nextBatch($connection, $scope['module']);
        $migrations = [];

        foreach ($pending as $path) {
            $migration = require $path;

            if ( ! is_object($migration) || ! method_exists($migration, 'up')) {
                throw new Exception($this->_('Некорректный файл миграции: %s', [$path]));
            }

            $migration->up();

            $name = basename($path, '.php');

            $this->record($connection, $scope['module'], $name, $batch);

            $migrations[] = $name;
        }

        return $scope['module'] === null
            ? $this->_('Ядро обновлено в базе данных %s. Выполненные миграции: %s', [$database, implode(', ', $migrations)])
            : $this->_('Модуль %s обновлён в базе данных %s. Выполненные миграции: %s', [$scope['module'], $database, implode(', ', $migrations)]);
    }


    /**
     * Откат миграций
     * @param array                           $scope
     * @param \Illuminate\Database\Connection $connection
     * @param int|null                        $limit
     * @param string|null                     $file
     * @param string                          $database
     * @return string
     * @throws Exception
     */
    private function rollback(array $scope, \Illuminate\Database\Connection $connection, ?int $limit, ?string $file, string $database, bool $pretend = false): string {

        $files_by_name = [];

        foreach ($this->getMigrationFiles($scope['migration_path']) as $path) {
            $files_by_name[basename($path, '.php')] = $path;
        }

        if ($scope['install_file'] !== null) {
            $files_by_name['install'] = $scope['install_file'];
        }

        $names = $this->migrationsQuery($connection, $scope['module'])
            ->orderBy('id', 'desc')
            ->pluck('migration')
            ->all();

        if ($file !== null) {
            $target_name = basename($this->resolveFile($scope['migration_path'], $file), '.php');

            if ( ! in_array($target_name, $names, true)) {
                throw new Exception($this->_('Миграция не применена: %s', [$target_name]));
            }

            // Откатываем всё новее указанной миграции, сама миграция остаётся применённой
            $names = array_slice($names, 0, (int)array_search($target_name, $names, true));

        } elseif ($limit === null) {
            // Без параметров откатываем последний batch
            $max_batch = (int)$this->migrationsQuery($connection, $scope['module'])->max('batch');

            $names = $this->migrationsQuery($connection, $scope['module'])
                ->where('batch', $max_batch)
                ->orderBy('id', 'desc')
                ->pluck('migration')
                ->all();
        }

        if ($limit !== null) {
            $names = array_slice($names, 0, $limit);
        }

        if (empty($names)) {
            return $scope['module'] === null
                ? $this->_('В базе данных %s нет миграций для отката.', [$database])
                : $this->_('У модуля %s нет миграций для отката в базе данных %s.', [$scope['module'], $database]);
        }

        if ($pretend) {
            $files = [];

            foreach ($names as $name) {
                if (empty($files_by_name[$name])) {
                    throw new Exception($this->_('Не найден файл миграции: %s', [$name]));
                }

                $files[] = $files_by_name[$name];
            }

            return $this->_('Режим pretend (%s). Будет откатано:', [$this->scopeLabel($scope)]) . PHP_EOL
                . $this->pretendFiles($connection, $files, 'down');
        }

        $migrations = [];

        foreach ($names as $name) {
            if (empty($files_by_name[$name])) {
                throw new Exception($this->_('Не найден файл миграции: %s', [$name]));
            }

            $migration = require $files_by_name[$name];

            if ( ! is_object($migration) || ! method_exists($migration, 'down')) {
                throw new Exception($this->_('Некорректный файл миграции: %s', [$files_by_name[$name]]));
            }

            $migration->down();

            $this->migrationsQuery($connection, $scope['module'])->where('migration', $name)->delete();

            $migrations[] = $name;
        }

        return $scope['module'] === null
            ? $this->_('Ядро откатано в базе данных %s. Отменённые миграции: %s', [$database, implode(', ', $migrations)])
            : $this->_('Модуль %s откатан в базе данных %s. Отменённые миграции: %s', [$scope['module'], $database, implode(', ', $migrations)]);
    }


    /**
     * Определение области миграций: ядро или модуль
     * @param array                                $options
     * @param \Illuminate\Database\Connection|null $connection
     * @return array
     * @throws Exception
     */
    private function resolveScope(array $options, ?\Illuminate\Database\Connection $connection = null): array {

        $module = $options['module'] ?? null;

        if ($module === null || $module === false || $module === '') {
            $migration_path = realpath(__DIR__ . '/../../Migrate');

            if ( ! $migration_path || ! is_dir($migration_path)) {
                throw new Exception($this->_('Не найдена директория миграций ядра: %s', [__DIR__ . '/../../Migrate']));
            }

            $install_file = realpath(__DIR__ . '/../../Install/Install.php');

            if ( ! $install_file || ! is_file($install_file)) {
                throw new Exception($this->_('Не найден файл установки ядра: %s', [__DIR__ . '/../../Install/Install.php']));
            }

            return [
                'module'         => null,
                'migration_path' => $migration_path,
                'install_file'   => $install_file,
            ];
        }

        if ( ! is_string($module) || ! preg_match('/^[a-z0-9_]+$/i', $module)) {
            throw new Exception($this->_('Некорректное имя модуля: %s', [$module]));
        }

        $module = strtolower($module);

        if ($module === 'admin') {
            throw new Exception($this->_('Модуль admin нельзя установить или обновить.'));
        }

        if ($connection !== null) {
            $this->assertModuleRegistered($connection, $module);
        }

        $location = $this->getModuleLocation($module);

        if ( ! is_dir($location)) {
            throw new Exception($this->_('Модуль не найден: %s', [$module]));
        }

        $migration_path = realpath($location . '/Migrate') ?: null;

        $install_file = realpath($location . '/Install/Install.php') ?: null;

        if ($install_file !== null && ! is_file($install_file)) {
            $install_file = null;
        }

        return [
            'module'         => $module,
            'migration_path' => $migration_path,
            'install_file'   => $install_file,
        ];
    }


    /**
     * Проверка, что модуль зарегистрирован в таблице core_modules
     * @param \Illuminate\Database\Connection $connection
     * @param string                          $module
     * @return void
     * @throws Exception
     */
    private function assertModuleRegistered(\Illuminate\Database\Connection $connection, string $module): void {

        $schema = $connection->getSchemaBuilder();

        if ( ! $schema->hasTable('core_modules') ||
             ! $connection->table('core_modules')->where('name', $module)->exists()
        ) {
            throw new Exception($this->_('Модуль %s не найден в базе данных.', [$module]));
        }
    }


    /**
     * Инициализация соединения и Schema-фасада
     * @return array
     */
    private function getConnection(): array {

        $manager    = $this->db->getManager();
        $container  = $manager->getContainer();
        $connection = $manager->getConnection();
        $schema     = $connection->getSchemaBuilder();
        $database   = $connection->getDatabaseName();

        $container->instance('db.schema', $schema);
        \Illuminate\Support\Facades\Facade::setFacadeApplication($container);

        return [$connection, $schema, $database];
    }


    /**
     * Создание/обновление служебной таблицы учёта миграций
     * @param \Illuminate\Database\Schema\Builder $schema
     * @return void
     */
    private function ensureMigrationsTable(\Illuminate\Database\Schema\Builder $schema): void {

        if ( ! $schema->hasTable('core_migrations')) {
            $schema->create('core_migrations', function ($table) {
                $table->increments('id');
                $table->string('migration');
                $table->integer('batch');
                $table->string('module')->nullable();
                $table->index('module');
            });

            return;
        }

        if ( ! $schema->hasColumn('core_migrations', 'module')) {
            $schema->table('core_migrations', function ($table) {
                $table->string('module')->nullable();
                $table->index('module');
            });
        }
    }


    /**
     * Запрос записей миграций для области (ядро или модуль)
     * @param \Illuminate\Database\Connection $connection
     * @param string|null                     $module
     * @return \Illuminate\Database\Query\Builder
     */
    private function migrationsQuery(\Illuminate\Database\Connection $connection, ?string $module) {

        $query = $connection->table('core_migrations');

        if ($module === null) {
            $query->whereNull('module');
        } else {
            $query->where('module', $module);
        }

        return $query;
    }


    /**
     * Запись выполненной миграции
     * @param \Illuminate\Database\Connection $connection
     * @param string|null                     $module
     * @param string                          $name
     * @param int                             $batch
     * @return void
     */
    private function record(\Illuminate\Database\Connection $connection, ?string $module, string $name, int $batch): void {

        $connection->table('core_migrations')->insert([
            'migration' => $name,
            'batch'     => $batch,
            'module'    => $module,
        ]);
    }


    /**
     * Следующий номер batch для области
     * @param \Illuminate\Database\Connection $connection
     * @param string|null                     $module
     * @return int
     */
    private function nextBatch(\Illuminate\Database\Connection $connection, ?string $module): int {

        return (int)$this->migrationsQuery($connection, $module)->max('batch') + 1;
    }


    /**
     * Разрешение пути к файлу миграции относительно директории миграций
     * @param string|null $migration_path
     * @param string      $file
     * @return string
     * @throws Exception
     */
    private function resolveFile(?string $migration_path, string $file): string {

        if (empty($migration_path)) {
            throw new Exception($this->_('Файл миграции не найден: %s', [$file]));
        }

        $base      = realpath($migration_path);
        $candidate = realpath($migration_path . DIRECTORY_SEPARATOR . ltrim($file, '/\\'));

        if ( ! $base || ! $candidate || ! is_file($candidate) ||
             strpos($candidate, $base . DIRECTORY_SEPARATOR) !== 0
        ) {
            throw new Exception($this->_('Файл миграции не найден: %s', [$file]));
        }

        return $candidate;
    }


    /**
     * Сбор SQL-запросов миграций без выполнения (dry-run)
     * @param \Illuminate\Database\Connection $connection
     * @param array                           $files
     * @param string                          $method
     * @return string
     * @throws Exception
     */
    private function pretendFiles(\Illuminate\Database\Connection $connection, array $files, string $method): string {

        $lines = [];

        foreach ($files as $path) {
            $migration = require $path;

            if ( ! is_object($migration) || ! method_exists($migration, $method)) {
                throw new Exception($this->_('Некорректный файл миграции: %s', [$path]));
            }

            $lines[] = basename($path, '.php');

            $queries = $connection->pretend(function () use ($migration, $method) {
                $migration->{$method}();
            });

            foreach ($queries as $query) {
                $lines[] = '  ' . $query['query'];
            }
        }

        return implode(PHP_EOL, $lines);
    }


    /**
     * Название области для сообщений
     * @param array $scope
     * @return string
     */
    private function scopeLabel(array $scope): string {

        return $scope['module'] === null ? 'Ядро' : 'Модуль ' . $scope['module'];
    }


    /**
     * Рекурсивный поиск файлов миграций
     * @param string|null $path
     * @return array
     */
    private function getMigrationFiles(?string $path): array {

        if (empty($path) || ! is_dir($path)) {
            return [];
        }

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

        usort($files, function ($a, $b) {
            return strcmp(basename($a), basename($b));
        });

        return $files;
    }
}
