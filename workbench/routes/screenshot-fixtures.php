<?php

declare(strict_types=1);

use Capell\ScreenshotFixtures\FixtureState;
use Illuminate\Support\Facades\Route;

Route::get('/screenshot-fixtures/html-cache/maintenance', static function (): never {
    // FixtureState is the capture checkout's own class; an installed copy of the package has none, so it stays closed.
    abort_unless(class_exists(FixtureState::class) && FixtureState::isSelectedRecordStateApplication(), 403);
    abort(503);
});
