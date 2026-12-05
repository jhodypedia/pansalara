<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Every minute, look for dispatch attempts that will never report an outcome.
|
| This is the correctness backstop for the send path: without it, a process that
| died mid-call leaves a message reading "processing" forever and no operator ever
| learns it needs attention. It is safe to run concurrently — the update is
| guarded by the attempt's status, so the loser of a race writes nothing.
|
| `withoutOverlapping` is belt and braces for the case where one pass takes
| longer than the interval; the guarded update already makes two passes harmless.
*/
Schedule::command('elena:reconcile-dispatches')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();
