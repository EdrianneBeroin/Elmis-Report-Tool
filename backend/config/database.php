<?php

use Illuminate\Support\Str;
use Pdo\Mysql;

/*
 * Fail fast when an ERP host is unreachable. Without LoginTimeout the driver waits on the
 * OS TCP timeout, holding a PHP worker open long past the point the user gave up.
 *
 * The query timeout stays opt-in (0 = unlimited): a broad report template legitimately
 * runs past 100 seconds today, so capping it by default would break working reports.
 */
$erpPdoOptions = defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT') && (int) env('ERP_DB_QUERY_TIMEOUT', 0) > 0
    ? [PDO::SQLSRV_ATTR_QUERY_TIMEOUT => (int) env('ERP_DB_QUERY_TIMEOUT', 0)]
    : [];

return [

    'default' => env('DB_CONNECTION', 'sqlite'),

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('ERP_DB_URL'),
            'host' => env('ERP_DB_HOST', 'localhost'),
            'port' => env('ERP_DB_PORT', '1433'),
            'database' => env('ERP_DB_DATABASE', 'laravel'),
            'username' => env('ERP_DB_USERNAME', 'root'),
            'password' => env('ERP_DB_PASSWORD', ''),
            'charset' => env('ERP_DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'encrypt' => env('ERP_DB_ENCRYPT', 'yes'),
            'trust_server_certificate' => env('ERP_DB_TRUST_SERVER_CERTIFICATE', 'false'),
            'login_timeout' => (int) env('ERP_DB_LOGIN_TIMEOUT', 5),
            'options' => $erpPdoOptions,
        ],

        'sqlsrv_metadata' => [
            'driver' => 'sqlsrv',
            'host' => env('ERP_METADATA_DB_HOST', 'localhost'),
            'port' => env('ERP_METADATA_DB_PORT', '1433'),
            'database' => env('ERP_METADATA_DB_DATABASE', 'laravel'),
            'username' => env('ERP_METADATA_DB_USERNAME', 'root'),
            'password' => env('ERP_METADATA_DB_PASSWORD', ''),
            'charset' => env('ERP_DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'encrypt' => env('ERP_DB_ENCRYPT', 'yes'),
            'trust_server_certificate' => env('ERP_DB_TRUST_SERVER_CERTIFICATE', 'false'),
            'login_timeout' => (int) env('ERP_DB_LOGIN_TIMEOUT', 5),
            'options' => $erpPdoOptions,
        ],

        'sqlsrv_report' => [
            'driver' => 'sqlsrv',
            'host' => env('ERP_REPORT_DB_HOST', 'localhost'),
            'port' => env('ERP_REPORT_DB_PORT', '1433'),
            'database' => env('ERP_REPORT_DB_DATABASE', 'laravel'),
            'username' => env('ERP_REPORT_DB_USERNAME', 'root'),
            'password' => env('ERP_REPORT_DB_PASSWORD', ''),
            'charset' => env('ERP_DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'encrypt' => env('ERP_DB_ENCRYPT', 'yes'),
            'trust_server_certificate' => env('ERP_DB_TRUST_SERVER_CERTIFICATE', 'false'),
            'login_timeout' => (int) env('ERP_DB_LOGIN_TIMEOUT', 5),
            'options' => $erpPdoOptions,
        ],

    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

];
