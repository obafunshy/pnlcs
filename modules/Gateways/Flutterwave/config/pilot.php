<?php

return [
    // Live checkout is deliberately off unless an operator identifies one
    // isolated manual NGN invoice and a controlled customer email.
    'enabled' => env('COWEBPLUS_FLUTTERWAVE_LIVE_PILOT', false),
    // Mutually exclusive with the single-invoice pilot. Manual invoices
    // also need approval in their notes and must pass settlement guards.
    'manual_enabled' => env('COWEBPLUS_FLUTTERWAVE_MANUAL_CHECKOUT', false),
    // Paid hosting/domain invoices wait for staff fulfilment.
    'commerce_enabled' => env('COWEBPLUS_FLUTTERWAVE_COMMERCE_CHECKOUT', false),
    'invoice_id' => env('COWEBPLUS_FLUTTERWAVE_PILOT_INVOICE_ID'),
    'client_email' => env('COWEBPLUS_FLUTTERWAVE_PILOT_EMAIL', ''),
];
