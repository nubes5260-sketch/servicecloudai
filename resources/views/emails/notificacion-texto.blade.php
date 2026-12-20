ServiceCloud AI
@if ($notificacion->ticket)
{{ $notificacion->ticket->codigo }} · {{ $notificacion->ticket->titulo }}
@endif

{{ $notificacion->titulo }}

{{ $notificacion->mensaje }}

{{ $enlace }}

--
Puedes desactivar estos correos en Configuración > Notificaciones.
