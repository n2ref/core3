<?php
namespace Rowan\Sys;
use Random\RandomException;
use Rowan\Admin\Tables\Users;
use Rowan\Classes\Ipdb;
use Rowan\Classes\Common;
use Rowan\Classes\Config;
use Rowan\Classes\Email;
use Rowan\Classes\Registry;
use Rowan\Classes\Request;
use Rowan\Classes\Response;
use Rowan\Classes\Tools;
use Rowan\Classes\Validator;
use Rowan\Exceptions\DbException;
use Rowan\Exceptions\Exception;
use Rowan\Exceptions\HttpException;
use Gumlet\ImageResize;
use Gumlet\ImageResizeException;
use Illuminate\Database\Query\Expression;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;


/**
 *
 */
class Handler extends Common {

    private Request $request;

    /**
     * @param Request $request
     */
    public function __construct(Request $request) {
        parent::__construct();
        $this->request = $request;
    }


    /**
     * Авторизация по логину или email
     * @return array
     * @throws Exception
     * @throws HttpException
     * @throws \Exception
     */
    public function login(): array {

        $params = $this->request->getJsonContent();

        $fields = [
            'login'    => 'req,string',
            'password' => 'req,string',
            'fp'       => 'req,string',
        ];

        if ($errors = Validator::validateFields($fields, $params)) {
            throw new HttpException(400, current($errors), 'invalid_param');
        }

        $user = $this->modAdmin->tableUsers->getRowByLoginEmail($params['login']);

        if ( ! $user) {
            throw new HttpException(400, $this->_('Пользователя с таким логином нет'), 'login_not_found');
        }

        if (! $user->is_active) {
            throw new HttpException(400, $this->_('Этот пользователь деактивирован'), 'user_inactive');
        }

        if (!password_verify($params['password'], $user->pass)) {
            throw new HttpException(400, $this->_('Неверный пароль'), 'pass_incorrect');
        }

        $agent_title = null;

        if ( ! empty($_SERVER['HTTP_USER_AGENT'])) {
            $browser         = new \Wolfcast\BrowserDetection($_SERVER['HTTP_USER_AGENT']);
            $platform        = $browser->getPlatformVersion();
            $browser_name    = $browser->getName();
            $browser_version = $browser->getVersion();

            $agent_title = "{$platform} {$browser_name} {$browser_version}";
        }

        $session = [
            'user_id'            => $user->id,
            'fingerprint'        => $params['fp'],
            'client_ip'          => $_SERVER['REMOTE_ADDR'] ?? '',
            'agent_name'         => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'agent_title'        => $agent_title,
            'date_last_activity' => new Expression('NOW()'),
        ];

        $ip_info = $this->getIpInfo($session['client_ip']);

        if ($ip_info) {
            if ( ! empty($ip_info['country_name'])) { $session['country_name'] = $ip_info['country_name']; }
            if ( ! empty($ip_info['country_code'])) { $session['country_code'] = $ip_info['country_code']; }
            if ( ! empty($ip_info['region_name']))  { $session['region']       = $ip_info['region_name']; }
            if ( ! empty($ip_info['city_name']))    { $session['city']         = $ip_info['city_name']; }
            if ( ! empty($ip_info['lat']))          { $session['lat']          = $ip_info['lat']; }
            if ( ! empty($ip_info['lng']))          { $session['lng']          = $ip_info['lng']; }
        }

        if ($this->isReadOnlyDb()) {
            // В режиме "только чтение" сессия не создается, в качестве sid используется id пользователя
            $session_id = (int)$user->id;

            $refresh_token = $this->getRefreshToken($user->login, $session_id);
            $access_token  = $this->getAccessToken($user->login, $session_id);

        } else {
            $user_session = $this->modAdmin->tableUsersSession->create($session);
            $user_session->token_hash;

            $refresh_token = $this->getRefreshToken($user->login, $user_session->id);
            $access_token  = $this->getAccessToken($user->login, $user_session->id);

            $user_session->token_hash   = crc32($refresh_token->toString());
            $user_session->date_expired = $refresh_token->dateExpired()->format('Y-m-d H:i:s');
            $user_session->save();
        }


        return [
            'refresh_token' => $refresh_token->toString(),
            'access_token'  => $access_token->toString(),
        ];
    }


    /**
     * Выход из системы
     * @return array
     * @throws HttpException
     */
    public function logout(): array {

        if ($this->auth) {
            $session            = $this->modAdmin->tableUsersSession->getRowById($this->auth->getSessionId());
            $session->is_active = false;
            $session->save();
        }

        return [];
    }


