<?php

namespace App\Support;

/**
 * W-0593 - the one home page. Every sign-in, on every kind of screen, opens this address.
 * Code that sends a signed-in person "home" reads the address here.
 *
 * Three older rules still come first and are not changed by this class: a box whose setup is
 * not finished opens the setup pages, a new account may open the first-run page of the
 * assistant, and a place the person was going to before signing in wins over the home page.
 */
final class HomePage
{
    /** The address of the home page. */
    public const PATH = '/workspace';
}
