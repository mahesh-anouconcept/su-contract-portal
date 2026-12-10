<?php

return [

    /*
    | Names of Lunar tax classes whose items are GST-free (for example "GST-free"). Every other
    | item must resolve to a rate above 0 in the cart's tax zone, or checkout refuses it.
    | Lunar tax classes have no handle, so the class name is the marker. Empty by default.
    */
    'gst_free_tax_classes' => [],

];
