<?php

use Elcreator\aFina\Webhooks\WebhookController;
use EvolutionCMS\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;

// Outside `mgr`: authenticated by the connector's signature, not a session. CSRF is exempt for this
// exact route only (a no-op where the class is not applied to the group).
Route::post('afina/webhooks/{publicId}', [WebhookController::class, 'receive'])
    ->where('publicId', '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}')
    ->withoutMiddleware([VerifyCsrfToken::class])
    ->name('afina.webhooks.receive');
