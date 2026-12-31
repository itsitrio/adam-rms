<?php
/**
 * The beta features there are, by id. A new one is an entry here, and its own code asking BetaFeatures whether someone has
 * it: the server admin's and businesses' settings, the invitation and the account menu's switch all come from this list.
 *
 *   name         What it is called
 *   description  What it does, for whoever decides who gets it
 *   invitation   The card inviting someone to try it (twigIncludes/betaFeatures/invitation.twig): title and text
 *   optIn        Whether each person chooses for themselves. Without it, everyone it is offered to has it
 *   onlyAllowed  Whether the settings may retire what it replaces: everyone has the beta and nobody can switch back
 *   feedback     Whether it has a Send feedback link, which the server admin sets
 */
return [
    "quote-builder" => [
        "name" => "Quote Builder",
        "description" => "One screen to add equipment, crew and subrentals to a project, price them and lay out the quote. It works on the same projects as the classic pages, so nothing is copied or converted.",
        "invitation" => [
            "title" => "Try the beta project Quote Builder",
            "text" => "Add equipment, crew and subrentals, price them and lay out the quote on one screen. It works on the same project, so nothing is copied or converted and you can switch back at any time.",
        ],
        "optIn" => true,
        "onlyAllowed" => false, //Not until it can do everything the classic tabs do: for now it only shows the quote, so nobody could change one
        "feedback" => true,
    ],
];
