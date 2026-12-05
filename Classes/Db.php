<?php
namespace Rowan\Classes;
use Rowan\Classes\Db\Adapter;


/**
 * @property-read Db\Adapter $db
 */
class Db extends System {


    /**
     * @param string $param_name
     * @return Adapter|Cache|Log|mixed|null
     * @throws \Rowan\Exceptions\DbException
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
     * @return Adapter
     * @throws \Rowan\Exceptions\DbException
     */
    protected function initConnection(string $connection_name = 'main'): Adapter {

        $settings = $this->config?->system?->db?->{$connection_name}?->toArray();

        return $this->setupConnection((array)$settings);
    }


    /**
     * Установка соединения с базой PostgreSQL
     * @param string $database
     * @param string $username
     * @param string $password
     * @param array  $options
     * @return Adapter
     */
    protected function getNewConnection(string $database, string $username, string $password, array $options = []): Adapter {

        $option_params = $options['params'] ?? [];

        $config = [
            'driver'   => 'pgsql',
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'hostname' => $option_params['host'] ?? $option_params['hostname'] ?? 'localhost',
            'port'     => $option_params['port'] ?? 5432,
            'charset'  => $option_params['charset'] ?? 'utf8',
        ];

        if ( ! empty($option_params['host'])) {
            $config['host'] = $option_params['host'];

        } elseif ( ! empty($option_params['hostname'])) {
            $config['host'] = $option_params['hostname'];
        }


        if ( ! empty($option_params['schema'])) {
            $config['schema'] = $option_params['schema'];
        }

        if (isset($option_params['sslmode'])) {
            $config['sslmode'] = $option_params['sslmode'];
        }

        $db = new Adapter($config);

        if ( ! empty($options['readonly'])) {
            $db->query('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');
        }

        return $db;
    }


    /**
     * @param array $settings
     * @return Adapter
     * @throws \Rowan\Exceptions\DbException
     */
    private function setupConnection(array $settings): Adapter {

        if (empty($settings['params'])) {
            throw new \Rowan\Exceptions\DbException($this->_('Не указано название базы данных'));
        }
        if (empty($settings['params']['database'])) {
            throw new \Rowan\Exceptions\DbException($this->_('Не указано название базы данных'));
        }
        if (empty($settings['params']['username'])) {
            throw new \Rowan\Exceptions\DbException($this->_('Не указано логин для подключения к базе данных'));
        }
        if ( ! isset($settings['params']['password'])) {
            throw new \Rowan\Exceptions\DbException($this->_('Не указан пароль для подключения базе данных'));
        }

        $database = $settings['params']['database'];
        $username = $settings['params']['username'];
        $password = $settings['params']['password'];

        $db = $this->getNewConnection($database, $username, $password, $settings);

        if ($this->config?->system?->timezone) {
            $timezone = str_replace("'", "''", (string)$this->config->system->timezone);
            $db->query("SET TIME ZONE '{$timezone}'");
        }

        Registry::set('db', $db);

        return $db;
    }
}
