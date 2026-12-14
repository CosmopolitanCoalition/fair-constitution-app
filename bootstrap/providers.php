<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\ConstitutionProvider::class,
    App\Providers\HorizonServiceProvider::class,
    App\Providers\InfraOverridesServiceProvider::class,
    // Lane body-homes (W-0624): drops the kept menu entries of households and organizations when a membership changes.
    App\Providers\BodyMenuServiceProvider::class,
    // household-of-one lane (W-0491): a person gets their home household when they sign in.
    App\Providers\HouseholdOfOneServiceProvider::class,
];
