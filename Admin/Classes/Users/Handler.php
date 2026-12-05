<?php
namespace Rowan\Admin\Classes\Users;
use Rowan\Classes;
use Rowan\Classes\Request;
use Rowan\Classes\Response;
use Rowan\Classes\Table;
use Rowan\Classes\Tools;
use Rowan\Classes\Validator;
use Rowan\Exceptions\Exception;
use Rowan\Exceptions\HttpException;
use Rowan\Classes\Db\Dialect;
use Illuminate\Database\Eloquent\Builder;
use Laminas\Cache\Exception\ExceptionInterface;


/**
 *
 */
class Handler extends Classes\Handler {

    private string $base_url = "admin/users";

    /**
     * @return array
     * @throws \Exception
     */
    public function getPanelUsers(): array {

        $content   = [];
        $content[] = $this->getJsModule('admin', 'assets/users/js/admin.users.js');
        $content[] = (new View())->getTable();

        $panel = new \CoreUI\Panel();
        $panel->setContent($content);

        return $panel->toArray();
    }


    /**
     * @return array
     * @throws \Exception
     */
    public function getRoles(): array {

        $roles_all = $this->modAdmin->tableRoles->fetchPairs('id', 'title', function (Builder $select) {
            $select->orderBy('title');
        });

        $roles = [];

        foreach ($roles_all as $role_id => $title) {
            $roles[] = [
                'value' => $role_id,
                'text'  => $title,
            ];
        }

        return $roles;
    }


    /**
     * Сохранение пользователя
     * @param int $user_id
     * @return Response
     * @throws HttpException
     * @throws Exception
     * @throws \SodiumException
     * @throws \Throwable
     */
	public function saveUser(int $user_id): Response {

        $this->checkHttpMethod('put');
        $this->checkVersion($this->modAdmin->tableUsers, $user_id);

        $validator = new Validator([
            'email'       => ['email',                        $this->_('Email')],
            'role_id'     => ['req,int(1-)',                  $this->_('Роль')],
            'pass'        => ['string(4-)',                   $this->_('Пароль')],
            'fname'       => ['string(0-255)',                $this->_('Имя')],
            'lname'       => ['string(0-255)',                $this->_('Фамилия')],
            'mname'       => ['string(0-255)',                $this->_('Отчество')],
            'is_admin'    => ['int',                          $this->_('Администратор')],
            'is_active'   => ['int',                          $this->_('Активен')],
            'avatar_type' => ['string(none|generate|upload)', $this->_('Аватар')],
        ]);


        $controls = $this->request->getJsonContent() ?? [];
        $controls = $this->clearData($controls);

        $files = null;

        if (isset($controls['avatar'])) {
            $files = $controls['avatar'];
            unset($controls['avatar']);
        }

        if ($errors = $validator->validate($controls)) {
            return $this->getResponseError($errors);
        }

        if ( ! empty($controls['email']) &&
             ! $this->modAdmin->tableUsers->isUniqueEmail($controls['email'], $user_id)
        ) {
            throw new HttpException(400, $this->_("Пользователь с таким email уже существует."));
        }

        if ( ! empty($controls['pass'])) {
            $controls['pass'] = Tools::passSalt($controls['pass']);

        } elseif (isset($controls['pass'])) {
            unset($controls['pass']);
        }


        $this->db->beginTransaction();
        try {
            $this->modAdmin->modelUsers->update($user_id, $controls);

            if ($controls['avatar_type'] != 'upload') {
                $files = [];
            }

            $this->saveFiles($this->modAdmin->tableUsersFiles, $user_id, $files, 'avatar');

            if ($controls['avatar_type'] == 'generate') {
                $user = $this->modAdmin->tableUsers->getRowById($user_id);
                (new Files())->generateAvatar($user);
            }

            $this->db->commit();

        } catch (\Exception $e) {
            $this->db->rollback();
            throw $e;
        }

        return $this->getResponseSuccess([
            'id' => $user_id
        ]);
    }


