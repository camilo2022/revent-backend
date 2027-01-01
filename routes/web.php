<?php

use App\Http\Controllers\Integration\AccountPayableSiigoController;
use App\Http\Controllers\Integration\InventoryFilterSiigoController;
use App\Http\Controllers\Integration\InventorySiigoController;
use App\Http\Controllers\Integration\Invoice360SiigoController;
use App\Http\Controllers\Integration\InvoicePurchaseOrderSiigoController;
use App\Http\Controllers\Integration\InvoiceSiigoController;
use App\Http\Controllers\Integration\PurchaseSiigoController;
use App\Http\Controllers\Integration\SiigoController;
use App\Http\Controllers\Integration\SyncUnicoSiigoController;
use App\Http\Controllers\Integration\MasiveTransferSiigoController;
use App\Http\Controllers\Integration\ProductTraceabilitySiigoController;
use App\Http\Controllers\Integration\MasivePurchaseOrderSiigoController;
use App\Http\Controllers\Integration\PhotoProductSiigoController;
use App\Http\Controllers\Integration\SearchDocumentSiigoController;
use App\Http\Controllers\Integration\CustomerSalesSiigoController;
use App\Http\Controllers\Integration\TransferApprovalSiigoController;
use App\Http\Controllers\Integration\EffiSyncSiigoController;
use App\Http\Controllers\Integration\SalesBudgetSiigoController;
use App\Http\Controllers\Integration\SalesComplianceSiigoController;
use App\Http\Controllers\Integration\SalesComparisonSiigoController;
use App\Http\Controllers\Integration\PendingTransfersSiigoController;
use App\Http\Controllers\Integration\ConversionController;
use App\Http\Controllers\Integration\SalesInventorySiigoController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/home', function () {
    return view('integration.home');
})->name('home');

// Sincronización de la bodega WEB de Siigo con Effi (cuadre y plan solo consultan; la sincronización escribe en Effi y está apagada por defecto)
Route::get('/siigo/effi_sync', [EffiSyncSiigoController::class, 'index'])->name('siigo.effi_sync');
Route::post('/siigo/effi_sync/compare', [EffiSyncSiigoController::class, 'compare'])->name('siigo.effi_sync_compare');
Route::post('/siigo/effi_sync/plan', [EffiSyncSiigoController::class, 'plan'])->name('siigo.effi_sync_plan');
Route::post('/siigo/effi_sync/sync', [EffiSyncSiigoController::class, 'sync'])->name('siigo.effi_sync_sync');
Route::get('/siigo/effi_sync/status', [EffiSyncSiigoController::class, 'status'])->name('siigo.effi_sync_status');
Route::get('/siigo/effi_sync/running', [EffiSyncSiigoController::class, 'running'])->name('siigo.effi_sync_running');

Route::get('/siigo/export_inventory', [InventorySiigoController::class, 'export_inventory'])->name('siigo.export_inventory');
Route::post('/siigo/export_inventory_download', [InventorySiigoController::class, 'export_inventory_download'])->name('siigo.export_inventory_download');

Route::get('/siigo/export_invoice', [InvoiceSiigoController::class, 'export_invoice'])->name('siigo.export_invoice');
Route::post('/siigo/export_invoice_download', [InvoiceSiigoController::class, 'export_invoice_download'])->name('siigo.export_invoice_download');
Route::get('/siigo/export_invoice/cache_status', [InvoiceSiigoController::class, 'export_invoice_cache_status'])->middleware('throttle:30,1')->name('siigo.export_invoice_cache_status');

Route::get('/siigo/export_invoice_360', [Invoice360SiigoController::class, 'export_invoice_360'])->name('siigo.export_invoice_360');
Route::post('/siigo/export_invoice_360_download', [Invoice360SiigoController::class, 'export_invoice_360_download'])->name('siigo.export_invoice_360_download');

Route::get('/siigo/export_purchase', [PurchaseSiigoController::class, 'export_purchase'])->name('siigo.export_purchase');
Route::post('/siigo/export_purchase_download', [PurchaseSiigoController::class, 'export_purchase_download'])->name('siigo.export_purchase_download');

