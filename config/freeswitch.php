<?php

return [
    /*
    | FreeSWITCH event socket (inbound), used to flush the directory cache,
    | reload ACLs and (re)load trunk gateways after provisioning changes.
    */
    'esl_host' => env('FREESWITCH_ESL_HOST', '127.0.0.1'),
    'esl_port' => (int) env('FREESWITCH_ESL_PORT', 8021),
    'esl_password' => env('FREESWITCH_ESL_PASSWORD', 'ClueCon'),

    // Directory domain every SIP account belongs to (FreeSWITCH force-register-domain).
    'domain' => env('FREESWITCH_DOMAIN', 'rswitch.local'),

    // Where outgoing trunks are written as Sofia gateways (one XML file each),
    // included by the external profile. Bare metal: /etc/freeswitch/sip_profiles/external.
    'gateway_dir' => env('FREESWITCH_GATEWAY_DIR') ?: storage_path('freeswitch/gateways'),
];