    /**
     * Сохранение пользователя
     * @return Response
     * @throws HttpException
     * @throws Exception
     */
	public function saveUserNew(): Response {

        $this->checkHttpMethod(['post']);

        $validator = new Classes\Validator([
            'login'        => ['req,string(1-255),chars(alphanumeric|_|\\)', $this->_('Логин')],
            'email'        => ['email',                                      $this->_('Email')],
            'role_id'      => ['req,int(1-)',                                $this->_('Роль')],
            'pass'         => ['req,string(4-)',                             $this->_('Пароль')],
            'fname'        => ['string(0-255)',                              $this->_('Имя')],
            'lname'        => ['string(0-255)',                              $this->_('Фамилия')],
            'mname'        => ['string(0-255)',                              $this->_('Отчество')],
            'is_admin'     => ['int',                                        $this->_('Администратор')],
            'is_active'    => ['int',                                        $this->_('Активен')],
            'avatar_type'  => ['string(none|generate|upload)',               $this->_('Аватар')],
        ]);

        $controls = $this->request->getJsonContent() ?? [];
        $controls = $this->clearData($controls);


        $files = null;

        if (isset($controls['avatar'])) {
            $files = $controls['avatar'];
            unset($controls['avatar']);
        }

        if ($errors = $validator->validate($controls)) {
            return $this->getResponseError($errors);
        }

        if ( ! $this->modAdmin->tableUsers->isUniqueLogin($controls['login'])) {
            throw new HttpException(400, $this->_("Пользователь с таким логином уже существует"));
        }

        if ( ! empty($controls['email']) &&
             ! $this->modAdmin->tableUsers->isUniqueEmail($controls['email'])
        ) {
            throw new HttpException(400, $this->_("Пользователь с таким email уже существует"));
        }

        $controls['pass'] = Tools::passSalt($controls['pass']);

        $this->db->beginTransaction();
        try {
            $user_id = $this->modAdmin->modelUsers->create($controls);

            if ($controls['avatar_type'] == 'upload') {
                $this->saveFiles($this->modAdmin->tableUsersFiles, $user_id, $files, 'avatar');

            } elseif ($controls['avatar_type'] == 'generate') {
                $user = $this->modAdmin->tableUsers->getRowById($user_id);
                (new Files())->generateAvatar($user);
            }

            $this->db->commit();

        } catch (\Exception $e) {
            $this->db->rollback();
            throw $e;
        }

        return $this->getResponseSuccess([
            'id' => $user_id
        ]);
    }


    /**
     * Изменение активности для пользователя
     * @param int     $user_id
     * @return Response
     * @throws Exception
     * @throws \Rowan\Exceptions\DbException
     * @throws HttpException
     */
    public function switchUserActive(int $user_id): Response {

        $this->checkHttpMethod('patch');
        $controls = $this->request->getJsonContent();

        if ( ! in_array($controls['checked'], ['1', '0'])) {
            throw new HttpException(400, $this->_("Некорректные данные запроса"));
        }

        $user = $this->modAdmin->tableUsers->getRowById($user_id);

        if (empty($user)) {
            throw new HttpException(400, $this->_("Указанный пользователь не найден"));
        }

        $user->is_active = $controls['checked'] == '1';
        $user->save();

        return $this->getResponseSuccess([
            'status' => 'success'
        ]);
    }


    /**
     * Изменение активности для сессии пользователя
     * @param int $session_id
     * @return Response
     * @throws Exception
     * @throws HttpException
     */
    public function switchUserSession(int $session_id): Response {

        $this->checkHttpMethod('patch');
        $controls = $this->request->getJsonContent();

        if ( ! in_array($controls['checked'], ['1', '0'])) {
            throw new HttpException(400, $this->_("Некорректные данные запроса"));
        }

        $user_session = $this->modAdmin->tableUsersSession->getRowById($session_id);

        if (empty($user_session)) {
            throw new HttpException(400, $this->_("Указанный пользователь не найден"));
        }

        $user_session->is_active = $controls['checked'] == '1';
        $user_session->save();

        return $this->getResponseSuccess([
            'status' => 'success'
        ]);
    }


    /**
     * Изменение активности для пользователя
     * @param int     $user_id
     * @return Response
     * @throws Exception
     * @throws \Rowan\Exceptions\DbException
     * @throws HttpException
     */
    public function getAvatarDownload(int $user_id): Response {

        $file = $this->modAdmin->tableUsersFiles->getRowsByUser($user_id);

        if ( ! $file) {
            throw new HttpException(404, $this->_('Указанный файл не найден'), 'file_not_found');
        }

        return $this->getFileDownload($file);
    }