    /**
     * Обновление токенов
     * @return array
     * @throws ContainerExceptionInterface
     * @throws HttpException
     * @throws NotFoundExceptionInterface
     * @throws Exception
     * @throws \Exception
     */
    public function refreshToken(): array {

        $params = $this->request->getJsonContent();
        $fields = [
            'refresh_token' => 'req,string',
            'fp'            => 'req,string',
        ];

        if ($errors = Validator::validateFields($fields, $params)) {
            throw new HttpException(400, current($errors), 'invalid_param');
        }


        $sign      = $this->config?->system?->auth?->token_sign ?: 'gyctmn34ycrr0471yc4r';
        $algorithm = $this->config?->system?->auth?->algorithm ?: 'HS256';

        try {
            $decoded    = Token::decode($params['refresh_token'], $sign, $algorithm);
            $session_id = $decoded['sid'] ?? 0;
            $token_iss  = $decoded['iss'] ?? 0;
            $token_exp  = $decoded['exp'] ?? 0;

        } catch (\Exception $e) {
            throw new HttpException(403, $this->_('Токен не прошел валидацию'), 'token_invalid');
        }

        if (empty($session_id) || ! is_numeric($session_id)) {
            throw new HttpException(403, $this->_('Некорректный токен'), 'token_incorrect');
        }

        if ($token_exp < time() ||
            $token_iss != $_SERVER['SERVER_NAME']
        ) {
            throw new HttpException(403, $this->_('Эта сессия больше не активна. Войдите заново'), 'session_inactive');
        }



        if ($this->isReadOnlyDb()) {
            // В режиме "только чтение" sid в токене является id пользователя
            $user = $this->modAdmin->tableUsers->getRowById((int)$session_id);

            if (empty($user)) {
                throw new HttpException(403, $this->_('Пользователь не найден'), 'session_user_not_found');
            }

            return [
                'refresh_token' => $this->getRefreshToken($user->login, (int)$session_id)->toString(),
                'access_token'  => $this->getAccessToken($user->login, (int)$session_id)->toString(),
            ];
        }



        $session = $this->modAdmin->tableUsersSession->getRowById($session_id);

        if (empty($session)) {
            throw new HttpException(403, $this->_('Сессия не найдена'), 'session_not_found');
        }

        if ($session->fingerprint != $params['fp']) {
            $this->log->warning($this->_('Некорректный отпечаток системы'), ['session' => $session->toArray(), 'params' => $params]);
            throw new HttpException(403, $this->_('Некорректный отпечаток системы'), 'fingerprint_invalid');
        }

        if ($session->token_hash != crc32($params['refresh_token'])) {
            $this->log->warning($this->_('Некорректный токен'), ['session' => $session->toArray(), 'params' => $params]);
            throw new HttpException(403, $this->_('Токен не активен'), 'token_invalid');
        }

        if ( ! $session->is_active || $session->date_expired < date('Y-m-d H:i:s')) {
            throw new HttpException(403, $this->_('Эта сессия больше не активна. Войдите заново'), 'session_inactive');
        }


        $user = $this->modAdmin->tableUsers->getRowById($session->user_id);

        if (empty($user)) {
            throw new HttpException(403, $this->_('Пользователь не найден'), 'session_user_not_found');
        }

        $refresh_token = $this->getRefreshToken($user->login, $session_id);
        $access_token  = $this->getAccessToken($user->login, $session_id);

        $session->client_ip    = $_SERVER['REMOTE_ADDR'] ?? null;
        $session->agent_name   = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $session->token_hash   = crc32($refresh_token->toString());
        $session->date_expired = $refresh_token->dateExpired()->format('Y-m-d H:i:s');
        $session->save();



        return [
            'refresh_token' => $refresh_token->toString(),
            'access_token'  => $access_token->toString(),
        ];
    }


