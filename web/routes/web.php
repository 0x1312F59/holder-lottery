<?php

use Illuminate\Support\Facades\Route;

// The web app is a single-page Vue app; it handles its own routes.
Route::view('/{path?}', 'app')->where('path', '^(?!api/|up$).*$');