    /**
     * Удаление пользователей
     * @return Response
     * @throws Exception
     * @throws HttpException
     */
    public function deleteUsers(): Response {

        $this->checkHttpMethod('delete');

        $controls = $this->request->getJsonContent();

        if (empty($controls['id'])) {
            throw new HttpException(400, $this->_("Не указаны пользователи"));
        }

        if ( ! is_array($controls['id'])) {
            throw new HttpException(400, $this->_("Некорректный список пользователей"));
        }

        foreach ($controls['id'] as $user_id) {
            if ( ! empty($user_id) && is_numeric($user_id)) {
                $this->modAdmin->tableUsers->getRowById((int)$user_id)?->delete();
            }
        }

        return $this->getResponseSuccess([
            'status' => 'success'
        ]);
    }


    /**
     * Данные для таблицы
     * @return Response
     * @throws \CoreUI\Table\Exception
     */
    public function getRecordsUsers(): Response {

        $table = new Table\Db($this->request);
        $sort  = $this->request->getQuery('sort');

        if ($sort && is_array($sort)) {
            $table->setSort($sort, [
                'avatar'          => 'u.avatar',
                'login'           => 'u.login',
                'name'            => "CONCAT_WS(' ', u.lname, u.fname, u.mname)",
                'email'           => 'u.email',
                'role_title'      => 'r.title',
                'active_sessions' => '(SELECT COUNT(1) FROM core_users_sessions AS us WHERE u.id = us.user_id AND us.is_active IS TRUE AND us.date_expired > NOW())',
                'date_activity'   => '(SELECT us.date_last_activity FROM core_users_sessions AS us WHERE u.id = us.user_id ORDER BY date_last_activity DESC LIMIT 1)',
                'created_at'      => 'u.created_at',
                'is_active'       => "u.is_active IS TRUE",
                'is_admin'        => 'u.is_admin',
            ]);
        }


        $search = $this->request->getQuery('search');

        if ($search && is_array($search)) {
            $table->setSearch($search, [
                'login'           => $table->getSearchLike()->setField('u.login'),
                'email'           => $table->getSearchLike()->setField('u.email'),
                'name'            => $table->getSearchLike()->setField("name"),
                'role'            => $table->getSearchEqual()->setField('u.role_id'),
                'created_at'      => $table->getSearchBetween()->setField('u.created_at'),
                'date_activity'   => $table->getSearchBetween()->setField('(SELECT us.date_last_activity FROM core_users_sessions AS us WHERE u.id = us.user_id ORDER BY date_last_activity DESC LIMIT 1)'),
                'active_sessions' => $table->getSearchBetween()->setField('(SELECT COUNT(1) FROM core_users_sessions AS us WHERE u.id = us.user_id AND us.is_active IS TRUE AND us.date_expired > NOW())'),
                'is_admin'        => $table->getSearchIn()->setField('u.is_admin IS TRUE'),
                'is_active'       => $table->getSearchIn()->setField('u.is_active IS TRUE'),
            ]);
        }

        $table->setQuery("
            SELECT u.id,
                   u.login,
                   u.email,
                   u.name,
                   u.is_active,
                   u.is_admin,
                   u.created_at,
                   r.title AS role_title,
                   
                   (SELECT COUNT(1) 
                    FROM core_users_sessions AS us 
                    WHERE u.id = us.user_id 
                      AND us.is_active IS TRUE 
                      AND us.date_expired > NOW()) AS active_sessions,
                   
                   (SELECT us.date_last_activity 
                    FROM core_users_sessions AS us 
                    WHERE u.id = us.user_id 
                    ORDER BY date_last_activity DESC 
                    LIMIT 1) AS date_activity

            FROM core_users AS u
                LEFT JOIN core_roles AS r ON u.role_id = r.id
            ORDER BY u.is_active DESC,
                     u.login
        ");

        $records = $table->fetchRecords();

        foreach ($records as $record) {

            $record->login    = ['content' => $record->login, 'url' => "#/admin/users/{$record->id}"];
            $record->avatar   = "sys/user/{$record->id}/avatar";
            $record->is_admin = $record->is_admin
                ? [ 'type' => 'danger', 'text' => $this->_('Да') ]
                : [ 'type' => 'none',   'text' => $this->_('Нет') ];

            $record->active_sessions = $record->active_sessions ?: 0;

            $record->login_user  = [
                'content' => 'Войти',
                'attr'    => ['class' => 'btn btn-sm btn-secondary'],
                'onClick' => "adminUsers.loginUser('{$record->id}');",
            ];
        }

        return $this->getResponseSuccess($table->getResult());
    }


    /**
     * Данные для таблицы сессий
     * @param int $user_id
     * @return Response
     * @throws \CoreUI\Table\Exception
     */
    public function getRecordsSessions(int $user_id): Response {

        $table = new Table\Db($this->request);
        $sort  = $this->request->getQuery('sort');

        if ($sort && is_array($sort)) {
            $table->setSort($sort, [
                'client_ip'          => 'us.client_ip',
                'agent'              => 'IF(us.agent_title IS NOT NULL, us.agent_title, us.agent_name)',
                'count_requests'     => "us.count_requests",
                'date_last_activity' => 'us.date_last_activity',
                'date_expired'       => 'us.date_expired',
                'is_active'          => 'us.is_active',
                'place'              => "CONCAT_WS(' ', us.country_name, us.country_code, us.region, us.city)",
            ]);
        }


        $search = $this->request->getQuery('search');

        if ($search && is_array($search)) {
            $table->setSearch($search, [
                'search'             => $table->getSearchLike()->setField("CONCAT_WS('|', CONCAT_WS(' ', us.country_name, us.country_code, us.region, us.city), IF(us.agent_title IS NOT NULL, us.agent_title, us.agent_name), us.client_ip)"),
                'place'              => $table->getSearchLike()->setField("CONCAT_WS(' ', us.country_name, us.country_code, us.region, us.city)"),
                'agent'              => $table->getSearchLike()->setField('IF(us.agent_title IS NOT NULL, us.agent_title, us.agent_name)'),
                'client_ip'          => $table->getSearchLike()->setField("us.client_ip"),
                'date_last_activity' => $table->getSearchBetween()->setField("us.date_last_activity"),
                'date_expired'       => $table->getSearchBetween()->setField("us.date_expired"),
                'count_requests'     => $table->getSearchBetween()->setField("us.count_requests"),
                'is_active'          => $table->getSearchCustom()->setField('us.is_active IS TRUE AND us.date_expired > NOW()'),
            ]);
        }

        $table->setQuery("
            SELECT us.id,
                   us.user_id,
                   us.client_ip,
                   IF(us.agent_title IS NOT NULL, us.agent_title, us.agent_name) AS agent,
                   us.count_requests,
                   us.date_last_activity,
                   us.date_expired,
                   us.created_at,
                   us.is_active,
                   CONCAT_WS(' ', us.country_name, us.country_code, us.region, us.city) AS place
            FROM core_users_sessions AS us
            WHERE us.user_id = ?
            ORDER BY date_expired DESC
        ", [
            $user_id
        ]);

        $records = $table->fetchRecords();
        $now     = date('Y-m-d H:i:s');

        foreach ($records as $record) {

            if ($record->date_expired) {
                if ($record->date_expired < $now) {
                    $record->date_expired = date('d.m.Y H:i:s', strtotime($record->date_expired));
                    $record->date_expired = "<span class=\"text-danger\">{$record->date_expired}</span>";

                } else {
                    $record->date_expired = date('d.m.Y H:i:s', strtotime($record->date_expired));
                }
            }
        }

        return $this->getResponseSuccess($table->getResult());
    }