    /**
     * Завершение регистрации по email: проверка кода, активация пользователя и выдача токенов.
     * @return array
     * @throws HttpException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws Exception
     */
    public function registrationEmail(): array {

        $this->checkRegistrationEnabled();

        $params = $this->request->getJsonContent();

        $fields = [
            'email'    => 'req,string(1-255),email',
            'login'    => 'string(1-255)',
            'name'     => 'string(1-255)',
            'lname'    => 'string(1-255)',
            'fname'    => 'string(1-255)',
            'mname'    => 'string(1-255)',
            'code'     => 'req,string(1-16)',
            'password' => 'req,string(4-255)',
            'fp'       => 'req,string(1-255)',
        ];

        if ($errors = (new Validator($fields))->validate($params, false)) {
            throw new HttpException(400, current($errors), 'invalid_param');
        }

        if ($this->isReadOnlyDb()) {
            throw new HttpException(403, $this->_('Регистрация недоступна в режиме только чтения'), 'readonly');
        }

        $email = trim((string)$params['email']);
        $code  = trim((string)$params['code']);

        $user = $this->modAdmin->tableUsers->getRowByEmail($email);

        if ( ! $user) {
            throw new HttpException(400, $this->_('Введите email и получите код регистрации'), 'email_not_found');
        }

        if ($user->is_active || ! empty($user->pass)) {
            throw new HttpException(400, $this->_('Пользователь с таким email уже зарегистрирован'), 'email_isset');
        }

        if ( ! $this->isUserCodeValid($user, $code)) {
            throw new HttpException(400, $this->_('Указан некорректный код, либо его действие закончилось'), 'code_incorrect');
        }

        $login      = trim((string)($params['login'] ?? ''));
        $login_auto = $login === '';

        if ($login_auto) {
            $login = $this->makeLoginFromEmail($email);
        }

        if ( ! $this->modAdmin->tableUsers->isUniqueLogin($login, (int)$user->id)) {
            if ( ! $login_auto) {
                throw new HttpException(400, $this->_('Пользователь с таким логином уже существует'), 'login_isset');
            }

            $login = $this->makeUniqueLogin($login);
        }

        $update = [
            'login'            => $login,
            'pass'             => Tools::passSalt((string)$params['password']),
            'is_active'        => true,
            'code' => null,
            'code_expired_at'  => null,
        ];

        foreach (['name', 'lname', 'fname', 'mname'] as $field) {
            if (isset($params[$field]) && is_string($params[$field]) && $params[$field] !== '') {
                $update[$field] = htmlspecialchars($params[$field], ENT_QUOTES, 'UTF-8');
            }
        }

        if (isset($update['lname']) || isset($update['fname']) || isset($update['mname'])) {
            $lname = $update['lname'] ?? (string)$user->lname;
            $fname = $update['fname'] ?? (string)$user->fname;
            $mname = $update['mname'] ?? (string)$user->mname;

            $update['name'] = trim("{$lname} {$fname} {$mname}");
        }

        $this->modAdmin->tableUsers->newQuery()
            ->where('id', (int)$user->id)
            ->update($update);

        return $this->createAuthSession((int)$user->id, $login, (string)$params['fp']);
    }


    /**
     * Проверка email и отправка проверочного кода для регистрации.
     * @return array
     * @throws HttpException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws Exception
     * @throws RandomException
     */
    public function registrationEmailCheck(): array {

        $this->checkRegistrationEnabled();

        $params = $this->request->getJsonContent();

        $fields = [
            'email' => 'req,string(1-255),email',
            'fp'    => 'string(1-255)',
        ];

        if ($errors = (new Validator($fields))->validate($params, false)) {
            throw new HttpException(400, current($errors), 'invalid_param');
        }

        if ($this->isReadOnlyDb()) {
            throw new HttpException(403, $this->_('Регистрация недоступна в режиме только чтения'), 'readonly');
        }

        $email = trim((string)$params['email']);
        $user  = $this->modAdmin->tableUsers->getRowByEmail($email);

        if ($user && ($user->is_active || ! empty($user->pass))) {
            return ['available' => false];
        }

        $code = $this->generateCode();
        $ttl  = $this->getCodeTtl('registration');

        if ( ! $user) {
            $login = $this->makeUniqueLogin($this->makeLoginFromEmail($email));

            $this->modAdmin->tableUsers->create([
                'email'           => $email,
                'login'           => $login,
                'pass'            => null,
                'is_active'       => false,
                'code'            => hash('sha256', $code),
                'code_expired_at' => date('Y-m-d H:i:s', time() + $ttl),
            ]);
        } else {
            $this->setUserCode($user, $code, $ttl);
        }

        $this->sendUserCodeEmail($email, $code, $ttl, 'registration');

        return ['available' => true];
    }


    /**
     * Запрос на восстановление пароля по email.
     * @return array
     * @throws HttpException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws Exception
     */
    public function restorePass(): array {

        $this->checkRestoreEnabled();

        $params = $this->request->getJsonContent();

        $fields = [
            'email' => 'req,string(1-255),email',
            'fp'    => 'string(1-255)',
        ];

        if ($errors = (new Validator($fields))->validate($params, false)) {
            throw new HttpException(400, current($errors), 'invalid_param');
        }

        if ($this->isReadOnlyDb()) {
            throw new HttpException(403, $this->_('Восстановление пароля недоступно в режиме только чтения'), 'readonly');
        }

        $email = trim((string)$params['email']);
        $user  = $this->modAdmin->tableUsers->getRowByEmail($email);

        if ( ! $user || ! (bool)$user->is_active || empty($user->pass)) {
            throw new HttpException(400, $this->_('Некорректные данные'), 'invalid_param');
        }

        $code = $this->generateCode();
        $ttl  = $this->getCodeTtl('restore');

        $this->setUserCode((int)$user->id, $code, $ttl);
        $this->sendUserCodeEmail($email, $code, $ttl, 'restore');

        return ['message' => $this->_('Запрос на восстановление отправлен')];
    }