Route::get('/siigo/sync_unico', [SiigoController::class, 'sync'])->name('siigo.sync');
Route::get('/siigo/sync_unico/manual', [SyncUnicoSiigoController::class, 'index'])->name('siigo.sync_unico_manual');
Route::post('/siigo/sync_unico/manual', [SyncUnicoSiigoController::class, 'run'])->name('siigo.sync_unico_run');

Route::get('/siigo/masive_transfer', [MasiveTransferSiigoController::class, 'masive_transfer'])->name('siigo.masive_transfer');
Route::post('/siigo/masive_transfer_upload', [MasiveTransferSiigoController::class, 'masive_transfer_upload'])->name('siigo.masive_transfer_upload');
Route::post('/siigo/masive_transfer_format', [MasiveTransferSiigoController::class, 'masive_transfer_format'])->name('siigo.masive_transfer_format');

Route::get('/siigo/product_traceability', [ProductTraceabilitySiigoController::class, 'product_traceability'])->name('siigo.product_traceability');
Route::post('/siigo/product_traceability_search', [ProductTraceabilitySiigoController::class, 'product_traceability_search'])->name('siigo.product_traceability_search');
Route::post('/siigo/product_traceability_download', [ProductTraceabilitySiigoController::class, 'product_traceability_download'])->name('siigo.product_traceability_download');

Route::get('/siigo/masive_purchase_order', [MasivePurchaseOrderSiigoController::class, 'masive_purchase_order'])->name('siigo.masive_purchase_order');
Route::post('/siigo/masive_purchase_order_upload', [MasivePurchaseOrderSiigoController::class, 'masive_purchase_order_upload'])->name('siigo.masive_purchase_order_upload');
Route::post('/siigo/masive_purchase_order_format', [MasivePurchaseOrderSiigoController::class, 'masive_purchase_order_format'])->name('siigo.masive_purchase_order_format');

Route::get('/siigo/product_photo', [PhotoProductSiigoController::class, 'product_photo'])->name('siigo.product_photo');
Route::post('/siigo/product_photo_search', [PhotoProductSiigoController::class, 'product_photo_search'])->name('siigo.product_photo_search');
Route::post('/siigo/product_photo_upload', [PhotoProductSiigoController::class, 'product_photo_upload'])->name('siigo.product_photo_upload');
Route::post('/siigo/product_photo_delete', [PhotoProductSiigoController::class, 'product_photo_delete'])->name('siigo.product_photo_delete');
Route::post('/siigo/product_photo_bulk_upload', [PhotoProductSiigoController::class, 'product_photo_bulk_upload'])->name('siigo.product_photo_bulk_upload');
Route::get('/product_photo/explorer', [PhotoProductSiigoController::class, 'product_photo_explorer'])->name('siigo.product_photo_explorer');
Route::post('/product_photo/explorer/folder', [PhotoProductSiigoController::class, 'product_photo_explorer_create_folder'])->name('siigo.product_photo_explorer_create_folder');
Route::post('/product_photo/explorer/upload', [PhotoProductSiigoController::class, 'product_photo_explorer_upload'])->name('siigo.product_photo_explorer_upload');
Route::post('/product_photo/explorer/delete', [PhotoProductSiigoController::class, 'product_photo_explorer_delete'])->name('siigo.product_photo_explorer_delete');

