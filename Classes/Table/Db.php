<?php
namespace Rowan\Classes\Table;
use Rowan\Classes;
use Rowan\Classes\Request;
use CoreUI\Table;
use CoreUI\Table\Exception;


/**
 * Адаптер данных для CoreUI Table (PostgreSQL)
 */
class Db extends Table\Postgres {


    /**
     * @param Request|null $request
     * @throws Exception
     * @throws \Rowan\Exceptions\DbException
     */
    public function __construct(Request $request = null) {

        $core_db = new Classes\Db();

        parent::__construct($core_db->db->getPdo());

        if ($request) {
            $page = $request->getQuery('page') ?? 1;
            $page = is_numeric($page) ? max($page, 1) : 1;

            $page_count = $request->getQuery('count');

            if ( ! is_numeric($page_count) || $page_count < 0) {
                $page_count = 25;

            } else {
                $page_count = is_numeric($page_count) ? max($page_count, 0) : 25;
            }

            $this->setPage((int)$page, (int)$page_count);
        }
    }
}