    /**
     * Проверка кода и установка нового пароля.
     * @return array
     * @throws HttpException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws Exception
     */
    public function restorePassCheck(): array {

        $this->checkRestoreEnabled();

        $params   = $this->request->getJsonContent();
        $password = $params['password'] ?? $params['new_password'] ?? null;

        $fields = [
            'email'        => 'req,string(1-255),email',
            'code'         => 'req,string(1-16)',
            'password'     => 'string(4-255)',
            'new_password' => 'string(4-255)',
            'fp'           => 'string(1-255)',
        ];

        if ($errors = (new Validator($fields))->validate($params, false)) {
            throw new HttpException(400, current($errors), 'invalid_param');
        }

        if ( ! is_string($password) || $password === '') {
            throw new HttpException(400, $this->_('Не указан новый пароль'), 'invalid_param');
        }

        if ($this->isReadOnlyDb()) {
            throw new HttpException(403, $this->_('Восстановление пароля недоступно в режиме только чтения'), 'readonly');
        }

        $email = trim((string)$params['email']);
        $code  = trim((string)$params['code']);
        $user  = $this->modAdmin->tableUsers->getRowByEmail($email);

        if ( ! $user || empty($user->pass) || ! $this->isUserCodeValid($user, $code)) {
            throw new HttpException(400, $this->_('Указан некорректный код, либо его действие закончилось'), 'code_incorrect');
        }

        $this->modAdmin->tableUsers->newQuery()
            ->where('id', (int)$user->id)
            ->update([
                'pass'             => Tools::passSalt($password),
                'code' => null,
                'code_expired_at'  => null,
            ]);

        $this->modAdmin->tableUsersSession->newQuery()
            ->where('user_id', (int)$user->id)
            ->update(['is_active' => false]);

        return ['message' => $this->_('Пароль успешно изменён')];
    }


    /**
     * Получение ошибок от пользовательского клиента
     * @return Response
     * @throws Exception|\Monolog\Handler\MissingExtensionException
     */
    public function logError(): Response {

        $this->checkAuth();

        if ($this->config?->system?->log?->file &&
            $this->config?->system?->log?->dir &&
            is_string($this->config?->system?->log?->file) &&
            is_string($this->config?->system?->log?->dir)
        ) {
            $errors = $this->request->getJsonContent();

            if ($errors) {
                $i     = 1;
                $limit = 100;
                foreach ($errors as $error) {
                    if ($i >= $limit) {
                        break;
                    }

                    if ( ! empty($error['url']) && is_string($error['url']) && mb_strlen($error['url']) > 255) {
                        $error['url'] = mb_substr($error['url'], 0, 255);
                    }

                    $level = 'error';

                    if ( ! empty($error['level']) && is_string($error['level'])) {
                        $level = match ($error['level']) {
                            'warning' => 'warning',
                            'info'    => 'info',
                            default   => 'error',
                        };
                    }

                    $this->log->file($this->config->system->log->file)->{$level}('js error', [
                        'login'  => $this->auth->getUserLogin(),
                        'url'    => $error['url'] ?? null,
                        'error'  => $error['error'] ?? null,
                        'client' => $error['client'] ?? null,
                    ]);

                    $i++;
                }
            }
        }



        return Response::httpCode(200);
    }


    /**
     * Получение файла аватара
     * @param int     $user_id
     * @return Response
     * @throws Exception
     * @throws HttpException
     * @throws ImageResizeException
     */
    public function getUserAvatar(int $user_id): Response {

        if ( ! $user_id) {
            throw new HttpException(400, $this->_('Не указан id пользователя'), 'empty_user_id');
        }

        $user = $this->modAdmin->tableUsers->getRowById($user_id);

        if ( ! $user) {
            throw new HttpException(400, $this->_('Указанный пользователь не найден'), 'user_not_found');
        }

        if ($user->avatar_type === 'none') {
            return $this->getAvatarDefault();

        } else {
            return $this->getAvatarUser($user_id);
        }
    }


    /**
     * Данные о содержимом личного кабинета
     * @return array
     * @throws HttpException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws Exception
     */
    public function getCabinet(): array {

        $this->checkAuth();

        $modules = $this->getModules();
        $user_id = $this->auth->getUserId();

        return [
            'user'    => [
                'id'     => $user_id,
                'name'   => $this->auth->getUserName(),
                'login'  => $this->auth->getUserLogin(),
                'avatar' => "sys/user/{$user_id}/avatar",
            ],
            'system'  => [
                'name' => $this->config?->system?->name ?: '',
                'conf' => $this->getConf(),
            ],
            'modules' => $modules
        ];
    }


    /**
     * Отправка настроек
     * @return array
     */
    public function getConf(): array {

        return [
            'name'        => $this->config?->system?->name,
            'logo'        => $this->config?->system?->logo,
            'lang'        => $this->config?->system?->lang,
            'theme'       => $this->config?->system?->theme?->toArray(),
            'is_readonly' => $this->isReadOnlyDb(),
        ];
    }


