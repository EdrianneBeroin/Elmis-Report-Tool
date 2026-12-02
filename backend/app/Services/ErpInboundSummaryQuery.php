<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;

// Inbound Summary Report (old eLMIS form 6278, print layout template 20119, over [reports].[CommodityReceivedDetail]),
// rewritten filter-first. The old proc read every receipt ever made and all 1.6 million supporting documents
// before filtering, so it ran 63 s for 8 receipts (the web page gives up at ~55 s).
//   1. #R: receipt lines in scope (type 1045, Draft/Released, posted date, receiving warehouse, product, office).
//   2. #D: their stock quantities per batch (serial/batch ledger + stock ledger), same rule as the old proc.
//   3. Lookups only for those lines (names, programme, packing, supporting documents), plus offline receipts.
// Same rows as the old proc: one per receipt line + batch + expiry + VVM + QC status.
class ErpInboundSummaryQuery
{
    private const TOTAL_COLUMN = '__total';

    // One PDF section per receiving office, then posted date and receipt no. Extra columns keep paging stable.
    private const ORDER_BY = 'ORDER BY X.[Office], X.[Posted Date], X.[Receive No], X.[Product Code], X.[Batch No], X.[Expiry Date], X.[Tranche], X.[Quantity]';

    public static function run(
        int $tenantId,
        int $orgId,
        int $userId,
        string $fromDate,
        string $toDate,
        ?string $warehouseIds,
        ?string $productIds,
        ?string $provinceIds,
        ?string $districtIds,
        ?string $llgIds,
        ?string $sdpIds,
        bool $useDefaultOffice,
        int $page = 1,
        int $perPage = 0,
        ?int &$total = null,
        ?string $issuingWarehouseIds = null,
        ?string $supplierIds = null,
        ?string $productGroupIds = null,
    ): array {
        $total = 0;

        $sql = self::build(
            $tenantId, $orgId, $userId,
            self::intList($warehouseIds), self::intList($productIds),
            self::intList($provinceIds), self::intList($districtIds), self::intList($llgIds), self::intList($sdpIds),
            $useDefaultOffice, $page, $perPage,
            self::intList($issuingWarehouseIds), self::intList($supplierIds), self::intList($productGroupIds),
        );

        $pdo = DB::connection('sqlsrv_report')->getPdo();
        $stmt = $pdo->prepare($sql);
        // Dates are bound parameters, never pasted into the SQL text.
        $stmt->bindValue(':from_date', $fromDate);
        $stmt->bindValue(':to_date', $toDate);
        $stmt->execute();

        $rows = [];
        do {
            if ($stmt->columnCount() === 0) {
                continue;
            }
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if ($perPage > 0) {
                    $total = (int) ($row[self::TOTAL_COLUMN] ?? 0);
                    unset($row[self::TOTAL_COLUMN]);
                }
                $rows[] = $row;
            }
        } while ($stmt->nextRowset());

        if ($perPage <= 0) {
            $total = count($rows);
        }

