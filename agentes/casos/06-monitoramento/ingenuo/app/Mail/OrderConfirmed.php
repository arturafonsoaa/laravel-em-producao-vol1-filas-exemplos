<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Order;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class OrderConfirmed extends Mailable
{
    public function __construct(
        public readonly Order $order,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Pedido {$this->order->id} confirmado");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.order-confirmed');
    }
}