    /**
     * Домашняя страница
     * @return array
     * @throws HttpException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Exception
     */
    public function getHome(): mixed {

        $this->checkAuth();

        $location        = "{$this->config->system->root}/mod/home";
        $controller_file = "{$location}/Controller.php";

        if ( ! file_exists($controller_file)) {
            throw new HttpException(500, $this->_("Модуль \"%s\" сломан. Не найден файл контроллера.", ['home']), 'broken');
        }

        $autoload_file = "{$location}/vendor/autoload.php";

        if (file_exists($autoload_file)) {
            require_once $autoload_file;
        }

        require_once $controller_file;

        $module_class_name = "\\Rowan\\Mod\\Home\\Controller";

        if ( ! class_exists($module_class_name)) {
            throw new HttpException(500, $this->_("Модуль \"%s\" сломан. Не найден класс контроллера", ['home']), 'broken');
        }

        $controller = new $module_class_name();

        if ( ! method_exists($controller, 'init')) {
            throw new HttpException(500, $this->_("Модуль \"%s\" сломан. Не найден метод init", ['home']), 'broken');
        }

        return $controller->init();
    }


    /**
     * Данные о разделе модуля
     * @param string  $module_name
     * @return mixed
     * @throws ExceptionInterface
     * @throws HttpException
     */
    public function getModInit(string $module_name): mixed {

        $this->checkAuth();

        if ( ! $this->auth->isAllowed($module_name)) {
            throw new HttpException(403, $this->_("У вас нет доступа к модулю %s", [$module_name]), 'forbidden');
        }

        $controller = $this->getModuleController($module_name);

        if ( ! is_callable([$controller, "init"])) {
            throw new HttpException(404, $this->_("Не найден метод init"), 'broken_section');
        }

        return $controller->init($this->request);
    }


    /**
     * Данные о разделе модуля
     * @param string  $module_name
     * @param string  $section_name
     * @return mixed
     * @throws ExceptionInterface
     * @throws HttpException
     */
    public function getModSection(string $module_name, string $section_name): mixed {

        $this->checkAuth();

        if ( ! $this->auth->isAllowed($module_name)) {
            throw new HttpException(403, $this->_("У вас нет доступа к модулю %s", [$module_name]), 'forbidden');
        }

        if ( ! $this->auth->isAllowed("{$module_name}_{$section_name}")) {
            throw new HttpException(403, $this->_("У вас нет доступа к разделу %s", [$section_name]), 'forbidden');
        }


        $section_name = ucfirst(strtolower($section_name));
        $controller   = $this->getModuleController($module_name);

        if ( ! is_callable([$controller, "section{$section_name}"])) {
            throw new HttpException(404, $this->_("Не найден метод раздела section%s", [$section_name]), 'broken_section');
        }

        Registry::set('section', strtolower($section_name));

        return $controller->{"section{$section_name}"}($this->request);
    }


    /**
     * Вызов метода для обработки данных
     * @param string  $module_name
     * @param string  $section_name
     * @param string  $method_name
     * @return array
     * @throws ContainerExceptionInterface
     * @throws DbException
     * @throws Exception
     * @throws ExceptionInterface
     * @throws HttpException
     * @throws NotFoundExceptionInterface
     * @deprecated
     */
    public function getModHandler(string $module_name, string $section_name, string $method_name): mixed {

        $this->checkAuth();

        if ( ! $this->auth->isAllowed($module_name)) {
            throw new HttpException(403, $this->_("У вас нет доступа к модулю %s!", [$module_name]), 'forbidden');
        }

        if ( ! $this->auth->isAllowed("{$module_name}_{$section_name}")) {
            throw new HttpException(403, $this->_("У вас нет доступа к разделу %s!", [$section_name]), 'forbidden');
        }

        if (strpos($method_name, '_') !== false) {
            $method_name_parts = explode('_', $method_name);
            $method_name       = implode('', array_map('ucfirst', $method_name_parts));
            $method_name       = lcfirst($method_name);
        }

        $handler = $this->getModuleHandler($module_name, $section_name);

        if ( ! is_callable([$handler, $method_name]) ||
             ! in_array($method_name, get_class_methods($handler))
        ) {
            throw new HttpException(403, $this->_("Ошибка. Не найден метод обработчика: %s", [$method_name]), 'incorrect_handler_method');
        }

        return $handler->$method_name($this->request);
    }


    /**
     * @return array
     * @throws Exception
     */
    private function getModules(): array {

        $modules      = [];
        $module_rows  = $this->modAdmin->tableModules->getRowsByActiveVisible();

        foreach ($module_rows as $module_row) {
            if ( ! $this->auth->isAllowed($module_row->name)) {
                continue;
            }

            $module = $this->getModule($module_row->name);

            if ( ! empty($module['sections'])) {
                foreach ($module['sections'] as $section_name => $section) {
                    if ( ! $this->auth->isAllowed("{$module_row->name}_{$section_name}")) {
                        unset($module['sections'][$section_name]);
                    }
                }
            }

            $modules[] = $module;
        }

        return $modules;
    }


