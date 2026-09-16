<?php

namespace App\Support;

use PDOException;
use Throwable;

class DatabaseFailure
{
    private const CONNECTION_SQLSTATES = ['HYT00', 'HYT01'];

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
