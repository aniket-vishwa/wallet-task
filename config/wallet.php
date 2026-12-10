<?php

return [
    // Fee charged to the SENDER on top of the amount, in basis points (100 = 1%).
    'fee_bps' => (int) env('WALLET_FEE_BPS', 100),

    // Max single deposit/transfer in paise (default = 1,00,000 rupees).
    'max_amount' => (int) env('WALLET_MAX_AMOUNT', 10_000_000),
];
