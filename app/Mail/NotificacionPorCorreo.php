<?php

namespace App\Mail;

use App\Models\Notificacion;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Copia por correo de una notificación de la campana. */
class NotificacionPorCorreo extends Mailable
{
    public function __construct(public Notificacion $notificacion, public string $enlace) {}

    public function envelope(): Envelope
    {
        $codigo = $this->notificacion->ticket?->codigo;

        return new Envelope(subject: ($codigo ? "[{$codigo}] " : '').$this->notificacion->titulo.' · ServiceCloud AI');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.notificacion',
            text: 'emails.notificacion-texto',
        );
    }
}
