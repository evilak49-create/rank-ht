<?php

return [
    'trusted_edge_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('ADMIN_TRUSTED_EDGE_PROXIES', ''))))),
];
