<?php
/*
 * Local configuration file to provide any overrides to your app.php configuration.
 * Copy and save this file as app_local.php and make changes as required.
 * Note: It is not recommended to commit files with credentials such as app_local.php
 * into source code version control.
 */
return [
    'App' => [
        'defaultLocale' => 'sl_SI',
    ],

    /*
     * Debug Level:
     *
     * Production Mode:
     * false: No error messages, errors, or warnings shown.
     *
     * Development Mode:
     * true: Errors and warnings shown.
     */
    'debug' => true,

    // Synology File Station. Use the same settings for the web app and bin/cake cde scan.
    'Cde' => [
        'url' => env('CDE_URL'), // e.g. https://nas.example.com:5001
        'account' => env('CDE_ACCOUNT'),
        'password' => env('CDE_PASSWORD'),
        'syncKeys' => [
            // 'company-uuid' => env('CDE_SYNC_KEY_HASH'), // SHA-256 of this company's NAS agent token
        ],
        'roots' => [
            // 'company-uuid' => '/Projects',
            // Four-digit years are automatic. To also list projects under _p2026, _p2025, etc. use
            // 'company-uuid' => '/Projects/_p{{year}}',
        ],
    ],

    /*
     * Optional openrouteservice.org key for driving distances on travel orders.
     * Set ORS_API_KEY in the server environment or use 'ORS_API_KEY' => 'your-key'
     * in the private config/app_local.php file. Leave empty for manual entry.
     */
    'ORS_API_KEY' => env('ORS_API_KEY', ''),

    /*
     * Security and encryption configuration
     *
     * - salt - A random string used in security hashing methods.
     *   The salt value is also used as the encryption key.
     *   You should treat it as extremely sensitive data.
     */
    'Security' => [
        'salt' => '__SALT__',
        'cookieKey' => '__COOKIEKEY__',
    ],

    /*
     * Connection information used by the ORM to connect
     * to your application's datastores.
     *
     * See app.php for more configuration options.
     */
    'Datasources' => [
        'default' => [
            'host' => '__DBHOST__',
            'username' => '__DBUSER__',
            'password' => '__DBPASS__',
            'database' => '__DATABASE__',
        ],

        /*
         * The test connection is used during the test suite.
         */
        'test' => [
            'host' => '127.0.0.1',
            'username' => 'my_app',
            'password' => 'secret',
            'database' => 'test_myapp',
        ],
    ],

    /*
     * Import of unread e-mails as received documents, hourly from `bin/cake hourly`
     * (all keys in plugins/Documents/config/config.php). Try it with `bin/cake documents mail_fetch --dry-run`.
     */
    'Documents' => [
        // Suggested EUR/km for new travel rows. Null uses the tax ceiling. Example override: 0.50.
        'mileageRate' => null,
        'mailFetch' => [
            'enabled' => false,
            'host' => 'mail.example.com',
            'username' => '',
            'password' => '',
            'verifyCert' => true,
            'counterId' => '',
            'userId' => '',
        ],
    ],
    /*
     * MCP server (docs/MCP.md): lets Claude Desktop, claude.ai or Claude Code act as a user.
     *
     * - enabled     Turns on /mcp, the OAuth 2.1 endpoints and the "AI connections" page.
     * - oauth       Keys of the OAuth server; without them only personal tokens work. The RSA keys are
     *               the PEM text or 'file:///path' (readable only by the web server), the encryption key is
     *               the output of `vendor/bin/generate-defuse-key`.
     */
    'Mcp' => [
        'enabled' => false,
        'oauth' => [
            'privateKey' => '',
            'publicKey' => '',
            'encryptionKey' => '',
        ],
    ],
];
