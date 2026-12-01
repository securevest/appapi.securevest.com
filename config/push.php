<?php

/*
 * Push notifications through Firebase Cloud Messaging.
 *
 * FIREBASE_CREDENTIALS_BASE64: the Firebase service-account JSON, base64-encoded
 * on one line (base64 -i firebase.json | tr -d '\n'). Empty = push is off and
 * customers still get every notification inside the app.
 */
return [
    'credentials_base64' => env('FIREBASE_CREDENTIALS_BASE64'),

    // Android notification channel the app creates.
    'android_channel' => 'securevest_default',
];