    /**
     * @param string $user_login
     * @param int    $session_id
     * @return Token
     * @throws HttpException
     */
    private function getRefreshToken(string $user_login, int $session_id): Token {

        $refresh_token_exp = $this->config?->system?->auth?->refresh_token?->expiration ?: 7776000; // 90 дней

        if ( ! is_numeric($refresh_token_exp)) {
            throw new HttpException(500, $this->_('Система настроена некорректно. Задайте system.auth.refresh_token.expiration'), 'error_refresh_token');
        }

        $sign      = $this->config?->system?->auth?->token_sign ?: 'gyctmn34ycrr0471yc4r';
        $algorithm = $this->config?->system?->auth?->algorithm ?: 'HS256';

        $token = new Token((string)$sign, (string)$algorithm);
        $token->set($user_login, $session_id, $refresh_token_exp);

        return $token;
    }


    /**
     * @param string $user_login
     * @param int    $session_id
     * @return Token
     * @throws HttpException
     */
    private function getAccessToken(string $user_login, int $session_id): Token {

        $access_token_exp  = $this->config?->system?->auth?->access_token?->expiration ?: 1800; // 30 минут

        if ( ! is_numeric($access_token_exp)) {
            throw new HttpException(500, $this->_('Система настроена некорректно. Задайте system.auth.access_token.expiration'), 'error_access_token');
        }

        $sign      = $this->config?->system?->auth?->token_sign ?: 'gyctmn34ycrr0471yc4r';
        $algorithm = $this->config?->system?->auth?->algorithm ?: 'HS256';

        $token = new Token($sign, $algorithm);
        $token->set($user_login, $session_id, $access_token_exp);

        return $token;
    }


    /**
     * @return Response
     * @throws HttpException
     * @throws Exception
     */
    private function getAvatarDefault(): Response {

        $file_path = "{$this->config->system->root}/rowan/front/src/img/default.png";

        if ( ! is_file($file_path)) {
            throw new HttpException(404, $this->_('Указанный файл не найден'), 'file_not_found');
        }

        $file_content = file_get_contents($file_path);
        $file_type    = mime_content_type($file_path);
        $file_hash    = md5($file_content);

        if ( ! $file_type || ! preg_match('~^image/.*~', $file_type)) {
            throw new HttpException(404, $this->_('Указанный файл не является картинкой'), 'file_is_not_image');
        }

        $response = new Response();
        $response->setHeader('Content-Type',        $file_type);
        $response->setHeader('Content-Length',      strlen($file_content));
        $response->setHeader('Content-Disposition', "filename=\"avatar.png\"");

        if ($file_hash) {
            $etagHeader = (isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim($_SERVER['HTTP_IF_NONE_MATCH']) : false);

            $response->setHeader('Etag',          $file_hash);
            $response->setHeader('Cache-Control', 'public');

            //check if page has changed. If not, send 304 and exit
            if ($etagHeader == $file_hash) {
                $response->setHttpCode(304);
                return $response;
            }
        }

        $response->setContent($file_content);

        return $response;
    }


    /**
     * @param int $user_id
     * @return Response
     * @throws Exception
     * @throws HttpException
     * @throws ImageResizeException
     */
    private function getAvatarUser(int $user_id): Response {

        $file = $this->modAdmin->tableUsersFiles->getRowsByUser($user_id, 'avatar', 1);

        if ( ! $file) {
            throw new HttpException(404, $this->_('Указанный файл не найден'), 'file_not_found');
        }

        if ( ! $file->thumb && ! $file->isTypeImage()) {
            throw new HttpException(404, $this->_('Указанный файл не является картинкой'), 'file_is_not_image');
        }

        $response = new Response();

        if ($file->type) {
            $response->setHeader('Content-Type', $file->type);
        }

        if ($file->name) {
            $filename_encode = rawurlencode($file->name);
            $response->setHeader('Content-Disposition', "filename=\"{$file->name}\"; filename*=utf-8''{$filename_encode}\"");
        }


        if ($file->hash) {
            $etagHeader = (isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim($_SERVER['HTTP_IF_NONE_MATCH']) : false);

            $response->setHeader('Etag',          $file->hash);
            $response->setHeader('Cache-Control', 'public');

            //check if page has changed. If not, send 304 and exit
            if ($etagHeader == $file->hash) {
                $response->setHttpCode(304);
                return $response;
            }
        }

        if ( ! $file->thumb) {
            $content = $file->getContent();

            if ( ! $content) {
                throw new HttpException(500, $this->_('Указанный файл сломан'), 'file_broken');
            }

            $image = ImageResize::createFromString($content);
            $image->resizeToBestFit(80, 80);

            $meta           = $file->getMeta();
            $meta['width']  = $image->getSourceWidth();
            $meta['height'] = $image->getSourceHeight();

            $file->meta  = json_encode($meta);
            $file->thumb = $image->getImageAsString(IMAGETYPE_PNG);
            $file->save();
        }

        $response->setHeader('Content-Length', strlen($file->thumb));
        $response->setContent($file->thumb);

        return $response;
    }


