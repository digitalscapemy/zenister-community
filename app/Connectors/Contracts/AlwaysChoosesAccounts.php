<?php

namespace App\Connectors\Contracts;

/**
 * Put this on an AuthFlow whose sign-in must always end on the "Choose
 * accounts to connect" screen, even when it returned a single account
 * (a platform where connecting the wrong one by accident would be costly).
 *
 * Without it the screen appears only when `finish()` returns more than one
 * account; a single account is connected right away.
 */
interface AlwaysChoosesAccounts {}
