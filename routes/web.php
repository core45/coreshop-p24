<?php

declare(strict_types=1);

use Core45\P24\Http\Controllers\P24Controller;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| P24 webhook route
|--------------------------------------------------------------------------
|
| Registered unconditionally (never gated behind config('p24.enabled')):
| with route:cache in play, a flag flip would leave this route missing
| entirely and payments would initiate but never confirm. The METHOD is
| gated via the registry's `active` flag instead, in P24ServiceProvider.
|
| Kept under /api/ so it inherits the host's blanket `api/*` CSRF exemption
| from bootstrap/app.php — loadRoutesFrom() also registers with no
| middleware group of its own, so this route never reaches
| ValidateCsrfToken regardless. URI and route name are byte-identical to
| the host's previous routes/web.php entry so nothing else needs to change.
|
*/

Route::post('/api/p24/status', [P24Controller::class, 'status'])->name('p24.status');
