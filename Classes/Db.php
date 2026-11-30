<?php
namespace Rowan\Classes;
use Rowan\Exceptions\DbException;
use Rowan\Admin;

require_once __DIR__ . '/../Admin/Tables/Modules.php';


/**
 * @property-read Db\Adapter $db
 */
class Db extends System {


    /**
     * @param string $param_name
     * @return Db\Adapter|Cache|Log|mixed|null
     * @throws DbException
     */
	public function __get(string $param_name) {

        $result = null;

        if ($this->hasStaticCache($param_name)) {
            $result = $this->getStaticCache($param_name);

        } else {
            if (str_starts_with($param_name, 'db')) {
                if (strlen($param_name) > 2) {
                    $connection_name = strtolower(substr($param_name, 2));
                    $result          = $this->initConnection($connection_name);
                } else {
                    $result = $this->initConnection();
                }
            }

            if ( ! is_null($result)) {
                $this->setStaticCache($param_name, $result);

            } else {
                $result = parent::__get($param_name);
            }
        }

        return $result;
	}


    /**
     * @return bool
     */
    protected function issetConnection(): bool {

        return isset($this->db);
    }


    /**
     * @param string $connection_name
     * @return Db\Adapter
     * @throws DbException
     */
    protected function initConnection(string $connection_name = 'base'): Db\Adapter {

        $settings = $this->config?->system?->db?->{$connection_name}?->toArray();

        return $this->setupConnection((array)$settings);
    }


    /**
     * Установка соединения с произвольной базой MySQL
     * @param string $database
     * @param string $username
     * @param string $password
     * @param array  $options
     * @return Db\Adapter
     */
    protected function getConnection(string $database, string $username, string $password, array $options = []): Db\Adapter {

        $option_params = $options['params'] ?? [];

        $config = [
            'driver'   => $options['adapter'] ?? 'mysql',
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'hostname' => $option_params['host'] ?? 'localhost',
            'port'     => $option_params['port'] ?? 3306,
            'charset'  => $option_params['charset'] ?? 'utf8',
        ];

        if ( ! empty($option_params)) {
            $config = array_merge($config, $option_params);
        }

        $db = new Db\Adapter($config);

        if ( ! empty($options['readonly'])) {
            $this->setReadOnlyMode($db, (string)$config['driver']);
        }

        return $db;
    }


    /**
     * Установка режима "только чтение" для текущей сессии
     * @param Db\Adapter $db
     * @param string     $driver
     * @return void
     */
    private function setReadOnlyMode(Db\Adapter $db, string $driver = 'mysql'): void {

        if (str_starts_with($driver, 'pgsql') || str_starts_with($driver, 'postgres')) {
            $db->query('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');

        } elseif (str_starts_with($driver, 'mysql') || str_starts_with($driver, 'mariadb')) {
            $db->query('SET SESSION TRANSACTION READ ONLY');
        }
    }


    /**
     * @param array $settings
     * @return Db\Adapter
     * @throws DbException
     */
    private function setupConnection(array $settings): Db\Adapter {

        if (empty($settings['params'])) {
            throw new DbException($this->_('Не указано название базы данных'));
        }
        if (empty($settings['params']['database'])) {
            throw new DbException($this->_('Не указано название базы данных'));
        }
        if (empty($settings['params']['username'])) {
            throw new DbException($this->_('Не указано логин для подключения к базе данных'));
        }
        if ( ! isset($settings['params']['password'])) {
            throw new DbException($this->_('Не указан пароль для подключения базе данных'));
        }

        $database = $settings['params']['database'];
        $username = $settings['params']['username'];
        $password = $settings['params']['password'];

        $db = $this->getConnection($database, $username, $password, $settings);

        if ($this->config?->system?->timezone) {
            $db->query("SET time_zone = ?", [$this->config->system->timezone]);
        }

        if ( ! empty($settings['sql_mode'])) {
            $db->query("SET SESSION sql_mode = ?", [$settings['sql_mode']]);
        }

        if ($this->config?->log?->profile?->on &&
            $this->config?->log?->profile?->mysql
        ) {
            $db->query("set profiling = 1");
            $db->query("set profiling_history_size = 100");
        }

        Registry::set('db', $db);

        return $db;
    }
}