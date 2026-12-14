<?php

/*
|--------------------------------------------------------------------------
| Joint and reserved powers (powers-age lane, W-0715)
|--------------------------------------------------------------------------
|
| The powers of Article V sections 4 and 5, as data. Each power names the
| class of jurisdiction that may use it. The class is read from features of
| the jurisdiction in the tree, never from a country code:
|
|   every              every jurisdiction (a joint power, Art. V §4)
|   encompassing       a jurisdiction that has constituent jurisdictions,
|                      that is, at least one direct child place
|   most_encompassing  the top jurisdiction of the tree, the one with no
|                      parent (the currency rule, Art. V §5)
|
| 'form' names the act that uses the power, when the engine has one.
| App\Services\Powers\PowerRegistry reads this file. The page at
| /jurisdictions/{slug}/powers shows it for one place.
*/

return [

    // ── Joint powers (Art. V §4): every jurisdiction ────────────────────────

    'uniform_structures' => [
        'kind' => 'joint', 'levels' => 'every', 'citation' => 'Art. V §4', 'form' => null,
        'name' => 'Uniform structures and procedures',
        'description' => 'Set common structures and working rules for executive departments and common good corporations. Constituent places still appoint their own local boards and staff.',
    ],
    'taxes_and_fees' => [
        'kind' => 'joint', 'levels' => 'every', 'citation' => 'Art. V §4', 'form' => null,
        'name' => 'Taxes and fees',
        'description' => 'Set and collect taxes, fees and charges to pay debts and keep people safe and well. No one pays to use a civic right.',
    ],
    'borrowing' => [
        'kind' => 'joint', 'levels' => 'every', 'citation' => 'Art. V §4', 'form' => null,
        'name' => 'Borrowing',
        'description' => 'Borrow money on the credit of the place.',
    ],
    'defense_mobilization' => [
        'kind' => 'joint', 'levels' => 'every', 'citation' => 'Art. V §4', 'form' => null,
        'name' => 'Mobilization of defense forces',
        'description' => 'Call up defense forces to keep the constitutional order, stop uprisings and turn back attacks.',
    ],
    'infrastructure_land' => [
        'kind' => 'joint', 'levels' => 'every', 'citation' => 'Art. V §4', 'form' => null,
        'name' => 'Land and capital for infrastructure',
        'description' => 'Buy the land and capital that needed infrastructure requires, at a fair market price.',
    ],
    'official_language' => [
        'kind' => 'joint', 'levels' => 'every', 'citation' => 'Art. V §4', 'form' => null,
        'name' => 'Official language',
        'description' => 'Name at least one official language. A constituent place may add others, and every person may speak and write any language.',
    ],
    'enactment_of_laws' => [
        'kind' => 'joint', 'levels' => 'every', 'citation' => 'Art. V §4', 'form' => 'F-LEG-003',
        'name' => 'Making laws',
        'description' => 'Pass laws to carry out the duties of the constitution.',
    ],
    'punishments' => [
        'kind' => 'joint', 'levels' => 'every', 'citation' => 'Art. V §4', 'form' => null,
        'name' => 'Punishments for crimes',
        'description' => 'Set punishments for crimes against people and their property.',
    ],
    'science_and_arts' => [
        'kind' => 'joint', 'levels' => 'every', 'citation' => 'Art. V §4', 'form' => null,
        'name' => 'Science and the arts',
        'description' => 'Give creators and inventors exclusive rights to their work for set periods.',
    ],
    'legal_questions' => [
        'kind' => 'joint', 'levels' => 'every', 'citation' => 'Art. V §4', 'form' => null,
        'name' => 'Questions of law',
        'description' => 'Settle questions that come from reading the constitution of the place.',
    ],

    // ── Reserved powers (Art. V §5) ─────────────────────────────────────────

    'currency' => [
        'kind' => 'reserved', 'levels' => 'most_encompassing', 'citation' => 'Art. V §5', 'form' => null,
        'name' => 'Currency and measures',
        'description' => 'Make and regulate the currency, decide its worth, and set standard measures for trade.',
    ],
    'extra_jurisdictional_trade' => [
        'kind' => 'reserved', 'levels' => 'encompassing', 'citation' => 'Art. V §5', 'form' => null,
        'name' => 'Trade and relations outside the place',
        'description' => 'Oversee trade and relations with places outside this one.',
    ],
    'mass_destruction_weaponry' => [
        'kind' => 'reserved', 'levels' => 'encompassing', 'citation' => 'Art. V §5', 'form' => null,
        'name' => 'Weapons of mass destruction',
        'description' => 'Decide who may hold such weapons, and oversee how they are kept.',
    ],
    'military_coordination' => [
        'kind' => 'reserved', 'levels' => 'encompassing', 'citation' => 'Art. V §5', 'form' => null,
        'name' => 'Coordination of military units',
        'description' => 'Set common rules for how military units work together.',
    ],
    'military_allocation' => [
        'kind' => 'reserved', 'levels' => 'encompassing', 'citation' => 'Art. V §5', 'form' => 'F-LEG-046',
        'name' => 'Military resources',
        'description' => 'Set aside money for military forces. Each allocation ends no later than the end of the current legislative term.',
    ],
    'war_declaration' => [
        'kind' => 'reserved', 'levels' => 'encompassing', 'citation' => 'Art. V §5', 'form' => 'F-LEG-045',
        'name' => 'Declaration of war',
        'description' => 'Declare war. It passes only with a supermajority of the legislature, in each chamber.',
    ],
    'age_of_majority' => [
        'kind' => 'reserved', 'levels' => 'encompassing', 'citation' => 'Art. V §5', 'form' => 'F-LEG-047',
        'name' => 'Age of consent and majority',
        'description' => 'Set one age of consent and majority for the whole place. The default is 18. It never limits voting or standing for office.',
    ],

];
