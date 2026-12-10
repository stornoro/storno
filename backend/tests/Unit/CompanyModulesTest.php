<?php

namespace App\Tests\Unit;

use App\Entity\Company;
use PHPUnit\Framework\TestCase;

class CompanyModulesTest extends TestCase
{
    public function testNullEnablesEveryModuleExceptOptIn(): void
    {
        $company = new Company();

        foreach (Company::ALL_MODULES as $module) {
            $expected = !in_array($module, Company::OPT_IN_MODULES, true);
            self::assertSame($expected, $company->isModuleEnabled($module), $module);
        }
        self::assertFalse($company->isModuleEnabled('pos'));
        self::assertTrue($company->isModuleEnabled('cash_register'));
    }

    public function testPosIsTheOnlyOptInModule(): void
    {
        self::assertSame(['pos'], Company::OPT_IN_MODULES);
        self::assertContains('pos', Company::ALL_MODULES);
        self::assertNotContains('pos', Company::defaultModules());
        self::assertCount(count(Company::ALL_MODULES) - 1, Company::defaultModules());
    }

    public function testArrayEnablesOnlyListedModules(): void
    {
        $company = (new Company())->setEnabledModules(['receipts', 'pos']);

        self::assertTrue($company->isModuleEnabled('pos'));
        self::assertTrue($company->isModuleEnabled('receipts'));
        self::assertFalse($company->isModuleEnabled('reports'));
        self::assertFalse($company->isModuleEnabled('cash_register'));
    }

    public function testArrayWithoutPosKeepsPosOff(): void
    {
        $company = (new Company())->setEnabledModules(Company::defaultModules());

        self::assertFalse($company->isModuleEnabled('pos'));
        self::assertTrue($company->isModuleEnabled('reports'));
    }
}
