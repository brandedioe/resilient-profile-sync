<?php
use Illuminate\Support\Facades\Schedule;
Schedule::command('upstream:refresh-due')->hourly()->withoutOverlapping();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