        return $rows;
    }

    public static function build(
        int $tenantId,
        int $orgId,
        int $userId,
        ?string $warehouses,
        ?string $products,
        ?string $provinces,
        ?string $districts,
        ?string $llgs,
        ?string $sdps,
        bool $useDefaultOffice,
        int $page,
        int $perPage,
        ?string $issuingWarehouses = null,
        ?string $suppliers = null,
        ?string $productGroups = null,
    ): string {
        // The same filters for online lines (R = receipt line, K = office of the receiving warehouse) and offline lines (SH).
        $line = [];
        $off = [];
        $add = static function (?string $ids, string $onlineCol, string $offlineCol) use (&$line, &$off): void {
            if ($ids !== null) {
                $line[] = "{$onlineCol} IN ({$ids})";
                $off[] = "{$offlineCol} IN ({$ids})";
            }
        };
        // Warehouse box = the RECEIVING warehouse (the old AdjReasonString); offices = that warehouse's office.
        $add($warehouses, 'R.WarehouseId', 'SH.WarehouseId');
        $add($products, 'R.ProductId', 'SH.ProductId');
        $add($provinces, 'K.ProvinceId', 'SH.ProvinceId');
        $add($districts, 'K.DistrictId', 'SH.DistrictId');
        $add($llgs, 'K.LLGId', 'SH.LLGId');
        $add($sdps, 'K.SDPId', 'SH.SDPId');
        // Issuing Warehouse and Supplier boxes: who the stock was received FROM (old WarehouseString / VendorString).
        $add($issuingWarehouses, 'A.AgainstId', 'SH.AgainstId');
        $add($suppliers, 'A.AgainstId', 'SH.AgainstId');
        // Product Group box (old ProductGroupString).
        if ($productGroups !== null) {
            $line[] = "EXISTS (SELECT 1 FROM [inventory].[Product] PG WITH (NOLOCK)
      WHERE PG.TenantId = R.TenantId AND PG.ProductId = R.ProductId AND PG.ProductGroupId IN ({$productGroups}))";
            $off[] = "SH.ProductGroupId IN ({$productGroups})";
        }

        // Default scope: the user's default office, at that office's own level, read ONCE into variables.
        $declare = '';
        if ($useDefaultOffice) {
            $declare = "
DECLARE @HasDefault BIT = 0, @DefRegion INT = 0, @DefProvince INT = 0, @DefCity INT = 0, @DefOffice INT = 0;
SELECT TOP 1 @HasDefault = 1,
       @DefRegion = ISNULL(UOH.ProvinceId, 0), @DefProvince = ISNULL(UOH.DistrictId, 0),
       @DefCity = ISNULL(UOH.LLGId, 0), @DefOffice = ISNULL(UOH.SDPId, 0)
FROM [admin].[UserOrganization] UO WITH (NOLOCK)
INNER JOIN [org].[OrganizationHierarchy] UOH WITH (NOLOCK)
    ON UO.TenantId = UOH.TenantId AND UO.BussinessUnitId = UOH.OrgId
WHERE UO.TenantId = {$tenantId} AND UO.UserId = {$userId} AND UO.IsDefault = 1;
";
            $scope = static fn (string $p) => "(
    @HasDefault = 0
    OR (@DefOffice <> 0 AND {$p}SDPId = @DefOffice)
    OR (@DefOffice = 0 AND @DefCity <> 0 AND {$p}LLGId = @DefCity)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince <> 0 AND {$p}DistrictId = @DefProvince)
    OR (@DefOffice = 0 AND @DefCity = 0 AND @DefProvince = 0 AND {$p}ProvinceId = @DefRegion)
)";
            $line[] = $scope('K.');
            $off[] = $scope('SH.');
        }

        $lineWhere = $line === [] ? '' : "\n  AND ".implode("\n  AND ", $line);
        $offWhere = $off === [] ? '' : "\n      AND ".implode("\n      AND ", $off);

        $totalColumn = $perPage > 0 ? ', COUNT(*) OVER () AS ['.self::TOTAL_COLUMN.']' : '';
        $paging = '';
        if ($perPage > 0) {
            $offset = max(0, ($page - 1) * $perPage);
            $paging = "\nOFFSET {$offset} ROWS FETCH NEXT {$perPage} ROWS ONLY";
        }

        return str_replace(
            ['{{DECLARE}}', '{{TENANT_ID}}', '{{ORG_ID}}', '{{USER_ID}}', '{{LINE_WHERE}}', '{{OFF_WHERE}}', '{{TOTAL_COLUMN}}', '{{ORDER_BY}}', '{{PAGING}}'],
            [$declare, (string) $tenantId, (string) $orgId, (string) $userId, $lineWhere, $offWhere, $totalColumn, self::ORDER_BY, $paging],
            self::sql(),
        );
    }

    // Only digits are allowed into the SQL text (stops SQL injection).
    private static function intList(?string $ids): ?string
    {
        if ($ids === null || trim($ids) === '') {
            return null;
        }

        $parts = array_filter(array_map('trim', explode(',', $ids)), static fn ($v) => $v !== '');
        foreach ($parts as $part) {
            if (preg_match('/^\d{1,19}$/', $part) !== 1) {
                throw new \InvalidArgumentException('Report scope id list must contain only integers.');
            }
        }

        return $parts === [] ? null : implode(',', $parts);
    }

    public static function sql(): string
    {
        return <<<'INBOUNDSUMMARY'
SET NOCOUNT ON;
DECLARE @TimeOffset INT = ISNULL((SELECT TimeOffset FROM [admin].[User] WITH (NOLOCK)
                                  WHERE TenantId = {{TENANT_ID}} AND UserId = {{USER_ID}}), 0);
-- The user picks local dates; PostedDate is stored in UTC, so shift by the user's time offset.
DECLARE @FromUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, CAST(:from_date AS DATETIME));
DECLARE @ToUtc DATETIME = DATEADD(MINUTE, -@TimeOffset, DATEADD(DAY, 1, CAST(:to_date AS DATETIME)));
{{DECLARE}}
-- 1. Receipt lines in scope FIRST (Draft = 1, Released = 3, like the old proc).
SELECT A.DocId, A.DocNo, A.DocDate, A.PostedDate, A.AgainstId, A.DocStatus, A.CreatedUserId, A.CurrencyId, A.ExchangeRate
     , R.LineId, R.ProductId, R.UnitCost, R.Qty AS LineQty, R.RefDocNo, R.RefDocId, R.Tranche
     , R.PackingUnitId, R.DeliveryModeId, R.DeliveryTermId
     , W.BusinessUnitId