    /**
     * Обработчик модуля
     * @param string $module_name
     * @param string $section_name
     * @return mixed
     * @throws ExceptionInterface
     * @throws Exception
     * @throws DbException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function getModuleHandler(string $module_name, string $section_name): mixed {

        $location = $this->getModuleLocation($module_name);

        if ( ! $location) {
            throw new Exception($this->_("Модуль \"%s\" не найден", [$module_name]));
        }

        if ( ! $this->isModuleActive($module_name)) {
            throw new Exception($this->_('Модуль "%s" не активен', [$module_name]));
        }

        // Подключение файла с обработчиком
        $section_name = ucfirst($section_name);
        $file_handler = "{$location}/Handlers/{$section_name}.php";

        if ( ! file_exists($file_handler)) {
            throw new Exception($this->_('Не найден файл "%s" в модуле "%s"', [$file_handler, $module_name]));
        }

        $autoload_file = "{$location}/vendor/autoload.php";

        if (file_exists($autoload_file)) {
            require_once $autoload_file;
        }

        require_once $file_handler;

        $handler_class_name = '\\Rowan\\Mod\\' . ucfirst($module_name) . '\\Handlers\\' . $section_name;

        // Инициализация обработчика
        if ( ! class_exists($handler_class_name)) {
            throw new Exception($this->_('Не найден класс "%s" в модуле "%s"', [$handler_class_name, $module_name]));
        }


        // Выполнение обработчика
        return new $handler_class_name();
    }


    /**
     * @param string $ip
     * @return array
     * @throws \Exception
     */
    private function getIpInfo(string $ip): array {

        $result  = [];
        $ip_info = (new Ipdb())->getIpInfo($ip);

        if ($ip_info) {
            $lang = $this->config?->system?->lang ?: 'en';

            /**
             * @param array  $names
             * @param string $lang
             * @return string|null
             */
            function getBestName(array $names, string $lang):? string {

                if ( ! empty($names[$lang])) {
                    $result = $names[$lang];

                } elseif ( ! empty($names['en'])) {
                    $result = $names['en'];

                } else {
                    $result = $names ? current($names) : null;
                }

                return is_string($result) ? $result : null;
            }

            $result = [
                'country_name' => ! empty($ip_info['country']) && ! empty($ip_info['country']['names']) ? getBestName($ip_info['country']['names'], $lang) : null,
                'country_code' => ! empty($ip_info['country']) && ! empty($ip_info['country']['iso_code']) ? $ip_info['country']['iso_code'] : null,
                'region_name'  => ! empty($ip_info['subdivisions']) && ! empty($ip_info['subdivisions'][0]) && ! empty($ip_info['subdivisions'][0]['names']) ? getBestName($ip_info['subdivisions'][0]['names'], $lang) : null,
                'city_name'    => ! empty($ip_info['city']) && ! empty($ip_info['city']['names']) ? getBestName($ip_info['city']['names'], $lang) : null,
                'lat'          => ! empty($ip_info['location']) && ! empty($ip_info['location']['latitude'])  ? $ip_info['location']['latitude'] : null,
                'lng'          => ! empty($ip_info['location']) && ! empty($ip_info['location']['longitude']) ? $ip_info['location']['longitude'] : null,
            ];
        }

        return $result;
    }


    /**
     * @return void
     * @throws HttpException
     */
    private function checkRegistrationEnabled(): void {

        if ( ! $this->isFeatureOn('registration')) {
            throw new HttpException(403, $this->_('Регистрация отключена'), 'registration_disabled');
        }
    }


    /**
     * @return void
     * @throws HttpException
     */
    private function checkRestoreEnabled(): void {

        if ( ! $this->isFeatureOn('restore')) {
            throw new HttpException(403, $this->_('Восстановление пароля отключено'), 'restore_disabled');
        }
    }


    /**
     * @param string $feature
     * @return bool
     */
    private function isFeatureOn(string $feature): bool {

        $system = $this->config?->system;

        if ( ! $system instanceof Config) {
            return true;
        }

        $data         = $system->toArray();
        $feature_data = $data[$feature] ?? null;

        if ( ! is_array($feature_data) || ! array_key_exists('on', $feature_data)) {
            return true;
        }

        $value = $feature_data['on'];

        if (is_bool($value)) {
            return $value;
        }

        return ! (string)$value
                 |> trim(...)
                 |> strtolower(...)
                 |> (fn($x) => in_array($x, ['', '0', 'false', 'off', 'no'], true));
    }


    /**
     * @param string $feature
     * @return int
     */
    private function getCodeTtl(string $feature): int {

        $system = $this->config?->system;

        if ($system instanceof Config) {
            $data  = $system->toArray();
            $value = $data[$feature]['code_expiration'] ?? null;

            if (is_numeric($value) && (int)$value > 0) {
                return (int)$value;
            }
        }

        return 900;
    }


