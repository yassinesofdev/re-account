<?php

namespace Tests;

use App\Models\LoginSession;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests sign in as the SPA with `Referer: http://localhost:3742`; pin it as
        // stateful so the container's SANCTUM_STATEFUL_DOMAINS can't break them.
        config(['sanctum.stateful' => ['localhost:3742']]);
    }

    /** An active login session (sid) for handoff tokens issued directly in tests. */
    protected function loginSessionFor(User $user): string
    {
        return LoginSession::create(['user_id' => $user->getKey()])->getKey();
    }
}
