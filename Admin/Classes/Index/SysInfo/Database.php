<?php
namespace Rowan\Admin\Classes\Index\SysInfo;
use Monolog\Handler\MissingExtensionException;
use Rowan\Classes\Db;


/**
 *
 */
class Database extends Db {


    /**
     * @return array
     * @throws MissingExtensionException
     */
	public function getStatistics(): array {

        return [
            'type'    => $this->getType(),
            'version' => $this->databaseVersion(),
            'size'    => $this->databaseSize(),
        ];
	}


    /**
     * @return array
     */
    public function getConnections(): array {

        return $this->db->fetchAll("
            SELECT pid              AS Id,
                   usename          AS User,
                   client_addr::text AS Host,
                   datname          AS db,
                   state            AS State,
                   EXTRACT(EPOCH FROM (now() - query_start))::int AS Time
            FROM pg_stat_activity
            WHERE pid <> pg_backend_pid()
        ");
    }


    /**
     * @return array
     */
    public function getVariables(): array {

        $variables = [];

        $variables_raw = $this->db->fetchAll('
            SELECT name, 
                   setting AS value
            FROM pg_settings
            ORDER BY name
        ');

        foreach ($variables_raw as $variable) {
            $variables[] = [
                'name'  => $variable['name'] ?? null,
                'value' => $variable['value'] ?? null,
            ];
        }

        return $variables;
    }


    /**
     * @return string
     */
    protected function getType(): string {

        return 'pgsql';
    }


    /**
     * @return string
     * @throws \Monolog\Handler\MissingExtensionException
     */
	protected function databaseVersion(): string {

        try {
            $version = $this->db->fetchOne("SELECT current_setting('server_version') AS version");

            if ($version) {
                return $this->cleanVersion($version);
            }

        } catch (\Exception $e) {
            $this->log->error('Error fetch database version', $e);
        }

		return 'N/A';
	}


    /**
     * @return float|null
     * @throws MissingExtensionException
     */
	protected function databaseSize():? float {

        try {
            $database_size = $this->db->fetchOne("SELECT pg_database_size(current_database())");

            return $database_size !== null ? (float)$database_size : null;

        } catch (\Exception $e) {
            $this->log->error('Error fetch database size', $e);
        }

        return null;
	}


	/**
	 * Try to strip away additional information
	 *
	 * @param string $version E.g. `16.3 (Debian 16.3-1)`
	 * @return string `16.3`
	 */
	protected function cleanVersion(string $version): string {

		$matches = [];
		preg_match('/^(\d+)(\.\d+)(\.\d+)?/', $version, $matches);

        if (isset($matches[0])) {
			return $matches[0];
		}

        return $version;
	}
}
