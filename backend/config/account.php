<?php

return [
    /*
    | Irreversible account deletion. Off until the operator approves the retention and deletion policy (B3 spec OD-22).
    | Off means the endpoint refuses and the screens say it is not available yet.
    */
    'deletion_enabled' => (bool) env('ACCOUNT_DELETION_ENABLED', false),
];
