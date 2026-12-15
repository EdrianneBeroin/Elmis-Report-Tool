<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

class ErpPropertyTransferReport
{
    private const COMMODITY_ISSUE_DOC_TYPE = 1097;

    private const PTR_ACTION_ID = 1;

    private const ACCESS_FILTER = ' AND EXISTS (SELECT 1 FROM [common].[TransactionDetail] D WITH(NOLOCK)
             INNER JOIN [admin].[ReportAccessibleWarehouse] RAW WITH(NOLOCK)
                 ON RAW.TenantId = D.TenantId AND RAW.WarehouseId = D.WarehouseId AND RAW.UserId = ? AND RAW.ReportEnabled = 1
             WHERE D.TenantId = H.TenantId AND D.DocId = H.DocId)';

    public static function search(int $tenantId, int $orgId, ?int $accessUserId, ?string $search, int $limit = 50): array
    {
        $bindings = [$tenantId, $orgId, self::COMMODITY_ISSUE_DOC_TYPE];
        $filter = '';
        if ($accessUserId !== null) {
            $filter .= self::ACCESS_FILTER;
            $bindings[] = $accessUserId;
        }
        if ($search !== null && $search !== '') {
            $filter .= ' AND H.DocNo LIKE ?';
            $bindings[] = '%'.str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $search).'%';
        }

        $rows = DB::connection('sqlsrv')->select(
            "SELECT TOP {$limit} H.DocId, H.DocNo, H.DocDate, H.DocStatus
             FROM [common].[TransactionHeader] H WITH(NOLOCK)
             WHERE H.TenantId = ? AND H.OrgId = ? AND H.DocType = ?{$filter}
             ORDER BY H.DocDate DESC, H.DocId DESC",
            $bindings,
        );

        return array_map(static fn ($r) => [

            'docId' => (string) $r->DocId,
            'docNo' => (string) $r->DocNo,
            'docDate' => $r->DocDate !== null ? substr((string) $r->DocDate, 0, 10) : null,
            'status' => (string) $r->DocStatus,
        ], $rows);
    }

    public static function forDocument(int $tenantId, int $orgId, ?int $accessUserId, string $docId): ?array
    {
        $bindings = [$tenantId, $orgId, self::COMMODITY_ISSUE_DOC_TYPE, $docId];
        $filter = '';
        if ($accessUserId !== null) {
            $filter = self::ACCESS_FILTER;
            $bindings[] = $accessUserId;
        }

        $owner = DB::connection('sqlsrv')->selectOne(
            "SELECT H.DocId FROM [common].[TransactionHeader] H WITH(NOLOCK)
             WHERE H.TenantId = ? AND H.OrgId = ? AND H.DocType = ? AND H.DocId = ?{$filter}",
            $bindings,
        );

        if (! $owner) {
            return null;
        }

        $rowsets = self::runPrintProc($tenantId, $docId);

        $header = self::firstRowsetWith($rowsets, ['ShipmentNo', 'TransferType']);
        $lines = self::rowsetWith($rowsets, ['PTRCode', 'LineId', 'ProductCode']);
        $documents = self::rowsetWith($rowsets, ['DocumentType', 'TranNo']);
        $signatories = self::firstRowsetWith($rowsets, ['ApprovedName', 'Signatory4Name']);

        if ($header === null) {
            return null;
        }

        $ptrNo = null;
        foreach ($documents as $doc) {
            if ((int) ($doc['ActionId'] ?? 0) === self::PTR_ACTION_ID) {
                $ptrNo = self::text($doc['TranNo'] ?? null);
                break;
            }
        }

        return [
            'header' => [
                'commodityIssueNo' => self::text($header['ShipmentNo'] ?? null),
                'ptrNo' => $ptrNo,
                'datePrepared' => self::date($header['ShipmentDate'] ?? null),
                'from' => self::text($header['WarehouseName'] ?? null),
                'to' => self::text($header['AgainstName'] ?? null),
                'toCode' => self::text($header['AgainstCode'] ?? null),

                'transferType' => self::text($header['TransferType'] ?? null) ?? 'None',
                'status' => self::text($header['DocStatus'] ?? null),
                'postOrgName' => self::text($header['PostOrgName'] ?? null),

                'reasonForTransfer' => self::reasonForTransfer(
                    self::text($header['RefDocNo'] ?? null),
                    self::text($header['AgainstName'] ?? null),
                ),
                'description' => self::text($header['Description'] ?? null),
                'baseDocNo' => self::text($header['RefDocNo'] ?? null),
            ],
            'lines' => array_map(static fn ($l) => [
                'lineNo' => (int) ($l['LineId'] ?? 0),

                'sourceDocumentNo' => self::text($l['PTRCode'] ?? null),
                'sourceRefDocNo' => self::text($l['SourceRefDocNo'] ?? null),
                'programme' => self::text($l['Programme Name'] ?? null),
                'productCode' => self::text($l['ProductCode'] ?? null),
                'productDesc' => self::text($l['ProductDesc'] ?? null),
                'batchNo' => self::text($l['BatchNo'] ?? null),
                'dateAcquired' => self::date($l['Acquired Date'] ?? null),
                'expiryDate' => self::date($l['ExpiryDate'] ?? null),
                'rackCode' => self::text($l['BinCode'] ?? null),
                'qty' => self::number($l['Quantity'] ?? null),
                'uom' => self::text($l['DefaultUOMCode'] ?? null),
                'unitPrice' => self::number($l['UnitPrice'] ?? null),
                'amount' => self::number($l['GrossAmount'] ?? null),
                'qtyReceived' => self::number($l['DeliveredQuantity'] ?? null),
            ], $lines),
            'signatories' => [
                'approved' => self::signatory($signatories, 'Approved', 'App'),
                'releasedIssued' => self::signatory($signatories, 'Signatory4', 'Signatory4'),
                'delivered' => self::signatory($signatories, 'Signatory5', 'Signatory5'),
                'received' => self::signatory($signatories, 'Signatory6', 'Signatory6'),
            ],
        ];
    }

    private static function runPrintProc(int $tenantId, string $docId): array
    {
        $pdo = DB::connection('sqlsrv')->getPdo();

        $stmt = $pdo->prepare(sprintf(
            'EXEC [print].[GetOutboundShipmentDetail] @TenantId = %d, @DocId = %d',
            $tenantId,
            (int) $docId,
        ));
        $stmt->execute();

        $rowsets = [];
        do {
            if ($stmt->columnCount() === 0) {
                continue;
            }
            $rows = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $rows[] = $row;
            }
            if ($rows !== []) {
                $rowsets[] = $rows;
            }
        } while ($stmt->nextRowset());

        return $rowsets;
    }

    private static function rowsetWith(array $rowsets, array $columns): array
    {
        foreach ($rowsets as $rows) {
            $keys = array_keys($rows[0]);
            $matches = true;
            foreach ($columns as $column) {
                if (! in_array($column, $keys, true)) {
                    $matches = false;
                    break;
                }
            }
            if ($matches) {
                return $rows;
            }
        }

        return [];
    }

    private static function firstRowsetWith(array $rowsets, array $columns): ?array
    {
        $rows = self::rowsetWith($rowsets, $columns);

        return $rows[0] ?? null;
    }

    private static function signatory(?array $row, string $namePrefix, string $detailPrefix): array
    {
        return [
            'name' => self::text($row[$namePrefix.'Name'] ?? null),
            'designation' => self::text($row[$detailPrefix.'Designation'] ?? null),
            'office' => self::text($row[$detailPrefix.'OfficeName'] ?? null),
        ];
    }

    private static function reasonForTransfer(?string $baseDocNo, ?string $destination): ?string
    {
        if ($destination === null) {
            return null;
        }

        $isAllocation = $baseDocNo !== null && str_contains($baseDocNo, '-AL-');

        return $isAllocation
            ? "Allocation from the program / end-user for {$destination}"
            : "Transfer to {$destination}";
    }

    private static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $date = substr((string) $value, 0, 10);

        return $date === '1753-01-01' ? null : $date;
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return ($text === '' || $text === 'N/A') ? null : $text;
    }

    private static function number(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }
}