Route::get('/siigo/account_payable/access', [AccountPayableSiigoController::class, 'account_payable_access'])->name('siigo.account_payable_access');
Route::post('/siigo/account_payable/access', [AccountPayableSiigoController::class, 'account_payable_send_access_link'])->middleware('throttle:5,1')->name('siigo.account_payable_send_access_link');
Route::get('/siigo/account_payable', [AccountPayableSiigoController::class, 'account_payable'])->middleware('signed')->name('siigo.account_payable');
Route::get('/siigo/accounts_payable_providers', [AccountPayableSiigoController::class, 'accounts_payable_providers'])->name('siigo.accounts_payable_providers');
Route::get('/siigo/account_payable/payments_weekly', [AccountPayableSiigoController::class, 'account_payable_payments_weekly'])->name('siigo.account_payable.payments_weekly');
Route::get('/siigo/account_payable/{accountId}/documents', [AccountPayableSiigoController::class, 'account_payable_documents'])->name('siigo.account_payable.documents');
Route::get('/siigo/payment_html/{acEntryId}', [AccountPayableSiigoController::class, 'payment_html'])->name('siigo.payment_html');
Route::post('/siigo/accounts_payment', [AccountPayableSiigoController::class, 'accounts_payment'])->name('siigo.accounts_payment');
Route::post('/siigo/accounts_advance', [AccountPayableSiigoController::class, 'accounts_advance'])->name('siigo.accounts_advance');
Route::post('/siigo/accounts_conciliation', [AccountPayableSiigoController::class, 'accounts_conciliation'])->name('siigo.accounts_conciliation');

Route::get('/siigo/inventory_filter/access', [InventoryFilterSiigoController::class, 'inventory_filter_access'])->name('siigo.inventory_filter_access');
Route::post('/siigo/inventory_filter/access', [InventoryFilterSiigoController::class, 'inventory_filter_send_access_link'])->middleware('throttle:5,1')->name('siigo.inventory_filter_send_access_link');
Route::get('/siigo/inventory_filter', [InventoryFilterSiigoController::class, 'inventory_filter'])/*->middleware('signed')*/->name('siigo.inventory_filter');
Route::post('/siigo/inventory_filter_search', [InventoryFilterSiigoController::class, 'inventory_filter_search'])->name('siigo.inventory_filter_search');
Route::get('/siigo/inventory_filter_images', [InventoryFilterSiigoController::class, 'inventory_filter_images'])->name('siigo.inventory_filter_images');
Route::post('/siigo/inventory_filter_all_warehouses', [InventoryFilterSiigoController::class, 'inventory_filter_all_warehouses'])->name('siigo.inventory_filter_all_warehouses');

Route::get('/siigo/invoice_purchase_order/reception', [InvoicePurchaseOrderSiigoController::class, 'invoice_purchase_order_reception'])->name('siigo.invoice_purchase_order_reception');
Route::get('/siigo/invoice_purchase_order/search', [InvoicePurchaseOrderSiigoController::class, 'invoice_purchase_order_search'])->name('siigo.invoice_purchase_order_search');
Route::post('/siigo/invoice_purchase_order/confirmed', [InvoicePurchaseOrderSiigoController::class, 'invoice_purchase_order_confirmed'])->name('siigo.invoice_purchase_order_confirmed');
Route::get('/siigo/invoice_purchase_order/access', [InvoicePurchaseOrderSiigoController::class, 'invoice_purchase_order_access'])->name('siigo.invoice_purchase_order_access');
Route::post('/siigo/invoice_purchase_order/access', [InvoicePurchaseOrderSiigoController::class, 'invoice_purchase_order_send_access_link'])->middleware('throttle:5,1')->name('siigo.invoice_purchase_order_send_access_link');
Route::get('/siigo/invoice_purchase_order', [InvoicePurchaseOrderSiigoController::class, 'invoice_purchase_order'])->middleware('signed')->name('siigo.invoice_purchase_order');
Route::get('/siigo/invoice_purchase_order/documents', [InvoicePurchaseOrderSiigoController::class, 'invoice_purchase_order_documents'])->name('siigo.invoice_purchase_order_documents');
Route::get('/siigo/invoice_purchase_order_missing_download', [InvoicePurchaseOrderSiigoController::class, 'invoice_purchase_order_missing_download'])->name('siigo.invoice_purchase_order_missing_download');

