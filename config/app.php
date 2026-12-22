<?php

use Cake\Cache\Engine\FileEngine;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Log\Engine\FileLog;
use Cake\Mailer\Transport\MailTransport;

return [
    /*
     * Debug Level:
     *
     * Production Mode:
     * false: No error messages, errors, or warnings shown.
     *
     * Development Mode:
     * true: Errors and warnings shown.
     */
    'debug' => false,

    /*
     * Configure basic information about the application.
     *
     * - namespace - The namespace to find app classes under.
     * - defaultLocale - The default locale for translation, formatting currencies and numbers, date and time.
     * - encoding - The encoding used for HTML + database connections.
     * - base - The base directory the app resides in. If false this
     *   will be auto detected.
     * - dir - Name of app directory.
     * - webroot - The webroot directory.
     * - wwwRoot - The file path to webroot.
     * - baseUrl - To configure CakePHP to *not* use mod_rewrite and to
     *   use CakePHP pretty URLs, remove these .htaccess
     *   files:
     *      /.htaccess
     *      /webroot/.htaccess
     *   And uncomment the baseUrl key below.
     * - fullBaseUrl - A base URL to use for absolute links. When set to false (default)
     *   CakePHP generates required value based on `HTTP_HOST` environment variable.
     *   However, you can define it manually to optimize performance or if you
     *   are concerned about people manipulating the `Host` header.
     * - imageBaseUrl - Web path to the public images directory under webroot.
     * - cssBaseUrl - Web path to the public css directory under webroot.
     * - jsBaseUrl - Web path to the public js directory under webroot.
     * - paths - Configure paths for non class based resources. Supports the
     *   `plugins`, `templates`, `locales` subkeys, which allow the definition of
     *   paths for plugins, view templates and locale files respectively.
     */
    'App' => [
        'title' => 'ARHIM Intranet',
        'namespace' => 'App',
        'encoding' => 'UTF-8',
        'defaultLocale' => 'en_US',
        'defaultTimezone' => 'UTC',
        'base' => false,
        'dir' => 'src',
        'webroot' => 'webroot',
        'wwwRoot' => WWW_ROOT,
        'fullBaseUrl' => false,
        'uploadFolder' => ROOT . DS . 'uploads' . DS,
        'imageBaseUrl' => 'img/',
        'cssBaseUrl' => 'css/',
        'jsBaseUrl' => 'js/',
        'paths' => [
            'plugins' => [ROOT . DS . 'plugins' . DS],
            'templates' => [ROOT . DS . 'templates' . DS],
            'locales' => [RESOURCES . 'locales' . DS],
        ],

        'fromEmail' => [
            'from' => 'info@arhint.si',
            'name' => 'ARHINT',
        ],
    ],

    /*
     * Dav configuration
     *
     * - salt - A random string used in security hashing methods.
     *   The salt value is also used as the encryption key.
     *   You should treat it as extremely sensitive data.
     * - cookieKey - A radnom string used for cookie auth hashing.
     */
    'Dav' => [
        'baseUrl' => '/dav/',
    ],

    /*
     * Security and encryption configuration
     *
     * - salt - A random string used in security hashing methods.
     *   The salt value is also used as the encryption key.
     *   You should treat it as extremely sensitive data.
     * - cookieKey - A radnom string used for cookie auth hashing.
     */
    'Security' => [
        'salt' => null,
        'cookieKey' => null,
    ],

    /*
     * Apply timestamps with the last modified time to static assets (js, css, images).
     * Will append a querystring parameter containing the time the file was modified.
     * This is useful for busting browser caches.
     *
     * Set to true to apply timestamps when debug is true. Set to 'force' to always
     * enable timestamping regardless of debug value.
     */
    'Asset' => [
        //'timestamp' => true,
        // 'cacheTime' => '+1 year'
    ],

    /*
     * Configure the cache adapters.
     */
    'Cache' => [
        'default' => [
            'className' => FileEngine::class,
            'path' => CACHE,
            'url' => null,
        ],

        'imap-emails' => [
            'className' => FileEngine::class,
            'prefix' => 'imap_emails_',
            'path' => CACHE . 'emails' . DS,
            'serialize' => true,
            'duration' => '+5 minutes',
            'url' => null,
        ],

        /*
         * Configure the cache used for general framework caching.
         * Translation cache files are stored with this configuration.
         * Duration will be set to '+2 minutes' in bootstrap.php when debug = true
         * If you set 'className' => 'Null' core cache will be disabled.
         */
        '_cake_translations_' => [
            'className' => FileEngine::class,
            'prefix' => 'arhint_translations_',
            'path' => CACHE . 'translations' . DS,
            'serialize' => true,
            'duration' => '+1 years',
            'url' => null,
        ],

        /*
         * Configure the cache for model and datasource caches. This cache
         * configuration is used to store schema descriptions, and table listings
         * in connections.
         * Duration will be set to '+2 minutes' in bootstrap.php when debug = true
         */
        '_cake_model_' => [
            'className' => FileEngine::class,
            'prefix' => 'arhint_model_',
            'path' => CACHE . 'models' . DS,
            'serialize' => true,
            'duration' => '+1 years',
            'url' => null,
        ],

        /*
         * Configure the cache for routes. The cached routes collection is built the
         * first time the routes are processed through `config/routes.php`.
         * Duration will be set to '+2 seconds' in bootstrap.php when debug = true
         */
        '_cake_routes_' => [
            'className' => FileEngine::class,
            'prefix' => 'arhint_routes_',
            'path' => CACHE,
            'serialize' => true,
            'duration' => '+1 years',
            'url' => null,
        ],
    ],

    /*
     * Configure the Error and Exception handlers used by your application.
     *
     * By default errors are displayed using Debugger, when debug is true and logged
     * by Cake\Log\Log when debug is false.
     *
     * In CLI environments exceptions will be printed to stderr with a backtrace.
     * In web environments an HTML page will be displayed for the exception.
     * With debug true, framework errors like Missing Controller will be displayed.
     * When debug is false, framework errors will be coerced into generic HTTP errors.
     *
     * Options:
     *
     * - `errorLevel` - int - The level of errors you are interested in capturing.
     * - `trace` - boolean - Whether or not backtraces should be included in
     *   logged errors/exceptions.
     * - `log` - boolean - Whether or not you want exceptions logged.
     * - `exceptionRenderer` - string - The class responsible for rendering uncaught exceptions.
     *   The chosen class will be used for for both CLI and web environments. If you want different
     *   classes used in CLI and web environments you'll need to write that conditional logic as well.
     *   The conventional location for custom renderers is in `src/Error`. Your exception renderer needs to
     *   implement the `render()` method and return either a string or Http\Response.
     *   `errorRenderer` - string - The class responsible for rendering PHP errors. The selected
     *   class will be used for both web and CLI contexts. If you want different classes for each environment
     *   you'll need to write that conditional logic as well. Error renderers need to
     *   to implement the `Cake\Error\ErrorRendererInterface`.
     * - `skipLog` - array - List of exceptions to skip for logging. Exceptions that
     *   extend one of the listed exceptions will also be skipped for logging.
     *   E.g.:
     *   `'skipLog' => ['Cake\Http\Exception\NotFoundException', 'Cake\Http\Exception\UnauthorizedException']`
     * - `extraFatalErrorMemory` - int - The number of megabytes to increase the memory limit by
     *   when a fatal error is encountered. This allows
     *   breathing room to complete logging or error handling.
     * - `ignoredDeprecationPaths` - array - A list of glob compatible file paths that deprecations
     *   should be ignored in. Use this to ignore deprecations for plugins or parts of
     *   your application that still emit deprecations.
     */
    'Error' => [
        'errorLevel' => E_ALL,
        'skipLog' => [],
        'log' => true,
        'trace' => true,
        'ignoredDeprecationPaths' => [
            'vendor/cakephp/migrations/src/Shim/MigrationAdapter.php',
            'vendor/sabre/vobject/lib/**/*.php',
        ],
    ],

    /*
     * Email configuration.
     *
     * By defining transports separately from delivery profiles you can easily
     * re-use transport configuration across multiple profiles.
     *
     * You can specify multiple configurations for production, development and
     * testing.
     *
     * Each transport needs a `className`. Valid options are as follows:
     *
     *  Mail   - Send using PHP mail function
     *  Smtp   - Send using SMTP
     *  Debug  - Do not send the email, just return the result
     *
     * You can add custom transports (or override existing transports) by adding the
     * appropriate file to src/Mailer/Transport. Transports should be named
     * 'YourTransport.php', where 'Your' is the name of the transport.
     */
    'EmailTransport' => [
        'default' => [
            'className' => MailTransport::class,
            /*
             * The keys host, port, timeout, username, password, client and tls
             * are used in SMTP transports
             */
            'host' => 'localhost',
            'port' => 25,
            'timeout' => 30,
            /*
             * It is recommended to set these options through your environment or app_local.php
             */
            //'username' => null,
            //'password' => null,
            'client' => null,
            'tls' => false,
            'url' => null,
        ],
    ],

    /*
     * Email delivery profiles
     *
     * Delivery profiles allow you to predefine various properties about email
     * messages from your application and give the settings a name. This saves
     * duplication across your application and makes maintenance and development
     * easier. Each profile accepts a number of keys. See `Cake\Mailer\Email`
     * for more information.
     */
    'Email' => [
        'default' => [
            'transport' => 'default',
            'from' => 'email@example.com',
            /*
             * Will by default be set to config value of App.encoding, if that exists otherwise to UTF-8.
             */
            //'charset' => 'utf-8',
            //'headerCharset' => 'utf-8',
        ],
    ],

    /*
     * Connection information used by the ORM to connect
     * to your application's datastores.
     *
     * ### Notes
     * - Drivers include Mysql Postgres Sqlite Sqlserver
     *   See vendor\cakephp\cakephp\src\Database\Driver for complete list
     * - Do not use periods in database name - it may lead to error.
     *   See https://github.com/cakephp/cakephp/issues/6471 for details.
     * - 'encoding' is recommended to be set to full UTF-8 4-Byte support.
     *   E.g set it to 'utf8mb4' in MariaDB and MySQL and 'utf8' for any
     *   other RDBMS.
     */
    'Datasources' => [
        /**
         * These configurations should contain permanent settings used
         * by all environments.
         *
         * The values in app_local.php will override any values set here
         * and should be used for local and per-environment configurations.
         *
         * Environment variable based configurations can be loaded here or
         * in app_local.php depending on the applications needs.
         */
        'default' => [
            'className' => Connection::class,
            'driver' => Mysql::class,
            'persistent' => false,
            'timezone' => 'UTC',

            /**
             * For MariaDB/MySQL the internal default changed from utf8 to utf8mb4, aka full utf-8 support, in CakePHP 3.6
             */
            //'encoding' => 'utf8mb4',

            /**
             * If your MySQL server is configured with `skip-character-set-client-handshake`
             * then you MUST use the `flags` config to set your charset encoding.
             * For e.g. `'flags' => [\PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4']`
             */
            'flags' => [],
            'cacheMetadata' => true,
            'log' => false,

            /*
             * Set identifier quoting to true if you are using reserved words or
             * special characters in your table or column names. Enabling this
             * setting will result in queries built using the Query Builder having
             * identifiers quoted when creating SQL. It should be noted that this
             * decreases performance because each query needs to be traversed and
             * manipulated before being executed.
             */
            'quoteIdentifiers' => true,

            /*
             * During development, if using MySQL < 5.6, uncommenting the
             * following line could boost the speed at which schema metadata is
             * fetched from the database. It can also be set directly with the
             * mysql configuration directive 'innodb_stats_on_metadata = 0'
             * which is the recommended value in production environments
             */
            //'init' => ['SET GLOBAL innodb_stats_on_metadata = 0'],
        ],

        /*
         * The test connection is used during the test suite.
         */
        'test' => [
            'className' => Connection::class,
            'driver' => Mysql::class,
            'persistent' => false,
            'timezone' => 'UTC',
            //'encoding' => 'utf8mb4',
            'flags' => [],
            'cacheMetadata' => false,
            'quoteIdentifiers' => true,
            'log' => false,
            //'init' => ['SET GLOBAL innodb_stats_on_metadata = 0'],
        ],
    ],

/*
     * Configures logging options
     */
    'Log' => [
        'debug' => [
            'className' => FileLog::class,
            'path' => LOGS,
            'file' => 'debug',
            'url' => null,
            'scopes' => null,
            'levels' => ['notice', 'info', 'debug'],
        ],
        'ai' => [
            'className' => FileLog::class,
            'path' => LOGS,
            'file' => 'ai',
            'url' => null,
            'scopes' => ['ai'],
            'levels' => ['notice', 'info', 'debug', 'warning', 'error'],
        ],
        'error' => [
            'className' => FileLog::class,
            'path' => LOGS,
            'file' => 'error',
            'url' => null,
            'scopes' => null,
            'levels' => ['warning', 'error', 'critical', 'alert', 'emergency'],
        ],
        // To enable this dedicated query log, you need set your datasource's log flag to true
        'queries' => [
            'className' => FileLog::class,
            'path' => LOGS,
            'file' => 'queries',
            'url' => null,
            'scopes' => ['cake.database.queries'],
        ],
    ],

    /*
     * Session configuration.
     *
     * Contains an array of settings to use for session configuration. The
     * `defaults` key is used to define a default preset to use for sessions, any
     * settings declared here will override the settings of the default config.
     *
     * ## Options
     *
     * - `cookie` - The name of the cookie to use. Defaults to value set for `session.name` php.ini config.
     *    Avoid using `.` in cookie names, as PHP will drop sessions from cookies with `.` in the name.
     * - `cookiePath` - The url path for which session cookie is set. Maps to the
     *   `session.cookie_path` php.ini config. Defaults to base path of app.
     * - `timeout` - The time in minutes the session should be valid for.
     *    Pass 0 to disable checking timeout.
     *    Please note that php.ini's session.gc_maxlifetime must be equal to or greater
     *    than the largest Session['timeout'] in all served websites for it to have the
     *    desired effect.
     * - `defaults` - The default configuration set to use as a basis for your session.
     *    There are four built-in options: php, cake, cache, database.
     * - `handler` - Can be used to enable a custom session handler. Expects an
     *    array with at least the `engine` key, being the name of the Session engine
     *    class to use for managing the session. CakePHP bundles the `CacheSession`
     *    and `DatabaseSession` engines.
     * - `ini` - An associative array of additional ini values to set.
     *
     * The built-in `defaults` options are:
     *
     * - 'php' - Uses settings defined in your php.ini.
     * - 'cake' - Saves session files in CakePHP's /tmp directory.
     * - 'database' - Uses CakePHP's database sessions.
     * - 'cache' - Use the Cache class to save sessions.
     *
     * To define a custom session handler, save it at src/Network/Session/<name>.php.
     * Make sure the class implements PHP's `SessionHandlerInterface` and set
     * Session.handler to <name>
     *
     * To use database sessions, load the SQL file located at config/schema/sessions.sql
     */
    'Session' => [
        'defaults' => 'php',
    ],

    'Pdf' => [
        'pdfEngine' => 'WKHTML2PDF',
        'pdfOptions' => [
            'pagePre' => '',
            'pagePost' => '',
            'footerHtml' => '',
            'headerHtml' => '',
        ],
        'TCPDF' => [
            'user-style-sheet' => dirname(dirname(__FILE__)) . DS . 'webroot' . DS . 'css' . DS . 'pdf.css',
        ],
        'WKHTML2PDF' => [
            'binary' => 'C:\bin\wkhtmltopdf\bin\wkhtmltopdf.exe',
            'no-outline', // Make Chrome not complain
            'print-media-type',
            'dpi' => 96,
            'margin-top' => 30,
            'margin-right' => 0,
            'margin-bottom' => 20,
            'margin-left' => 0,
            'encoding' => 'utf-8',
            'page-size' => 'A4',

            // Default page options
            'disable-smart-shrinking',
            'user-style-sheet' => dirname(dirname(__FILE__)) . DS . 'webroot' . DS . 'css' . DS . 'pdf.css',
        ],
    ],

    'DebugKit' => [
        'ignoreAuthorization' => true,
    ],

    'OCRMyPDF' => [
        'executable' => 'C:\bin\ocrmypdf\ocrmypdf.exe',
        'options' => [
            '--skip-text',
            '--rotate-pages',
            '--deskew',
            '--output-type pdf',
            '-l eng+slv',
        ],
    ],

    'Ghostscript' => [
        'executable' => '/usr/bin/gs',
    ],

    /*
     * Poppler `pdftotext` used to read the text of PDF attachments (AI assistant, vector database).
     * Just the program name is looked up in PATH; set a full path when it is installed elsewhere.
     */
    'Poppler' => [
        'pdftotext' => 'pdftotext',
    ],

    'Queue' => [
        'default' => [
            'url' => 'file:///' . ltrim(str_replace('\\', '/', TMP), '/') . 'queue',
            'queue' => 'default',
        ],
    ],

    /*
     * Embedding service configuration.
     *
     * - provider (string) "local" (default) or "openai".
     * - url (string)      The embedding API endpoint. For "local", e.g.
     *                     "http://localhost:8001/embed". For "openai" it defaults to
     *                     "https://api.openai.com/v1/embeddings" when left empty.
     * - model (string)    Model name (openai only), e.g. "text-embedding-3-small".
     * - api_key (string)  Bearer token (openai only).
     * - timeout (int)     cURL timeout in seconds (default 30).
     *
     * NOTE: Switching providers changes the vector dimension (e.g. OpenAI
     * text-embedding-3-small = 1536). Existing vectors must be re-embedded into a
     * fresh collection; mixing dimensions in one VectorDB collection will fail.
     */
    'Embedding' => [
        'provider' => 'local',
        'url' => 'http://127.0.0.1:8000/embed',
        'model' => 'text-embedding-3-small',
        'api_key' => '',
        'timeout' => 30,
    ],

    /*
     * Chroma vector database configuration.
     *
     * - host (string)     Host and port, e.g. "192.168.88.30:8001"
     * - scheme (string)   HTTP or HTTPS (default "http")
     * - collection (string) Default collection name (default "events")
     * - timeout (int)     cURL timeout in seconds (default 30).
     */
    'VectorDB' => [
        'host' => '192.168.88.30:8001',
        'scheme' => 'http',
        'collection' => 'events',
        'timeout' => 30,
    ],

    /*
     * MCP server (src/Mcp): an AI client (Claude Desktop, claude.ai, Claude Code) acts as a user over
     * OAuth 2.1 (league/oauth2-server) or a personal token. Off by default.
     *
     * - enabled         MCP_ENABLED
     * - allowedOrigins  Browser origins allowed besides the application itself (MCP_ALLOWED_ORIGINS, comma separated)
     * - rateLimit       Requests a minute per connection (0 = unlimited)
     * - oauth           Keys: RSA private/public key (file path or PEM) and a Defuse encryption key
     *                   (`vendor/bin/generate-defuse-key`); without them only personal tokens work.
     */
    'Mcp' => [
        'enabled' => filter_var(env('MCP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'allowedOrigins' => array_values(array_filter(explode(',', (string)env('MCP_ALLOWED_ORIGINS', '')))),
        'rateLimit' => (int)env('MCP_RATE_LIMIT', 120),
        'registerRateLimit' => (int)env('MCP_REGISTER_RATE_LIMIT', 20),
        'grantDays' => (int)env('MCP_GRANT_DAYS', 90),
        // A used refresh token whose successor was never used is accepted again within this many hours (a client
        // that lost the rotated token); 0 revokes the connection on every reuse.
        'refreshReuseHours' => (int)env('MCP_REFRESH_REUSE_HOURS', 48),
        'accessTtl' => (int)env('MCP_ACCESS_TTL', 3600),
        'codeTtl' => (int)env('MCP_CODE_TTL', 60),
        'clientDays' => (int)env('MCP_CLIENT_DAYS', 30),
        'oauth' => [
            'privateKey' => (string)env('MCP_OAUTH_PRIVATE_KEY', ''),
            'publicKey' => (string)env('MCP_OAUTH_PUBLIC_KEY', ''),
            'encryptionKey' => (string)env('MCP_OAUTH_ENCRYPTION_KEY', ''),
        ],
    ],

    'Migrations' => [
        'legacyTables' => false,
    ],
];
