<?php

namespace Normann\LocalDataBlurrer\Tests;

use InvalidArgumentException;
use Normann\LocalDataBlurrer\Support\Rule;
use SilverStripe\Dev\SapphireTest;

/**
 * Tests how rules are read from YAML config.
 *
 * Run with:
 * vendor/bin/phpunit tests/php/RuleTest.php
 */
class RuleTest extends SapphireTest
{
    protected $usesDatabase = false;

    public function testDefaultsToAnonymise(): void
    {
        $rule = Rule::fromConfig('people', ['class' => '\\App\\Person', 'fields' => ['Email' => 'email']]);

        $this->assertSame(Rule::ACTION_ANONYMISE, $rule->action);
        $this->assertSame('App\\Person', $rule->class);
        $this->assertSame(['Email' => 'email'], $rule->fields);
        $this->assertNull($rule->where);
    }

    public function testAcceptsAmericanSpelling(): void
    {
        $rule = Rule::fromConfig('people', ['table' => 'People', 'action' => 'anonymize', 'fields' => ['Email' => 'email']]);

        $this->assertSame(Rule::ACTION_ANONYMISE, $rule->action);
        $this->assertSame(['People'], $rule->tables);
    }

    public function testEmptyFieldMeansKeep(): void
    {
        $rule = Rule::fromConfig('people', ['class' => 'App\\Person', 'fields' => ['Surname' => null, 'Email' => false]]);

        $this->assertSame(['Surname' => 'keep', 'Email' => 'keep'], $rule->fields);
    }

    public function testNeedsExactlyOneTarget(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Rule::fromConfig('both', ['class' => 'App\\Person', 'table' => 'People', 'action' => 'delete']);
    }

    public function testAnonymiseNeedsFields(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Rule::fromConfig('empty', ['class' => 'App\\Person']);
    }

    public function testRejectsUnknownActions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Rule::fromConfig('typo', ['class' => 'App\\Person', 'action' => 'remove']);
    }

    public function testCanBeSwitchedOff(): void
    {
        $this->assertTrue(Rule::isEnabled(['class' => 'App\\Person']));
        $this->assertFalse(Rule::isEnabled(['class' => 'App\\Person', 'enabled' => false]));
    }
}
