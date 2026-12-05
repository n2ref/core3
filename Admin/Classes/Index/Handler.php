<?php
namespace Rowan\Admin\Classes\Index;
use CoreUI\Table\Exception;
use Rowan\Classes;
use Rowan\Classes\Tools;
use CoreUI\Table;
use CoreUI\Table\Adapters\Data\Search;
use CoreUI\Panel\Control;


/**
 *
 */
class Handler extends Classes\Handler {


    /**
     * @return array
     * @throws \Rowan\Exceptions\DbException|\Exception
     */
    public function getDashboardInfo(): array {

        $modules_count    = $this->modAdmin->tableModules->getRowsByActive()->count();
        $count_users      = $this->modAdmin->tableUsers->getCount();
        $count_active_day = $this->modAdmin->tableUsersSession->getCountActive(new \DateTime(date('Y-m-d 00:00:00')));
        $count_active_now = $this->modAdmin->tableUsersSession->getCountActive(new \DateTime('-5 min'));

        $model = new Model();

        return [
            'sys'    => $model->getSystem(),
            'php'    => $model->getPhpInfo(),
            'db'     => $model->getDbInfo(),
            'disks'  => $model->getDisksInfo(),
            'net'    => $model->getNetworkInfo(),
            'common' => [
                'version'             => $this->getSystemVersion(),
                'countModules'        => $modules_count,
                'countUsers'          => $count_users,
                'countUsersActiveDay' => $count_active_day,
                'countUsersActiveNow' => $count_active_now,
                'cacheType'           => $this->config?->system?->cache?->adapter ?: '-',
            ],
        ];
    }


    /**
     * @return string[]
     * @throws \Laminas\Cache\Exception\ExceptionInterface
     */
    public function clearCache(): array {

        $this->cache->clear();

        return [ 'status' => 'success' ];
    }


    /**
     * @return string
     */
    public function getPhpInfo(): string {

        return (new SysInfo\PhpInfo())->getPhpinfo();
    }


    /**
     * @return array
     * @throws Table\Exception
     */
    public function getDbConnections(): array {

        $table = new Table\Data();
        $table->setPageCount(0);

        $sort = $this->request->getQuery('sort');

        if ($sort && is_array($sort)) {
            $table->setSort($sort, [
                'Id'    => 'Id',
                'User'  => 'User',
                'Host'  => 'Host',
                'db'    => 'db',
                'Time'  => 'Time',
                'State' => 'State',
                'Info'  => 'Info',
            ]);
        }

        $connections = (new SysInfo\Database())->getConnections();

        $table->setData($connections);

        return $table->getResult();
    }


    /**
     * @return array
     * @throws Exception
     */
    public function getDbVariables(): array {

        $table = new Table\Data();
        $table->setPageCount(0);

        $sort = $this->request->getQuery('sort');

        if ($sort && is_array($sort)) {
            $table->setSort($sort);
        }


        $search = $this->request->getQuery('search');

        if ($search && is_array($search)) {
            $table->setSearch($search, [
                'search' => (new Search\Text()),
            ]);
        }


        $variables = (new SysInfo\Database())->getVariables();
        foreach ($variables as $key => $variable) {
            $variables[$key]['search'] = "{$variable['name']}|{$variable['value']}";
        }

        $variables = Tools::multisort($variables, ['name' => 'asc' ]);

        $table->setData($variables);
        return $table->getResult();
    }


    /**
     * @return array
     * @throws Exception
     */
    public function getSystemProcessRecords(): array {

        $table = new Table\Data();
        $table->setPageCount(0);

        $sort = $this->request->getQuery('sort');

        if ($sort && is_array($sort)) {
            $table->setSort($sort);
        }


        $search = $this->request->getQuery('search');

        if ($search && is_array($search)) {
            $table->setSearch($search, [
                'command' => (new Search\Text()),
            ]);
        }


        $connections = (new SysInfo\Server())->getProcessList();
        $connections = Tools::multisort($connections, [
            'cpu' => 'desc'
        ]);

        $table->setData($connections);

        return $table->getResult();
    }
}