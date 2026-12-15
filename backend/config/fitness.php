<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Voiding of training records
    |--------------------------------------------------------------------------
    |
    | Whether records can be removed (voided) and restored. Off unless set. Reading always ignores voided
    | records, whatever this says, so a release can be deployed with it off and switched on later, and switched
    | off again without bringing anything removed back into any calculation.
    |
    */

    'voiding_enabled' => filter_var(env('FITNESS_VOIDING_ENABLED', false), FILTER_VALIDATE_BOOL),

];
