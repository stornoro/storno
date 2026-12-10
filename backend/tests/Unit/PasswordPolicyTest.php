<?php

namespace App\Tests\Unit;

use App\Security\PasswordPolicy;
use PHPUnit\Framework\TestCase;

class PasswordPolicyTest extends TestCase
{
    public function testEightCharactersIsTheFloor(): void
    {
        $this->assertNotNull(PasswordPolicy::violation('1234567'));
        $this->assertNull(PasswordPolicy::violation('12345678'));
        $this->assertNull(PasswordPolicy::violation('parolă12'), 'length counts characters, not bytes');
    }

    public function testNonStringsAndOverlongPasswordsAreRefused(): void
    {
        $this->assertNotNull(PasswordPolicy::violation(null));
        $this->assertNotNull(PasswordPolicy::violation(['12345678']));
        $this->assertNotNull(PasswordPolicy::violation(str_repeat('a', 4097)));
        $this->assertNull(PasswordPolicy::violation(str_repeat('a', 4096)));
    }
}
