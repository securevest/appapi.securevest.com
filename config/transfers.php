<?php

/*
 * Transfer charges, in naira. Bank transfers only; transfers between
 * SecureVest customers are free.
 *
 * VFD takes its charge and the stamp duty from SecureVest, so the customer
 * pays them to SecureVest along with SecureVest's own fee:
 *   ₦1,000   -> customer pays ₦1,015   (10 VFD + 5 SecureVest)
 *   ₦10,000  -> customer pays ₦10,065  (10 VFD + 50 stamp duty + 5 SecureVest)
 *
 * These move to the admin settings screen later.
 */
return [
    'vfd_charge' => (float) env('TRANSFER_VFD_CHARGE', 10),
    'stamp_duty' => (float) env('TRANSFER_STAMP_DUTY', 50),
    'stamp_duty_threshold' => (float) env('TRANSFER_STAMP_DUTY_THRESHOLD', 10000),
    'securevest_fee' => (float) env('TRANSFER_SECUREVEST_FEE', 5),
    'in_app_fee' => 0,
];