Route::get('/siigo/transfer_approval', [TransferApprovalSiigoController::class, 'transfer_approval'])->name('siigo.transfer_approval');
Route::post('/siigo/transfer_approval/search', [TransferApprovalSiigoController::class, 'transfer_approval_search'])->name('siigo.transfer_approval_search');
Route::post('/siigo/transfer_approval/confirm', [TransferApprovalSiigoController::class, 'transfer_approval_confirm'])->name('siigo.transfer_approval_confirm');

Route::get('/siigo/customer_sales', [CustomerSalesSiigoController::class, 'customer_sales'])->name('siigo.customer_sales');
Route::post('/siigo/customer_sales/search', [CustomerSalesSiigoController::class, 'customer_sales_search'])->name('siigo.customer_sales_search');

// Cumplimiento del presupuesto de ventas (tablero) y carga del presupuesto: solo con enlace firmado de 24 horas
Route::get('/siigo/sales_compliance/access', [SalesComplianceSiigoController::class, 'sales_compliance_access'])->name('siigo.sales_compliance_access');
Route::post('/siigo/sales_compliance/access', [SalesComplianceSiigoController::class, 'sales_compliance_send_access_link'])->middleware('throttle:5,1')->name('siigo.sales_compliance_send_access_link');
Route::get('/siigo/sales_compliance', [SalesComplianceSiigoController::class, 'sales_compliance'])->middleware('signed')->name('siigo.sales_compliance');
Route::get('/siigo/sales_compliance/data', [SalesComplianceSiigoController::class, 'sales_compliance_data'])->middleware('signed:date,stores,compare')->name('siigo.sales_compliance_data');
Route::get('/siigo/sales_compliance/accumulated', [SalesComplianceSiigoController::class, 'sales_compliance_accumulated'])->middleware('signed:date,stores,base')->name('siigo.sales_compliance_accumulated');
Route::get('/siigo/sales_compliance/cuts', [SalesComplianceSiigoController::class, 'sales_compliance_cuts'])->middleware('signed:date,stores')->name('siigo.sales_compliance_cuts');
Route::get('/siigo/sales_compliance/visitors', [SalesComplianceSiigoController::class, 'sales_compliance_visitors'])->middleware('signed:date')->name('siigo.sales_compliance_visitors');

// Comparativo de ventas por tienda (mes al corte frente al mes anterior y al año pasado): solo con enlace firmado de 24 horas
Route::get('/siigo/sales_comparison/access', [SalesComparisonSiigoController::class, 'sales_comparison_access'])->name('siigo.sales_comparison_access');
Route::post('/siigo/sales_comparison/access', [SalesComparisonSiigoController::class, 'sales_comparison_send_access_link'])->middleware('throttle:5,1')->name('siigo.sales_comparison_send_access_link');
Route::get('/siigo/sales_comparison', [SalesComparisonSiigoController::class, 'sales_comparison'])->middleware('signed')->name('siigo.sales_comparison');
Route::get('/siigo/sales_comparison/data', [SalesComparisonSiigoController::class, 'sales_comparison_data'])->middleware('signed:month,base,cut')->name('siigo.sales_comparison_data');

// Traslados por recepcionar (notas en tránsito con unidades pendientes): solo con enlace firmado de 24 horas
Route::get('/siigo/pending_transfers/access', [PendingTransfersSiigoController::class, 'pending_transfers_access'])->name('siigo.pending_transfers_access');
Route::post('/siigo/pending_transfers/access', [PendingTransfersSiigoController::class, 'pending_transfers_send_access_link'])->middleware('throttle:5,1')->name('siigo.pending_transfers_send_access_link');
Route::get('/siigo/pending_transfers', [PendingTransfersSiigoController::class, 'pending_transfers'])->middleware('signed')->name('siigo.pending_transfers');
Route::get('/siigo/pending_transfers/data', [PendingTransfersSiigoController::class, 'pending_transfers_data'])->middleware('signed:refresh')->name('siigo.pending_transfers_data');

