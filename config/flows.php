<?php

/*
 * Lane GF2: settings of the guided flows (app/Services/Flows).
 *
 * founding_citations  whether a flow step may show the article NUMBER and NAME of the founding text
 *                     (A Fair Constitution) beside the line "The app's rules are the ones in force".
 *                     Off by default: whether the founding text may be shown in the app is an open
 *                     question for the operator. With it off, no founding citation shows at all.
 *                     No article text is shown in either case.
 */
return [
    'founding_citations' => (bool) env('CGA_FLOW_FOUNDING_CITATIONS', false),
];
