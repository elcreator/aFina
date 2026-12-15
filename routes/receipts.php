<?php

use Elcreator\aFina\Manager\ModuleController;
use Illuminate\Support\Facades\Route;

/**
 * The form on sCommerce's order page. Beside the module's routes but without the module ACL: who records payments
 * needs sCommerce's permission, not aFina. The `mgr` middleware (session, VerifyCsrfToken) applies.
 */

Route::post('/scommerce/receipts', [ModuleController::class, 'orderReceipt'])->name('afina.manager.order_receipt');