    /**
     * @param int $user_id
     * @param string|null $tab
     * @return array
     * @throws Exception
     * @throws HttpException
     * @throws \Exception
     */
    public function getPanelUser(int $user_id, string $tab = null): array {

        $breadcrumb = new \CoreUI\Breadcrumb();
        $breadcrumb->addItem($this->_('Пользователи'), "#/{$this->base_url}");
        $breadcrumb->addItem($this->_('Пользователь'));

        $result   = [];
        $result[] = $breadcrumb->toArray();

        $panel = new \CoreUI\Panel();
        $panel->setContentFit($panel::FIT_MIN);
        $panel->setTabsType($panel::TABS_TYPE_UNDERLINE);

        if ($user_id > 0) {
            $user = $this->modAdmin->tableUsers->getRowById($user_id);

            if (empty($user)) {
                throw new HttpException(404, $this->_('Указанный пользователь не найден'));
            }

            $name   = trim("{$user->lname} {$user->fname} {$user->mname}");
            $avatar = "<img src=\"sys/user/{$user->id}/avatar\" style=\"width: 32px;height: 32px\" class=\"rounded-circle border border-secondary-subtle\"> ";
            $panel->setTitle($avatar . ($name ?: $user->login));


            $sessions_count = $this->modAdmin->tableUsersSession->getCountUser($user_id);

            $panel->addTab($this->_('Пользователь'), 'user')
                ->setUrlWindow("#/{$this->base_url}/{$user_id}/user")
                ->setUrlContent("{$this->base_url}/{$user_id}/user/form");

            $panel->addTab($this->_('Сессии'), 'sessions')
                ->setUrlWindow("#/{$this->base_url}/{$user_id}/sessions")
                ->setUrlContent("{$this->base_url}/{$user_id}/sessions/table")
                ->setCount($sessions_count);

            $panel->setActiveTab($tab ?: 'user');

            switch ($tab) {
                case 'user':
                default:
                    $content[] = $this->getUserForm($user_id);
                    break;

                case 'sessions':
                    $content[] = $this->getUserSessions($user_id);
                    break;
            }

        } else {
            $panel->setTitle($this->_('Добавление пользователя'));
            $content[] = (new View())->getFormNew();
        }

        $panel->setContent($content);
        $result[] = $panel->toArray();

        return $result;
    }


