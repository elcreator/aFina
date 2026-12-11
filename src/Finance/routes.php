<?php

use Elcreator\aFina\Finance\Webhooks\WebhookReceiver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Public provider callback: outside the `web` and `mgr` groups, so no session and no CSRF.
// The token only selects a connection; the provider authenticates the raw body.
Route::post('afina/finance/webhooks/{connection}', static function (Request $request, string $connection) {
    $response = app(WebhookReceiver::class)->receive($connection, $request->getContent(), $request->headers->all(), $request->ip());

    return new JsonResponse($response->body(), $response->status);
})->where('connection', '[0-9a-f-]{36}')->name('aFina.finance.webhook');
