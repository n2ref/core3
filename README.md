rowan
=====
PHP framework for business application.


TODO
------------
- Отправка email сообщений
- Отправка логов в телеграм
- Отслеживание обновления Access токена
- Авторизация через соц сети
- Добавление заголовка с Access токеном в запросы от клиента
- Передача настроек на страницу логина
- Добавить директорию логов по умолчанию


Minimum Server Requirements
---------------------------

* PHP 8.5 or greater
* PDO PHP extension (pdo_pgsql)
* PostgreSQL Database


Database
--------
Ядро работает с PostgreSQL. Схема создается миграциями ядра:

```bash
php public/index.php --install
```

Параметры подключения в конфиге:

```ini
system.db.main.adapter         = pgsql
system.db.main.params.host     = localhost
system.db.main.params.port     = 5432
system.db.main.params.database = rowan
system.db.main.params.username = rowan
system.db.main.params.password = secret
system.db.main.params.charset  = utf8
system.db.main.params.schema   = public
```

SQL-файлы модулей должны быть написаны для PostgreSQL (например, `install/install.sql`).


Installation
------------
1. Put the sources inside *rowan* folder anywhere on your server.
2. Create database schema with `php public/index.php --install`
3. Create *admin* user with the same password.
```sql
  INSERT INTO core_roles (title) VALUES ('Администраторы');
  INSERT INTO core_users (login, pass, is_active, is_admin) VALUES ('admin', 'ad7123ebca969de21e49c12a7d69ce25', true, true);
```

4. Create *index.php* file anywhere inside the document root. Make sure that *rowan* folder is available from its place.
```php
    try {
        require_once("rowan/inc/classes/Error.php");
        require_once("rowan/inc/classes/Init.php");
    
        $init = new Rowan\Init();
        $init->checkAuth();
    
        echo $init->dispatch();
    } catch (Rowan\Error $e) {
        Error::catchException($e);
    }
```
5. Create *conf.ini* file near the index.php
 
```ini
[production]
system.db.main.adapter         = pgsql
system.db.main.params.host     = localhost
system.db.main.params.port     = 5432
system.db.main.params.database = <database name>
system.db.main.params.username = <database user>
system.db.main.params.password = <user password>
system.db.main.params.schema   = public
```

Usage
-----
Open URL of new index.php file in your browser. Use 'admin' username and 'admin' password.


Config parameters
-----------------
#### General
- **system.name**                 System name
- **system.host**                 Host name
- **system.logo**                 The path to image file
- **system.timezone**             Timezone name
- **system.debug.on**             Debug - true or false
- **system.debug.firephp**        Debug through FirePHP - true or false
- **system.https**                System use https - true or false
- **system.theme**                Theme name
- **system.cache**                The path to the cache folder
- **system.temp**                 The path to the temp folder
- **system.include_path**         Added your include path
- **system.php.path**             Path to php
- **system.disable.on**           Disable system - true or false
- **system.disable.title**        The reason for system disable
- **system.disable.description**  Details of the system disable

#### Database
- **system.database.params.host**            Host database server
- **system.database.params.port**            Port number to database server
- **system.database.params.dbname**          Database name on database server
- **system.database.params.username**        User name to auth
- **system.database.params.password**        Password to auth
- **system.database.params.params.charset**  Charset name to connect database - utf8, utf8mb4 or another

#### Mail
- **system.mail.server**   Host mail server
- **system.mail.port**     Port number to mail server
- **system.mail.auth**     Auth method name - plain, login or crammd5
- **system.mail.username** User name to auth
- **system.mail.password** Password to auth
- **system.mail.ssl**      Secure connection - ssl or tls 

#### Log
- **system.log.on**     Log active - true or false
- **system.log.writer** Method write log - file or database
- **system.log.file**   Log file path

#### Ldap
- **system.ldap.active**                  Ldap active - true or false
- **system.ldap.root**                    User login with root privileges
- **system.ldap.admin**                   User login with admin privileges
- **system.ldap.host**                    Host ldap server
- **system.ldap.port**                    Port number to ldap server
- **system.ldap.username**                User name to auth
- **system.ldap.password**                Password to auth
- **system.ldap.bindRequiresDn**          Account used to bind if the username is not already in DN form - true or false
- **system.ldap.baseDn**                  This option is required for most account related operations and should indicate the DN under which accounts are located
- **system.ldap.accountCanonicalForm**    A small integer indicating the form to which account names should be canonicalized. 
- **system.ldap.accountDomainName**       Domain name
- **system.ldap.accountDomainNameShort**  Domain sort name
- **system.ldap.accountFilterFormat**     The LDAP search filter used to search for accounts. 
- **system.ldap.allowEmptyPassword**      Allowed empty password - true or false
- **system.ldap.useStartTls**             Use start tls - true or false
- **system.ldap.useSsl**                  Use ssl - true or false
- **system.ldap.optReferrals**            LDAP client that referrals should be followed - true or false
- **system.ldap.tryUsernameSplit**        Username should not be split at the first @ or \ character - true or false