    /**
     * @param int $user_id
     * @return array
     * @throws HttpException
     * @throws Exception
     */
    public function getUserForm(int $user_id): array {

        $user = $this->modAdmin->tableUsers->getRowById($user_id);

        if (empty($user)) {
            throw new HttpException(404, $this->_('Указанный пользователь не найден'));
        }

        return (new View())->getForm($user);
    }


    /**
     * @param int $user_id
     * @return array
     * @throws HttpException
     * @throws Exception
     */
    public function getUser(int $user_id): array {

        $user = $this->modAdmin->tableUsers->getRowById($user_id);

        if (empty($user)) {
            throw new HttpException(404, $this->_('Указанный пользователь не найден'));
        }

        $control = $this->modAdmin->tableControls->createRow(
            $this->modAdmin->tableUsers->getTable(),
            (string)$user_id,
            ! $this->isReadOnlyDb()
        );


        $avatar = null;

        if ($user->avatar_type == 'upload') {
            $avatar = $this->getFiles($this->modAdmin->tableUsersFiles, $user->id, 'avatar', function (array $file) use ($user) {
                $file['urlPreview']  = "/sys/user/{$user->id}/avatar";
                $file['urlDownload'] = "/{$this->base_url}/{$user->id}/avatar/download";

                return $file;
            });
        }


        return [
            'id'          => $user->id,
            'is_admin'    => $user->is_admin,
            'login'       => $user->login,
            'email'       => $user->email,
            'role_id'     => $user->role_id,
            'name'        => $user->name,
            'lname'       => $user->lname,
            'fname'       => $user->fname,
            'mname'       => $user->mname,
            'avatar_type' => $user->avatar_type,
            'avatar'      => $avatar,
            'is_active'   => $user->is_active,
            '_meta'       => [
                'version'     => $control->version,
                'roles'       => $this->modAdmin->tableRoles->fetchPairs('id', 'title'),
                'size_limit'  => Tools::getUploadMaxFileSize(),
            ]
        ];
    }


    /**
     * @param int $user_id
     * @return array
     * @throws HttpException
     * @throws Exception
     */
    public function getUserShort(int $user_id): array {

        $user = $this->modAdmin->tableUsers->getRowById($user_id);

        if (empty($user)) {
            throw new HttpException(404, $this->_('Указанный пользователь не найден'));
        }


        return [
            'id'    => $user->id,
            'login' => $user->login,
            'email' => $user->email,
            'name'  => $user->name,
        ];
    }


    /**
     * @param int $user_id
     * @return array
     * @throws HttpException
     * @throws Exception
     */
    public function getUserSessions(int $user_id): array {

        $user = $this->modAdmin->tableUsers->getRowById($user_id);

        if (empty($user)) {
            throw new HttpException(404, $this->_('Указанный пользователь не найден'));
        }

        return (new View())->getTableSessions($user);
    }


    /**
     * Вход под другим пользователем
     * @return Response
     * @throws HttpException
     */
    public function loginUser(): Response {

        $user_id = $this->request->getPost()['user_id'] ?? '';

        if (empty($user_id)) {
            throw new HttpException(400, $this->_('Не задан id пользователя'), 'user_id_not_found');
        }

        $user = $this->modAdmin->tableUsers->getRowById($user_id);

        if (empty($user)) {
            throw new HttpException(400, $this->_('Указанный пользователь не найден'), 'user_not_found');
        }

        $session_id = $this->auth->getSessionId();
        $session    = $this->modAdmin->tableUsersSession->getRowById($session_id);

        $session->user_id = $user->id;
        $session->save();

        return $this->getResponseSuccess([
            'status' => 'success'
        ]);
    }
}