INTO #R
FROM [common].[TransactionHeader] A WITH (NOLOCK)
INNER JOIN [common].[TransactionDetail] R WITH (NOLOCK)
    ON R.TenantId = A.TenantId AND R.DocId = A.DocId
INNER JOIN [inventory].[Warehouse] W WITH (NOLOCK)
    ON W.TenantId = R.TenantId AND W.WarehouseId = R.WarehouseId
INNER JOIN [org].[OrganizationHierarchy] K WITH (NOLOCK)
    ON K.TenantId = A.TenantId AND K.OrgId = W.BusinessUnitId
WHERE A.TenantId = {{TENANT_ID}}
  AND A.OrgId = {{ORG_ID}}
  AND A.DocType = 1045
  AND A.DocStatus IN (1, 3)
  AND A.PostedDate >= @FromUtc AND A.PostedDate < @ToUtc{{LINE_WHERE}}
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_R ON #R(DocId, LineId);

-- 2. Quantities per batch for those lines only, same rule as the old proc:
--    the serial/batch ledger drives, the stock ledger (no rack transfers) adds QC status and unit cost.
SELECT AA.DocId, AA.LineId, AA.ProductId, AA.BatchNo, AA.ExpiryDate, AA.VVMId, AA.RackId, AA.WarehouseId, AA.ProgrammeId
     , AA.QcStatus, SUM(AA.Qty) AS Qty, AVG(AA.UnitCost) AS UnitCost
