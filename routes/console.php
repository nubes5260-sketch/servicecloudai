<?php

use Illuminate\Support\Facades\Schedule;

// Tareas programadas (las ejecuta el servicio `scheduler` del compose con schedule:work)
Schedule::command('sla:revisar')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('tickets:cerrar-resueltos')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('contratos:actualizar-estados')->dailyAt('00:10');
Schedule::command('suscripciones:revisar')->hourly()->withoutOverlapping();
Schedule::command('salud:vigilar')->everyFiveMinutes()->withoutOverlapping();