// Ventas contra inventario por tienda (cuánto se debería tener de cada categoría y talla según lo que se vende): solo con enlace firmado de 24 horas
Route::get('/siigo/sales_inventory/access', [SalesInventorySiigoController::class, 'sales_inventory_access'])->name('siigo.sales_inventory_access');
Route::post('/siigo/sales_inventory/access', [SalesInventorySiigoController::class, 'sales_inventory_send_access_link'])->middleware('throttle:5,1')->name('siigo.sales_inventory_send_access_link');
Route::get('/siigo/sales_inventory', [SalesInventorySiigoController::class, 'sales_inventory'])->middleware('signed')->name('siigo.sales_inventory');
Route::get('/siigo/sales_inventory/data', [SalesInventorySiigoController::class, 'sales_inventory_data'])->middleware('signed:store,days,refresh')->name('siigo.sales_inventory_data');

// Conversión por hora y tienda (facturas de Siigo ÷ grupos que entran según AlterVision): solo con enlace firmado de 24 horas
Route::get('/siigo/conversion/access', [ConversionController::class, 'conversion_access'])->name('siigo.conversion_access');
Route::post('/siigo/conversion/access', [ConversionController::class, 'conversion_send_access_link'])->middleware('throttle:5,1')->name('siigo.conversion_send_access_link');
Route::get('/siigo/conversion', [ConversionController::class, 'conversion'])->middleware('signed')->name('siigo.conversion');
Route::get('/siigo/conversion/data', [ConversionController::class, 'conversion_data'])->middleware('signed:date')->name('siigo.conversion_data');

Route::get('/siigo/sales_budget/access', [SalesBudgetSiigoController::class, 'sales_budget_access'])->name('siigo.sales_budget_access');
Route::post('/siigo/sales_budget/access', [SalesBudgetSiigoController::class, 'sales_budget_send_access_link'])->middleware('throttle:5,1')->name('siigo.sales_budget_send_access_link');
Route::get('/siigo/sales_budget', [SalesBudgetSiigoController::class, 'sales_budget'])->middleware('signed')->name('siigo.sales_budget');
Route::get('/siigo/sales_budget/status', [SalesBudgetSiigoController::class, 'sales_budget_status'])->middleware('signed:month')->name('siigo.sales_budget_status');
Route::post('/siigo/sales_budget/sync', [SalesBudgetSiigoController::class, 'sales_budget_sync'])->middleware(['signed:month', 'throttle:10,1'])->name('siigo.sales_budget_sync');
Route::get('/siigo/sales_budget/template', [SalesBudgetSiigoController::class, 'sales_budget_template'])->middleware('signed:month,warehouse')->name('siigo.sales_budget_template');
Route::post('/siigo/sales_budget/preview', [SalesBudgetSiigoController::class, 'sales_budget_preview'])->middleware('signed')->name('siigo.sales_budget_preview');
Route::post('/siigo/sales_budget/confirm', [SalesBudgetSiigoController::class, 'sales_budget_confirm'])->middleware('signed')->name('siigo.sales_budget_confirm');

Route::get('/siigo/search_document', [SearchDocumentSiigoController::class, 'search_document'])->name('siigo.search_document');
Route::get('/siigo/search_document/search', [SearchDocumentSiigoController::class, 'search_document_search'])->name('siigo.search_document_search');
Route::get('/siigo/search_document/NT/pdf', [SearchDocumentSiigoController::class, 'search_document_NT_pdf'])->name('siigo.search_document_NT_pdf');
Route::get('/siigo/search_document/OC/pdf', [SearchDocumentSiigoController::class, 'search_document_OC_pdf'])->name('siigo.search_document_OC_pdf');

Route::get('/exports/download/{file}', function (string $file) {
    abort_if(!preg_match('/^[\w\-]+\.xlsx$/', $file), 404);

    $path = public_path("storage/exports/{$file}");
    abort_unless(file_exists($path), 404);

    return response()->download($path);
})->name('exports.download');

Route::get('/formats/download/{file}', function (string $file) {
    abort_if(!preg_match('/^[\w\-]+\.xlsx$/', $file), 404);

    $path = public_path("storage/formats/{$file}");
    abort_unless(file_exists($path), 404);

    return response()->download($path);
})->name('formats.download');
