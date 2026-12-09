<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use App\Order;

class VendorOrderEmail extends Mailable
{
    use Queueable, SerializesModels;

    public $order;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct(Order $order)
    {
        $this->order = $order;

    }

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        // Dieselbe Nummer wie in ihrer Bestellübersicht: Bestellnummer plus
        // ihre Nutzer-ID, z. B. FK2026-13699-13577. Nicht die ID der Position –
        // die hat niemand bezahlt, und die Position geht sie nichts an.
        return $this->subject('Bestellung '.$this->order->gutschriftNumber())
            ->markdown('emails.orders.vendor_order');
    }
}
