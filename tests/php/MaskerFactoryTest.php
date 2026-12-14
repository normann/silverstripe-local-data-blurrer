<?php

namespace Normann\LocalDataBlurrer\Tests;

use InvalidArgumentException;
use Normann\LocalDataBlurrer\Masker\Masker;
use Normann\LocalDataBlurrer\Masker\MaskerFactory;
use Normann\LocalDataBlurrer\Support\Db;
use SilverStripe\Dev\SapphireTest;

/**
 * Tests the SQL each masker builds and which column types it may write.
 *
 * Run with:
 * vendor/bin/phpunit tests/php/MaskerFactoryTest.php
 */
class MaskerFactoryTest extends SapphireTest
{
    protected $usesDatabase = false;

    private const TEXT = ['name' => 'Email', 'type' => 'varchar', 'length' => 50, 'nullable' => true];

    private const NOT_NULL_INT = ['name' => 'Count', 'type' => 'int', 'length' => null, 'nullable' => false];

    private const DATE = ['name' => 'Born', 'type' => 'date', 'length' => null, 'nullable' => true];

    private function factory(): MaskerFactory
    {
        return new MaskerFactory(new Db(), [
            'first_name' => 'Testy{id}',
            'email' => 'ci+{id}@example.com',
            'date_of_birth' => '1970-01-01',
        ], 'salt');
    }

    public function testIdentityTemplatesUseTheRecordKey(): void
    {
        $factory = $this->factory();
        $sql = $factory->expression($factory->make('email'), self::TEXT, 'ID', false);

        $this->assertStringContainsString('CAST("ID" AS CHAR)', $sql);
        $this->assertStringContainsString('ci+', $sql);
        $this->assertStringStartsWith('LEFT(', $sql, 'Values are cut to the column length');
        $this->assertSame('ci+42@example.com', $factory->render('email', 42));
    }

    public function testEmptyValuesCanBeKept(): void
    {
        $factory = $this->factory();
        $sql = $factory->expression($factory->make('first_name'), self::TEXT, 'ID', true);

        $this->assertStringStartsWith('CASE WHEN "Email" IS NULL', $sql);
    }

    public function testNullifyRespectsNotNullColumns(): void
    {
        $factory = $this->factory();
        $nullify = $factory->make('nullify');

        $this->assertSame('NULL', $factory->expression($nullify, self::TEXT, 'ID', false));
        $this->assertSame('0', $factory->expression($nullify, self::NOT_NULL_INT, 'ID', false));
    }

    public function testTextMaskersOnlyWriteTextColumns(): void
    {
        $factory = $this->factory();

        $this->assertTrue($factory->compatible($factory->make('first_name'), self::TEXT));
        $this->assertFalse($factory->compatible($factory->make('first_name'), self::NOT_NULL_INT));
        $this->assertTrue($factory->compatible($factory->make('date_of_birth'), self::DATE));
        $this->assertTrue($factory->compatible($factory->make('nullify'), self::NOT_NULL_INT));
    }

    public function testOtherMaskers(): void
    {
        $factory = $this->factory();

        $this->assertTrue($factory->make('keep')->noop);
        $this->assertStringContainsString('Donor', $factory->expression($factory->make('template:Donor {id}'), self::TEXT, 'ID', false));
        $this->assertStringContainsString("'Fixed'", $factory->expression($factory->make('fixed:Fixed'), self::TEXT, 'ID', false));
        $this->assertStringContainsString('SHA2', $factory->expression($factory->make('hash:12'), self::TEXT, 'ID', false));
        $this->assertSame(Masker::KIND_TEXT, $factory->make('template:x')->kind);
    }

    public function testRejectsUnknownMaskers(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->factory()->make('scramble');
    }
}
