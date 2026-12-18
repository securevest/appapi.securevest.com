<?php

/*
 * App-store review account.
 *
 * Google and Apple reviewers can't read an email inbox, so one test account
 * can use a fixed sign-in code. It only works while that account is a test
 * account in test mode (see App\Services\OtpService::reviewCode).
 *
 * Set both in the server .env (never in git). Leave them empty to switch it off:
 *   REVIEW_OTP_EMAIL=
 *   REVIEW_OTP_CODE=
 */
return [
    'review_email' => env('REVIEW_OTP_EMAIL'),
    'review_code' => env('REVIEW_OTP_CODE'),
];
