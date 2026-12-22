<?php

use Illuminate\Support\Facades\Route;
use Modules\Sales\Http\Controllers\CollectionController;
use Modules\Sales\Http\Controllers\CustomerStatementController;
use Modules\Sales\Http\Controllers\DeliveryController;
use Modules\Sales\Http\Controllers\InvoiceController;
use Modules\Sales\Http\Controllers\OrderPreparationController;
use Modules\Sales\Http\Controllers\ReportController;
use Modules\Sales\Http\Controllers\ReturnController;
use Modules\Sales\Http\Controllers\SalesDashboardController;
use Modules\Sales\Http\Controllers\SalesOrderController;

Route::middleware(['auth:sanctum'])->prefix('v1')->group(function () {
    Route::get('dashboards/sales', [SalesDashboardController::class, 'show'])->defaults('module', 'sales')->can('sales-dashboard.view');
    Route::get('sales-orders', [SalesOrderController::class, 'index'])->can('sales-orders.view')->exportable('sales-orders.export');
    Route::post('sales-orders', [SalesOrderController::class, 'store'])->can('sales-orders.create');
    Route::post('sales-orders/deliver', [SalesOrderController::class, 'storeAndDeliver'])->can('sales-orders.quick-deliver');
    Route::post('invoices/quick-sale', [SalesOrderController::class, 'storeAndDeliver'])->can('sales-orders.quick-deliver');
    Route::get('sales-orders/next-number', [SalesOrderController::class, 'nextNumber'])->can('sales-orders.create');
    Route::post('sales-orders/{id}/duplicate', [SalesOrderController::class, 'duplicate'])->can('sales-orders.create');
    Route::get('sales-orders/{id}', [SalesOrderController::class, 'show'])->can('sales-orders.view');
    Route::get('sales-orders/{id}/print', [SalesOrderController::class, 'print'])->can('sales-orders.print');
    Route::get('sales-orders/{id}/lines', [SalesOrderController::class, 'lines'])->can('sales-orders.view');
    Route::get('sales-orders/{id}/invoices', [InvoiceController::class, 'forSalesOrder'])->can('sales-orders.view');
    Route::put('sales-orders/{salesOrder}', [SalesOrderController::class, 'update'])->can('sales-orders.update');
    Route::delete('sales-orders/{salesOrder}', [SalesOrderController::class, 'destroy'])->can('sales-orders.delete');
    Route::put('sales-orders/{salesOrder}/status', [SalesOrderController::class, 'updateStatus'])->can('sales-orders.change-status');

    Route::get('order-preparations', [OrderPreparationController::class, 'index'])->can('order-preparations.view');
    Route::get('order-preparations/{id}', [OrderPreparationController::class, 'show'])->can('order-preparations.view');
    Route::post('order-preparations/{id}/ready', [OrderPreparationController::class, 'ready'])->can('order-preparations.prepare');
    Route::post('order-preparations/{id}/short', [OrderPreparationController::class, 'short'])->can('order-preparations.prepare');
    Route::post('order-preparations/{id}/lines/{line}/reassign', [OrderPreparationController::class, 'reassign'])->can('order-preparations.reassign');

    Route::get('invoices', [InvoiceController::class, 'index'])->can('invoices.view')->exportable('invoices.export');
    Route::post('invoices/import', [InvoiceController::class, 'import'])->can('invoices.import');
    Route::get('invoices/import-template', [InvoiceController::class, 'importTemplate'])->can('invoices.import');
    Route::get('invoices/{id}', [InvoiceController::class, 'show'])->can('invoices.view');
    Route::get('invoices/{id}/print', [InvoiceController::class, 'print'])->can('invoices.print');
    Route::get('invoices/{id}/lines', [InvoiceController::class, 'lines'])->can('invoices.view');
    Route::get('invoices/{id}/collections', [CollectionController::class, 'forInvoice'])->can('collections.view');
    Route::get('invoices/{id}/returns', [ReturnController::class, 'forInvoice'])->can('returns.view');
    Route::post('invoices/{id}/returns', [ReturnController::class, 'storeForInvoice'])->can('returns.create');
    Route::post('invoices/{id}/void', [InvoiceController::class, 'void'])->can('invoices.void');
    Route::post('invoices/{id}/collect', [CollectionController::class, 'collectInvoice'])->can('collections.create');

    Route::get('deliveries', [DeliveryController::class, 'index'])->can('deliveries.view')->exportable('deliveries.export');
    Route::post('deliveries/invoices', [DeliveryController::class, 'uploadInvoice'])->can('deliveries.upload-invoice');
    Route::get('deliveries/{id}/invoice', [DeliveryController::class, 'downloadInvoice'])->can('deliveries.view');
    Route::get('deliveries/{id}/print', [DeliveryController::class, 'print'])->can('deliveries.print');
    Route::get('deliveries/{delivery}', [DeliveryController::class, 'show'])->can('deliveries.view');
    Route::put('deliveries/{delivery}/deliver', [DeliveryController::class, 'deliver'])->can('deliveries.deliver');
    Route::post('deliveries/{delivery}/cancel', [DeliveryController::class, 'cancel'])->can('deliveries.cancel');

    Route::post('collections/import', [CollectionController::class, 'import'])->can('collections.import');
    Route::get('collections/import-template', [CollectionController::class, 'importTemplate'])->can('collections.import');
    Route::get('collections/payment-methods', [CollectionController::class, 'paymentMethods'])->canOrLookup('collections.view');
    Route::get('collections/held', [CollectionController::class, 'held'])->can('collections.view');
    Route::get('collections', [CollectionController::class, 'index'])->can('collections.view')->exportable('collections.export');
    Route::post('collections', [CollectionController::class, 'store'])->can('collections.create');
    Route::get('collections/{id}', [CollectionController::class, 'show'])->can('collections.view');
    Route::get('collections/{id}/print', [CollectionController::class, 'print'])->can('collections.print');
    Route::post('collections/{id}/confirm', [CollectionController::class, 'confirm'])->can('collections.confirm');
    Route::post('collections/{id}/reject', [CollectionController::class, 'reject'])->can('collections.reject');
    Route::delete('collections/{id}', [CollectionController::class, 'destroy'])->can('collections.delete');

    Route::get('customers/{id}/orders', [SalesOrderController::class, 'forCustomer'])->can('customers.view');
    Route::get('customers/{id}/invoices', [InvoiceController::class, 'forCustomer'])->can('customers.view');
    Route::get('customers/{id}/open-invoices', [InvoiceController::class, 'openForCustomer'])->can('collections.create');
    Route::get('customers/{id}/statement', [CustomerStatementController::class, 'show'])->can('customer-statement.view');
    Route::post('customers/{id}/collections', [CollectionController::class, 'storeForCustomer'])->can('collections.create');

    Route::get('returns', [ReturnController::class, 'index'])->can('returns.view')->exportable('returns.export');
    Route::post('returns', [ReturnController::class, 'store'])->can('returns.create');
    Route::get('returns/{id}', [ReturnController::class, 'show'])->can('returns.view');
    Route::delete('returns/{id}', [ReturnController::class, 'destroy'])->can('returns.delete');

    Route::get('reports/ar-aging', [ReportController::class, 'arAging'])->can('ar-aging.view');
});