INTO #T1
FROM [inventory].[StockTransaction] AA WITH (NOLOCK)
WHERE AA.TenantId = {{TENANT_ID}} AND AA.DocType = 1045 AND AA.RackTransferId = 0
  AND AA.DocId IN (SELECT DocId FROM #R)
GROUP BY AA.DocId, AA.LineId, AA.ProductId, AA.BatchNo, AA.ExpiryDate, AA.VVMId, AA.RackId, AA.WarehouseId, AA.ProgrammeId, AA.QcStatus
OPTION (RECOMPILE);

SELECT ISNULL(A.DocId, SB.DocId) AS DocId, ISNULL(A.LineId, SB.LineId) AS LineId, ISNULL(A.ProductId, SB.ProductId) AS ProductId
     , ISNULL(A.BatchNo, SB.BatchNo) AS BatchNo, ISNULL(A.ExpiryDate, SB.ExpiryDate) AS ExpiryDate
     , ISNULL(A.VVMId, SB.VVMId) AS VVMId, ISNULL(A.WarehouseId, SB.WarehouseId) AS WarehouseId
     , ISNULL(A.ProgrammeId, SB.ProgrammeId) AS ProgrammeId, SB.ManufactureId
     , ISNULL(CAST(A.QcStatus AS INT), -1) AS QcStatusId
     , SUM(ISNULL(A.Qty, SB.Qty)) AS Qty, AVG(A.UnitCost) AS UnitCost
INTO #D
FROM (
    SELECT SBB.DocId, SBB.LineId, SBB.ProductId, SBB.BatchNo, SBB.ExpiryDate, SBB.VVMId, SBB.RackId, SBB.WarehouseId
         , SBB.ProgrammeId, SBB.ManufactureId, SUM(SBB.Qty) AS Qty
    FROM [inventory].[SerialBatchTransaction] SBB WITH (NOLOCK)
    WHERE SBB.TenantId = {{TENANT_ID}} AND SBB.DocType = 1045 AND SBB.IsValid = 1
      AND SBB.DocId IN (SELECT DocId FROM #R)
    GROUP BY SBB.DocId, SBB.LineId, SBB.ProductId, SBB.BatchNo, SBB.ExpiryDate, SBB.VVMId, SBB.RackId, SBB.WarehouseId
           , SBB.ProgrammeId, SBB.ManufactureId
) SB
LEFT JOIN #T1 A
    ON A.DocId = SB.DocId AND A.LineId = SB.LineId AND A.ProductId = SB.ProductId AND A.WarehouseId = SB.WarehouseId
   AND A.BatchNo = SB.BatchNo AND A.RackId = SB.RackId AND A.VVMId = SB.VVMId AND A.ProgrammeId = SB.ProgrammeId
GROUP BY ISNULL(A.DocId, SB.DocId), ISNULL(A.LineId, SB.LineId), ISNULL(A.ProductId, SB.ProductId)
       , ISNULL(A.BatchNo, SB.BatchNo), ISNULL(A.ExpiryDate, SB.ExpiryDate), ISNULL(A.VVMId, SB.VVMId)
       , ISNULL(A.WarehouseId, SB.WarehouseId), ISNULL(A.ProgrammeId, SB.ProgrammeId), SB.ManufactureId
       , ISNULL(CAST(A.QcStatus AS INT), -1);
CREATE CLUSTERED INDEX IX_D ON #D(DocId, LineId);

-- 3a. "Received from" names: suppliers (only those with a supplier group, like the old proc) and warehouses,
--     ONE row per id, this org only.
SELECT Y.AgainstId, Y.AgainstName
INTO #Ag
FROM (
    SELECT X.*, ROW_NUMBER() OVER (PARTITION BY X.AgainstId ORDER BY X.Pick) AS RN
    FROM (
        SELECT A.VendorId AS AgainstId, A.VendorName AS AgainstName, 1 AS Pick
        FROM [purchase].[Vendor] A WITH (NOLOCK)
        INNER JOIN [system].[ListValue] B WITH (NOLOCK)
            ON B.TenantId = A.TenantId AND B.OrgId = A.OrgId AND B.ListValueId = A.VendorGroupId AND B.ListId = 29
        WHERE A.TenantId = {{TENANT_ID}} AND A.OrgId = {{ORG_ID}} AND A.VendorId IN (SELECT AgainstId FROM #R)
        UNION ALL
        SELECT A.WarehouseId, A.WarehouseName, 2
        FROM [inventory].[Warehouse] A WITH (NOLOCK)
        WHERE A.TenantId = {{TENANT_ID}} AND A.WarehouseId IN (SELECT AgainstId FROM #R)
    ) X
) Y
WHERE Y.RN = 1;
CREATE CLUSTERED INDEX IX_Ag ON #Ag(AgainstId);

-- 3b. NOD / RFI numbers of these receipts and PTR numbers of their source documents: ONE row per number.
SELECT DISTINCT SD.DocId, SD.ActionId, SD.TranNo
INTO #SD
FROM [common].[SupportingDocuments] SD WITH (NOLOCK)
WHERE SD.TenantId = {{TENANT_ID}}
  AND ((SD.ActionId IN (7, 8) AND SD.DocId IN (SELECT DocId FROM #R))
    OR (SD.ActionId = 1 AND SD.DocId IN (SELECT RefDocId FROM #R)))
OPTION (RECOMPILE);
CREATE CLUSTERED INDEX IX_SD ON #SD(DocId, ActionId);

-- 4. Rows, plus offline (mobile) receipts, one page.
SELECT X.*{{TOTAL_COLUMN}}
FROM (
    -- Only the columns the screen and the print use.
    SELECT R.DocNo AS [Receive No]
         , DATEADD(MINUTE, @TimeOffset, R.DocDate) AS [Receive Date]
         , DATEADD(MINUTE, @TimeOffset, R.PostedDate) AS [Posted Date]
         , C.AgainstName AS [Supplier Name]
         , TD.[Description] AS [Programme Name]
         , R.RefDocNo AS [Reference Document No]
         , S.ProductCode AS [Product Code], S.ProductDesc AS [Product Description]
         , ISNULL(D.BatchNo, '') AS [Batch No], D.ExpiryDate AS [Expiry Date]
         , SUM(D.Qty) AS [Quantity], Z.ListValue AS [UOM]
         , CASE WHEN ISNULL(D.UnitCost, 0) = 0 THEN ROUND(R.UnitCost, G.[Decimals])
                ELSE ROUND(D.UnitCost / IIF(R.ExchangeRate = 0, 1, R.ExchangeRate), G.[Decimals]) END AS [Cost Per Unit]
         , ISNULL(SUM((CASE WHEN ISNULL(D.UnitCost, 0) = 0 THEN R.UnitCost ELSE D.UnitCost END) * D.Qty), 0) AS [Total Cost]
         , ROUND(R.LineQty / CASE WHEN ISNULL(TPD.PackingQty, 0) = 0 THEN 1 ELSE TPD.PackingQty END, 0) AS [Pack Qty]
         , CASE WHEN S.IsMultiLevelPacking = 1
                THEN ISNULL(TPD.[Length], 0) * CASE ISNULL(TPD.LengthUOM, 0) WHEN 1 THEN 0.1 WHEN 3 THEN 10 WHEN 4 THEN 100 WHEN 5 THEN 100000 ELSE 1 END
                ELSE ISNULL(S.[Length], 0) * CASE ISNULL(S.LengthUOM, 0) WHEN 1 THEN 0.1 WHEN 3 THEN 10 WHEN 4 THEN 100 WHEN 5 THEN 100000 ELSE 1 END END AS [Length]
         , CASE WHEN S.IsMultiLevelPacking = 1
                THEN ISNULL(TPD.Width, 0) * CASE ISNULL(TPD.WidthUOM, 0) WHEN 1 THEN 0.1 WHEN 3 THEN 10 WHEN 4 THEN 100 WHEN 5 THEN 100000 ELSE 1 END
                ELSE ISNULL(S.Width, 0) * CASE ISNULL(S.WidthUOM, 0) WHEN 1 THEN 0.1 WHEN 3 THEN 10 WHEN 4 THEN 100 WHEN 5 THEN 100000 ELSE 1 END END AS [Width]
         , CASE WHEN S.IsMultiLevelPacking = 1
                THEN ISNULL(TPD.Height, 0) * CASE ISNULL(TPD.HeightUOM, 0) WHEN 1 THEN 0.1 WHEN 3 THEN 10 WHEN 4 THEN 100 WHEN 5 THEN 100000 ELSE 1 END
                ELSE ISNULL(S.Height, 0) * CASE ISNULL(S.HeightUOM, 0) WHEN 1 THEN 0.1 WHEN 3 THEN 10 WHEN 4 THEN 100 WHEN 5 THEN 100000 ELSE 1 END END AS [Height]
         , CASE WHEN S.IsMultiLevelPacking = 1 THEN ISNULL(TPD.GrossWeight, 0) ELSE ISNULL(S.GrossWeight, 0) END AS [Gross Weight]
         , R.Tranche AS [Tranche]
         , CASE D.QcStatusId WHEN 1 THEN 'QC Pending' WHEN 2 THEN 'QC Pass' WHEN 0 THEN 'QC Pass' WHEN 3 THEN 'QC Failed'
                WHEN 4 THEN 'Hold' WHEN 5 THEN 'Batch Recalled' ELSE 'N/A' END AS [QC Status]
         , CU.UserName AS [Created User]
         , B.EngOrgName AS [Office]
    FROM #R R
    INNER JOIN #D D ON D.DocId = R.DocId AND D.LineId = R.LineId AND D.ProductId = R.ProductId
    INNER JOIN #Ag C ON C.AgainstId = R.AgainstId
    INNER JOIN [org].[Organization] B WITH (NOLOCK) ON B.TenantId = {{TENANT_ID}} AND B.OrgId = R.BusinessUnitId
    INNER JOIN [inventory].[Product] S WITH (NOLOCK) ON S.TenantId = {{TENANT_ID}} AND S.ProductId = R.ProductId
    -- The old proc's required lookups (a receipt line without them is left out there too).
    INNER JOIN [system].[ListValue] P WITH (NOLOCK)
        ON P.TenantId = {{TENANT_ID}} AND P.OrgId = {{ORG_ID}} AND P.ListId = 10 AND P.ListValueId = R.DocStatus
    INNER JOIN [system].[ListValue] Z WITH (NOLOCK)
        ON Z.TenantId = {{TENANT_ID}} AND Z.OrgId = {{ORG_ID}} AND Z.ListId = 88 AND Z.ListValueId = S.UOMId
    INNER JOIN [admin].[User] CU WITH (NOLOCK) ON CU.TenantId = {{TENANT_ID}} AND CU.UserId = R.CreatedUserId
    INNER JOIN [purchase].[Donor] TD WITH (NOLOCK)
        ON TD.TenantId = {{TENANT_ID}} AND TD.DonorId = D.ProgrammeId AND TD.DocType = 1280
    INNER JOIN [finance].[Currency] G WITH (NOLOCK) ON G.TenantId = {{TENANT_ID}} AND G.CurrencyId = R.CurrencyId
    OUTER APPLY (SELECT TOP 1 T.PackingQty, T.[Length], T.Width, T.Height, T.LengthUOM, T.WidthUOM, T.HeightUOM, T.GrossWeight
                 FROM [inventory].[ProductPackingDetails] T WITH (NOLOCK)
                 WHERE T.TenantId = {{TENANT_ID}} AND T.ProductId = R.ProductId AND T.UOMId = R.PackingUnitId
                 ORDER BY T.PackingLevel) TPD
    -- PTR / NOD / RFI are not shown, but the old proc lists one row per number, so they stay in the GROUP BY.
    LEFT JOIN #SD NOD ON NOD.DocId = R.DocId AND NOD.ActionId = 7
    LEFT JOIN #SD RFI ON RFI.DocId = R.DocId AND RFI.ActionId = 8
    LEFT JOIN #SD PTR ON PTR.DocId = R.RefDocId AND PTR.ActionId = 1
    WHERE EXISTS (SELECT 1 FROM [system].[ListValue] T WITH (NOLOCK)
                  WHERE T.TenantId = {{TENANT_ID}} AND T.OrgId = {{ORG_ID}} AND T.ListId = 27 AND T.ListValueId = S.ProductGroupId)
      AND EXISTS (SELECT 1 FROM [system].[ListValue] T WITH (NOLOCK)
                  WHERE T.TenantId = {{TENANT_ID}} AND T.OrgId = {{ORG_ID}} AND T.ListId = 88 AND T.ListValueId = S.ReportingUOMId)
      AND EXISTS (SELECT 1 FROM [system].[ListValue] T WITH (NOLOCK)
                  WHERE T.TenantId = {{TENANT_ID}} AND T.OrgId = {{ORG_ID}} AND T.ListId = 18 AND T.ListValueId = R.DeliveryModeId)
      AND EXISTS (SELECT 1 FROM [system].[ListValue] T WITH (NOLOCK)
                  WHERE T.TenantId = {{TENANT_ID}} AND T.OrgId = {{ORG_ID}} AND T.ListId = 17 AND T.ListValueId = R.DeliveryTermId)
    GROUP BY R.DocId, R.DocNo, R.DocDate, R.PostedDate, C.AgainstName, TD.[Description], R.RefDocNo
           , PTR.TranNo, NOD.TranNo, RFI.TranNo
           , R.LineId, S.ProductCode, S.ProductDesc, D.BatchNo, D.ExpiryDate, D.VVMId, D.ManufactureId, Z.ListValue
           , D.UnitCost, R.UnitCost, R.ExchangeRate, G.[Decimals], R.LineQty
           , TPD.PackingQty, TPD.[Length], TPD.Width, TPD.Height, TPD.LengthUOM, TPD.WidthUOM, TPD.HeightUOM, TPD.GrossWeight
           , S.IsMultiLevelPacking, S.[Length], S.Width, S.Height, S.LengthUOM, S.WidthUOM, S.HeightUOM, S.GrossWeight
           , R.Tranche, D.QcStatusId, CU.UserName, B.EngOrgName

    UNION ALL

    -- Offline (mobile) receipts: already flat in their own table (the old proc filters them by shipment date).
    SELECT SH.[Shipment No], DATEADD(MINUTE, @TimeOffset, SH.[Shipment Date]), DATEADD(MINUTE, @TimeOffset, SH.[Posted Date])
         , SH.[Against Name], '', SH.[Reference Document No]
         , SH.[Product Code], SH.[Product Description], CAST(ISNULL(SH.[BatchNo], '') AS NVARCHAR(50)), SH.[ExpiryDate]
         , SH.[Quantity], SH.[UOM], SH.[Cost Per Unit], SH.[Total Cost]
         , 0, 0, 0, 0, 0, 0, 'QC Pass', SH.[Created User]
         , SH.[Post Business Unit Name]
    FROM [schedule].[CommodityReceivedDetailMobileOffline] SH WITH (NOLOCK)
    WHERE SH.TenantId = {{TENANT_ID}}
      AND SH.[Shipment Date] >= @FromUtc AND SH.[Shipment Date] < @ToUtc{{OFF_WHERE}}
) X
{{ORDER_BY}}{{PAGING}}
OPTION (RECOMPILE);
INBOUNDSUMMARY;
    }
}
