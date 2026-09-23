<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpReportTemplateWriter
{
    private const TEMPLATE_ENTITY_FORM_ID = 1067;

    public static function save(int $tenantId, int $formId, int $orgId, int $userId, string $templateName, array $jsonFilters): int
    {
        $templateId = self::nextId($tenantId);

        $pdo = DB::connection('sqlsrv_metadata')->getPdo();
        $stmt = $pdo->prepare(
            '{CALL [metadata].[UpdateReportTemplate] ('.implode(', ', array_fill(0, 27, '?')).')}'
        );
        $stmt->execute([
            $tenantId,
            $templateId,
            $orgId,
            $templateName,
            $formId,
            $userId,
            false,
            1,
            1,
            false,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            '<ArrayOfLong />',
            1,
            false,
            null,
            1,
            null,
            null,
            null,
            json_encode($jsonFilters),
        ]);

        return $templateId;
    }

    private static function nextId(int $tenantId): int
    {
        $pdo = DB::connection('sqlsrv')->getPdo();
        $stmt = $pdo->prepare('{CALL [system].[CreateId] (?, ?, ?)}');

        $formId = self::TEMPLATE_ENTITY_FORM_ID;
        $nextId = null;
        $stmt->bindParam(1, $tenantId, PDO::PARAM_INT);
        $stmt->bindParam(2, $formId, PDO::PARAM_INT);
        $stmt->bindParam(3, $nextId, PDO::PARAM_STR | PDO::PARAM_INPUT_OUTPUT, 30);
        $stmt->execute();

        return (int) rtrim(str_replace("\0", '', (string) $nextId));
    }
}
