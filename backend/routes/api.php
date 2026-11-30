<?php

use App\Http\Controllers\A10ReportController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\BatchWiseStatementController;
use App\Http\Controllers\CurrentStockStatusController;
use App\Http\Controllers\DispenseReportController;
use App\Http\Controllers\DisposeDetailReportController;
use App\Http\Controllers\NearExpiryReportController;
use App\Http\Controllers\PropertyTransferReportController;
use App\Http\Controllers\ReceiveStatusReportController;
use App\Http\Controllers\ReportFilterOptionsController;
use App\Http\Controllers\ReportTemplateController;
use App\Http\Controllers\RequisitionReportController;
use App\Http\Controllers\StockDetailReportController;
use App\Http\Controllers\WarehouseDetailsReportController;
use App\Http\Controllers\UserStatusReportController;
use App\Http\Controllers\OrgHierarchyReportController;
use App\Http\Controllers\FundingSourceReportController;
use App\Http\Controllers\ProgrammeReportController;
use App\Http\Controllers\ManufacturerReportController;
use App\Http\Controllers\PurchaseReturnReportController;
use App\Http\Controllers\VendorReportController;
use App\Http\Controllers\CommodityIssueReportController;
use App\Http\Controllers\CommodityReceiveSummaryReportController;
use App\Http\Controllers\CommodityIssueSummaryReportController;
use App\Http\Controllers\StockSummaryReportController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);
    Route::get('/reports/filters/periods', [ReportFilterOptionsController::class, 'periods']);
    Route::get('/reports/filters/warehouses', [ReportFilterOptionsController::class, 'warehouses']);
    Route::get('/reports/filters/products', [ReportFilterOptionsController::class, 'products']);
    Route::get('/reports/filters/organizations', [ReportFilterOptionsController::class, 'organizations']);
    Route::get('/reports/{reportKey}/templates', [ReportTemplateController::class, 'index']);
    Route::post('/reports/{reportKey}/templates', [ReportTemplateController::class, 'store']);
    Route::get('/reports/a10-monthly-inventory/data', [A10ReportController::class, 'show']);
    Route::get('/reports/current-stock-status/data', [CurrentStockStatusController::class, 'show']);
    Route::get('/reports/near-expiry/data', [NearExpiryReportController::class, 'show']);
    Route::get('/reports/stock-detail/data', [StockDetailReportController::class, 'show']);
    Route::get('/reports/dispense/fiscal-years', [DispenseReportController::class, 'fiscalYears']);
    Route::get('/reports/dispense/data', [DispenseReportController::class, 'show']);
    Route::get('/reports/pending-receive/data', [ReceiveStatusReportController::class, 'pending']);
    Route::get('/reports/receive-status/data', [ReceiveStatusReportController::class, 'detailed']);
    Route::get('/reports/dispose-detail/data', [DisposeDetailReportController::class, 'show']);
    Route::get('/reports/batch-wise-statement/data', [BatchWiseStatementController::class, 'show']);
    Route::get('/reports/in-transit/data', [RequisitionReportController::class, 'inTransit']);
    Route::get('/reports/requisition-summary/data', [RequisitionReportController::class, 'summary']);
    Route::get('/reports/property-transfer/documents', [PropertyTransferReportController::class, 'index']);
    Route::get('/reports/property-transfer/{docId}', [PropertyTransferReportController::class, 'show']);

    Route::get('/reports/warehouse-details/data', [WarehouseDetailsReportController::class, 'show']);
    Route::get('/reports/filters/locations', [ReportFilterOptionsController::class, 'locations']);
    Route::get('/reports/user-status/data', [UserStatusReportController::class, 'show']);
    Route::get('/reports/org-hierarchy/data', [OrgHierarchyReportController::class, 'show']);
    Route::get('/reports/funding-source/data', [FundingSourceReportController::class, 'show']);
    Route::get('/reports/programme/data', [ProgrammeReportController::class, 'show']);
    Route::get('/reports/manufacturer/data', [ManufacturerReportController::class, 'show']);
    Route::get('/reports/purchase-return/data', [PurchaseReturnReportController::class, 'show']);
    Route::get('/reports/vendor/data', [VendorReportController::class, 'show']);
    Route::get('/reports/commodity-issue/data', [CommodityIssueReportController::class, 'show']);
    Route::get('/reports/commodity-receive-summary/data', [CommodityReceiveSummaryReportController::class, 'show']);
    Route::get('/reports/commodity-issue-summary/data', [CommodityIssueSummaryReportController::class, 'show']);
    Route::get('/reports/stock-summary/data', [StockSummaryReportController::class, 'show']);
});
