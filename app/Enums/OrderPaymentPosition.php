<?php

namespace App\Enums;

/** Where an order stands, as far as taking a card payment is concerned (12B's states, reduced to three). */
enum OrderPaymentPosition: string
{
    /** Waiting for the card payment. The only position in which a payment is confirmed. */
    case AwaitingPayment = 'awaiting_payment';

    /** Already past payment (approval, shipping and so on). A late or repeated success changes nothing. */
    case Paid = 'paid';

    /** A side exit (payment expired, rejected, cancelled and so on). A payment arriving now must be refunded. */
    case Exited = 'exited';
}
