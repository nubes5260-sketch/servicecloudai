<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{ $notificacion->titulo }}</title>
</head>
<body style="margin:0;padding:24px 12px;background:#f3f5f9;font-family:Arial,Helvetica,sans-serif;color:#1f2937">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px">
    <tr>
      <td style="padding:18px 24px;border-bottom:1px solid #e5e7eb">
        <span style="display:inline-block;width:28px;height:28px;border-radius:8px;background:#2563eb;color:#fff;font-weight:bold;text-align:center;line-height:28px;font-size:13px">SC</span>
        <b style="margin-left:8px;font-size:15px;vertical-align:middle">ServiceCloud AI</b>
      </td>
    </tr>
    <tr>
      <td style="padding:24px">
        @if ($notificacion->ticket)
          <p style="margin:0 0 6px;font-size:12px;color:#6b7280">{{ $notificacion->ticket->codigo }} · {{ $notificacion->ticket->titulo }}</p>
        @endif
        <h1 style="margin:0 0 12px;font-size:19px;line-height:1.3">{{ $notificacion->titulo }}</h1>
        <p style="margin:0 0 22px;font-size:14px;line-height:1.6">{{ $notificacion->mensaje }}</p>
        <a href="{{ $enlace }}" style="display:inline-block;padding:10px 18px;border-radius:8px;background:#2563eb;color:#ffffff;text-decoration:none;font-size:14px;font-weight:bold">{{ $notificacion->ticket ? 'Ver ticket' : 'Ver notificaciones' }}</a>
      </td>
    </tr>
    <tr>
      <td style="padding:14px 24px;border-top:1px solid #e5e7eb;font-size:11px;color:#6b7280;line-height:1.5">
        Recibes este correo porque tienes activadas las notificaciones por correo en ServiceCloud AI.
        Puedes desactivarlas en Configuración &gt; Notificaciones.
      </td>
    </tr>
  </table>
</body>
</html>