    /**
     * @return string
     * @throws \Random\RandomException
     */
    private function generateCode(): string {

        return sprintf('%06d', random_int(0, 999999));
    }


    /**
     * @param string $email
     * @return string
     */
    private function makeLoginFromEmail(string $email): string {

        $login = strstr($email, '@', true);
        $login = preg_replace('~[^a-zA-Z0-9_.-]~', '', (string)$login);
        $login = trim((string)$login, '._-');

        return $login !== '' ? mb_substr($login, 0, 240) : 'user';
    }


    /**
     * @param string $login
     * @return string
     */
    private function makeUniqueLogin(string $login): string {

        $login = mb_substr($login, 0, 240);

        if ($this->modAdmin->tableUsers->isUniqueLogin($login)) {
            return $login;
        }

        for ($i = 1; $i <= 100; $i++) {
            $candidate = mb_substr($login, 0, 235) . "_{$i}";

            if ($this->modAdmin->tableUsers->isUniqueLogin($candidate)) {
                return $candidate;
            }
        }

        return mb_substr($login, 0, 230) . '_' . random_int(1000, 99999);
    }


    /**
     * @param Users  $user
     * @param string $code
     * @param int    $ttl
     * @return void
     */
    private function setUserCode(Users $user, string $code, int $ttl): void {

        $user->code = hash('sha256', $code);
        $user->code_expired_at = date('Y-m-d H:i:s', time() + $ttl);
        $user->save();
    }


    /**
     * @param object $user
     * @param string $code
     * @return bool
     */
    private function isUserCodeValid(object $user, string $code): bool {

        $token_hash = (string)($user->code ?? '');
        $token_date = (string)($user->code_expired_at ?? '');

        if ($token_hash === '' || $token_date === '') {
            return false;
        }

        $expired_at = strtotime($token_date);

        if ($expired_at === false || $expired_at < time()) {
            return false;
        }

        return hash_equals($token_hash, hash('sha256', $code));
    }


    /**
     * @param string $email
     * @param string $code
     * @param int    $ttl
     * @param string $type
     * @return void
     * @throws HttpException|\Monolog\Handler\MissingExtensionException
     */
    private function sendUserCodeEmail(string $email, string $code, int $ttl, string $type): void {

        $minutes = max(1, (int)ceil($ttl / 60));

        if ($type === 'registration') {
            $subject = $this->_('Код регистрации');
            $intro   = $this->_('Ваш код для завершения регистрации:');
        } else {
            $subject = $this->_('Восстановление пароля');
            $intro   = $this->_('Ваш код для восстановления пароля:');
        }

        $body = '<div style="font-family:Arial,sans-serif;font-size:16px;color:#222;">'
            . '<p>' . $intro . '</p>'
            . '<p style="font-size:28px;font-weight:bold;letter-spacing:4px;">' . $code . '</p>'
            . '<p>' . $this->_('Код действует %s мин.', [(string)$minutes]) . '</p>'
            . '</div>';

        $result = (new Email())
            ->to($email)
            ->subject((string)$subject)
            ->body($body)
            ->send();

        if ( ! empty($result['error'])) {
            $this->log->error('Error send code email', ['email' => $email, 'error' => $result['error']]);

            throw new HttpException(500, $this->_('Не удалось отправить письмо с кодом'), 'mail_error');
        }
    }


    /**
     * @param int    $user_id
     * @param string $login
     * @param string $fingerprint
     * @return array
     * @throws HttpException
     * @throws \Exception
     */
    private function createAuthSession(int $user_id, string $login, string $fingerprint): array {

        if ($this->isReadOnlyDb()) {
            return [
                'refresh_token' => $this->getRefreshToken($login, $user_id)->toString(),
                'access_token'  => $this->getAccessToken($login, $user_id)->toString(),
            ];
        }

        $user_session = $this->modAdmin->tableUsersSession->create([
            'user_id'            => $user_id,
            'fingerprint'        => $fingerprint,
            'client_ip'          => $_SERVER['REMOTE_ADDR'] ?? '',
            'agent_name'         => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'date_last_activity' => new Expression('NOW()'),
        ]);

        $refresh_token = $this->getRefreshToken($login, (int)$user_session->id);
        $access_token  = $this->getAccessToken($login, (int)$user_session->id);

        $user_session->token_hash   = crc32($refresh_token->toString());
        $user_session->date_expired = $refresh_token->dateExpired()->format('Y-m-d H:i:s');
        $user_session->save();

        return [
            'refresh_token' => $refresh_token->toString(),
            'access_token'  => $access_token->toString(),
        ];
    }


    /**
     * @return void
     * @throws HttpException
     */
    private function checkAuth(): void {

        if ( ! $this->auth) {
            throw new HttpException(403, $this->_('У вас нет доступа к системе'), 'forbidden');
        }
    }
}