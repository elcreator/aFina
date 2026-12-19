<?php

use Elcreator\aFina\Manager\OAuthBounceController;
use Illuminate\Support\Facades\Route;

// Public: the OAuth redirect back, bounced without the provider's Referer to the module's callback route, which
// checks the state and the manager's session. The router matches the form with a trailing slash too.
Route::middleware('web')->get('afina/oauth/callback', OAuthBounceController::class)->name('afina.oauth.callback');
