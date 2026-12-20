<?php

namespace App\Services\Notificaciones;

use App\Mail\NotificacionPorCorreo;
use App\Models\EntregaNotificacion;
use App\Models\Notificacion;
use App\Models\Organizacion;
use App\Models\PreferenciaNotificacion;
use App\Models\Ticket;
use App\Models\Usuario;
use App\Support\CatalogoPlanes;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lleva una notificación de la campana al correo y al WhatsApp del usuario, según sus preferencias
 * (preferencias_notificaciones.email_activo y push_activo) y la cuota de WhatsApp del plan.
 * Cada intento queda en entregas_notificaciones. Un fallo del proveedor nunca interrumpe al sistema.
 */
class EntregaNotificaciones
{
    public function __construct(private CanalWhatsapp $whatsapp) {}

    /** ¿Vale la pena encolar el envío externo para este usuario? */
    public function tieneCanalesExternos(?PreferenciaNotificacion $preferencias): bool
    {
        return ($this->correoActivo() && ($preferencias?->email_activo ?? true))
            || ($this->whatsapp->activo() && ($preferencias?->push_activo ?? true));
    }

    public function entregar(Notificacion $notificacion): void
    {
        $usuario = Usuario::sinFiltroOrganizacion()->find($notificacion->usuario_id);
        if (! $usuario || ! $usuario->estaActivo()) {
            return;
        }
        if ($notificacion->ticket_id) {
            $notificacion->setRelation('ticket', Ticket::sinFiltroOrganizacion()->find($notificacion->ticket_id));
        }
        $preferencias = PreferenciaNotificacion::find($usuario->id);
        $enlace = route('notificaciones.abrir', $notificacion);

        if ($this->correoActivo() && ($preferencias?->email_activo ?? true) && filled($usuario->email)) {
            $this->intentar($notificacion, 'email', $usuario->email, function () use ($usuario, $notificacion, $enlace) {
                Mail::to($usuario->email, $usuario->nombre)->send(new NotificacionPorCorreo($notificacion, $enlace));

                return null;
            });
        }

        $numero = CanalWhatsapp::normalizar($usuario->telefono);
        if ($this->whatsapp->activo() && ($preferencias?->push_activo ?? true) && $numero) {
            $organizacion = $notificacion->organizacion_id ? Organizacion::with('plan')->find($notificacion->organizacion_id) : null;
            if ($organizacion && $this->cuotaWhatsappAgotada($organizacion)) {
                $this->registrar($notificacion, 'whatsapp', $numero, 'omitida', null, 'Cuota mensual de WhatsApp del plan agotada.');

                return;
            }
            $this->intentar($notificacion, 'whatsapp', $numero,
                fn () => $this->whatsapp->enviar($numero, $notificacion->titulo, $notificacion->mensaje, $enlace, $notificacion->ticket?->codigo));
        }
    }

    /** @return array{usados: int, limite: ?int} mensajes de WhatsApp enviados este mes y cuota del plan (null = ilimitado) */
    public function usoWhatsapp(Organizacion $organizacion): array
    {
        return [
            'usados' => EntregaNotificacion::query()
                ->where('organizacion_id', $organizacion->id)->where('canal', 'whatsapp')->where('estado', 'enviada')
                ->where('creado_en', '>=', now()->startOfMonth())->count(),
            'limite' => CatalogoPlanes::datos($organizacion->plan?->nombre)['whatsapp_mes'],
        ];
    }

    private function cuotaWhatsappAgotada(Organizacion $organizacion): bool
    {
        $uso = $this->usoWhatsapp($organizacion);

        return $uso['limite'] !== null && $uso['usados'] >= $uso['limite'];
    }

    private function correoActivo(): bool
    {
        return (bool) config('servicecloud.notificaciones.correo', true);
    }

    /** @param  callable(): ?string  $envio  devuelve el id del proveedor */
    private function intentar(Notificacion $notificacion, string $canal, string $destino, callable $envio): void
    {
        try {
            $this->registrar($notificacion, $canal, $destino, 'enviada', $envio());
        } catch (Throwable $e) {
            Log::warning("No se pudo enviar la notificación {$notificacion->id} por {$canal}", ['error' => $e->getMessage()]);
            $this->registrar($notificacion, $canal, $destino, 'fallida', null, Str::limit($e->getMessage(), 480));
        }
    }

    private function registrar(Notificacion $notificacion, string $canal, string $destino, string $estado, ?string $proveedorId, ?string $detalle = null): void
    {
        EntregaNotificacion::create([
            'organizacion_id' => $notificacion->organizacion_id,
            'notificacion_id' => $notificacion->id,
            'canal' => $canal,
            'destino' => $destino,
            'estado' => $estado,
            'proveedor_id' => $proveedorId,
            'detalle' => $detalle,
        ]);
    }
}
