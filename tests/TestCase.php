<?php

namespace Tests;

use App\Models\Member;
use Illuminate\Support\Facades\Hash;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected function actingAsPaymentMember(Member $member): static
    {
        $member->forceFill(['payment_password' => Hash::make('012345')])->save();

        return $this->actingAs($member, 'member');
    }

    protected function postPaymentJson(string $uri, array $data): TestResponse
    {
        return $this->postJson($uri, $data + ['payment_password' => '012345']);
    }
}
