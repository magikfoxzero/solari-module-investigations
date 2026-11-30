<?php

return [
    // URL the websocket service calls to authorise presence-investigation.canvas.*
    // subscriptions. Stored in websocket_channels by every app that boots this package, so
    // every app must agree on it. The default is the production single-host layout (:8153).
    'channel_auth_url' => env('INVESTIGATIONS_CHANNEL_AUTH_URL', 'http://127.0.0.1:8153/api/investigations/channel-auth'),
];
