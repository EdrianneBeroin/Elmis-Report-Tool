<?php

namespace App\Support;

use PDOException;
use Throwable;

class DatabaseFailure
{
    /**
     * SQLSTATE classes that mean the server was never reached or dropped us, as opposed
     * to a statement the server understood and rejected. Class 08 is "connection
     * exception"; HYT00/HYT01 are the ODBC driver's login and query timeouts.
     *
     * @var list<string>
     */
    private const CONNECTION_SQLSTATES = ['HYT00', 'HYT01'];

    /**
     * Whether the failure is the ERP being unreachable rather than our SQL being wrong.
     *
     * The distinction matters because it decides what the user is told: an unreachable
     * server is worth retrying, a bad query never is.
     */
    public static function isConnectionFailure(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (! $current instanceof PDOException) {
                continue;
            }

            $sqlState = $current->errorInfo[0] ?? (string) $current->getCode();

            if (str_starts_with((string) $sqlState, '08')) {
                return true;
            }

            if (in_array((string) $sqlState, self::CONNECTION_SQLSTATES, true)) {
                return true;
            }

            // The sqlsrv driver reports an unreachable host with SQLSTATE HY000 and a
            // driver-level message, so the state alone is not enough to classify it.
            if (self::looksLikeTransportFailure($current->getMessage())) {
                return true;
            }
        }

        return self::looksLikeTransportFailure($e->getMessage());
    }

    private static function looksLikeTransportFailure(string $message): bool
    {
        $needles = [
            'could not open a connection',
            'could not find prepared statement',
            'unable to establish',
            'login timeout expired',
            'query timeout expired',
            'tcp provider',
            'named pipes provider',
            'communication link failure',
            'server is not found or not accessible',
            'no such host is known',
            'connection refused',
            'connection reset',
            'connection timed out',
            'server has gone away',
        ];

        $haystack = strtolower($message);

        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }
}
