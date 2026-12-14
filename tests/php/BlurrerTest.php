<?php

namespace Normann\LocalDataBlurrer\Tests;

use Normann\LocalDataBlurrer\Blurrer;
use Normann\LocalDataBlurrer\Tests\Model\Donation;
use Normann\LocalDataBlurrer\Tests\Model\Standard;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Kernel;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;

/**
 * Runs the blurrer on a test database: the safety guards, the dry run, blurring by record ID,
 * explicit rules, step selection, and reverting/blurring unpublished versioned records.
 * Files are covered by the end-to-end test in tests/ci, so the assets step is skipped here.
 *
 * Run with:
 * vendor/bin/phpunit tests/php/BlurrerTest.php
 */
class BlurrerTest extends SapphireTest
{
    protected static $fixture_file = 'BlurrerTest.yml';

    protected static $extra_dataobjects = [
        Donation::class,
        Standard::class,
    ];

    // The blurrer truncates tables and creates its log table, which ends any open transaction
    protected $usesTransactions = false;

    private array $env = [];

    private string $environmentType = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->env = Environment::getVariables();
        Environment::setEnv('LOCAL_DATA_BLURRER_ALLOWED', 'true');
        Environment::setEnv('LOCAL_DATA_BLURRER_FIRST_NAME', 'Testy');
        Environment::setEnv('LOCAL_DATA_BLURRER_LAST_NAME', 'Example');
        Environment::setEnv('LOCAL_DATA_BLURRER_EMAIL', 'ci@example.com');
        $this->environmentType = Director::get_environment_type();
        Config::modify()->set(Blurrer::class, 'allowed_environment_types', [$this->environmentType]);

        // A published standard with a later draft change
        $published = $this->objFromFixture(Standard::class, 'published');
        $published->publishSingle();
        $published->Content = '<p>DRAFT AMENDMENT SECRET</p>';
        $published->write();
    }

    protected function tearDown(): void
    {
        Environment::setVariables($this->env);
        Injector::inst()->get(Kernel::class)->setEnvironment($this->environmentType);
        parent::tearDown();
    }

    public function testRefusesWithoutPermission(): void
    {
        Environment::setEnv('LOCAL_DATA_BLURRER_ALLOWED', 'false');

        [$status, $output] = $this->blur(['confirm' => true]);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Refusing to change data', $output);
        $this->assertSame('Jane', $this->objFromFixture(Member::class, 'jane')->FirstName);
    }

    public function testRefusesOnLive(): void
    {
        Config::modify()->set(Blurrer::class, 'allowed_environment_types', ['dev', 'test', 'live']);
        Injector::inst()->get(Kernel::class)->setEnvironment('live');

        [$status, $output] = $this->blur(['confirm' => true]);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('"live"', $output);
        $this->assertSame('Jane', $this->objFromFixture(Member::class, 'jane')->FirstName);
    }

    public function testDryRunChangesNothing(): void
    {
        $before = $this->snapshot();

        [$status, $output] = $this->blur([]);

        $this->assertSame(0, $status);
        $this->assertStringContainsString('Dry run complete', $output);
        $this->assertSame($before, $this->snapshot());
    }

    public function testBlursMembersWithTheirOwnId(): void
    {
        [$status] = $this->blur(['confirm' => true]);

        $this->assertSame(0, $status);
        foreach (['jane', 'hemi'] as $name) {
            $id = $this->idFromFixture(Member::class, $name);
            $member = DB::query("SELECT * FROM \"Member\" WHERE \"ID\" = $id")->record();
            $this->assertSame("Testy$id", $member['FirstName']);
            $this->assertSame("Example$id", $member['Surname']);
            $this->assertSame("ci+$id@example.com", $member['Email']);
            $this->assertEmpty($member['Password']);
        }
        $this->assertSame(0, (int) DB::query('SELECT COUNT(*) FROM "MemberPassword"')->value());
    }

    public function testAutoMasksColumnsThatLookPersonal(): void
    {
        $this->blur(['confirm' => true]);

        $id = $this->idFromFixture(Donation::class, 'big');
        $big = $this->donation('big');
        $this->assertSame("Testy$id Example$id", $big['DonorName']);
        $this->assertSame("ci+$id@example.com", $big['DonorEmail']);
        $this->assertSame("000 000 $id", $big['DonorPhone']);
        $this->assertSame('Blurred', $big['DonorMessage']);
        $this->assertEquals(50, $big['Amount'], 'Columns that are not personal are kept');
        $this->assertEmpty($this->donation('small')['DonorPhone'], 'Empty values stay empty');
    }

    public function testExplicitRulesOverrideTheAutomaticPass(): void
    {
        Config::modify()->merge(Blurrer::class, 'rules', [
            'big_donations' => [
                'class' => Donation::class,
                'where' => '"LocalDataBlurrerTest_Donation"."Amount" > 30',
                'fields' => ['DonorMessage' => 'template:Gift {id}'],
            ],
            'donor_phones' => [
                'class' => Donation::class,
                'fields' => ['DonorPhone' => 'keep'],
            ],
        ]);

        $this->blur(['confirm' => true]);

        $id = $this->idFromFixture(Donation::class, 'big');
        $this->assertSame("Gift $id", $this->donation('big')['DonorMessage']);
        $this->assertSame('Blurred', $this->donation('small')['DonorMessage'], 'Rows outside the where are still auto-masked');
        $this->assertSame('021 555 1234', $this->donation('big')['DonorPhone'], '`keep` stops the automatic pass');
    }

    public function testOnlyRunsTheSelectedSteps(): void
    {
        $this->blur(['confirm' => true, 'only' => ['members']]);

        $id = $this->idFromFixture(Member::class, 'jane');
        $this->assertSame("Testy$id", DB::query("SELECT \"FirstName\" FROM \"Member\" WHERE \"ID\" = $id")->value());
        $this->assertSame('priya@example.org', $this->donation('big')['DonorEmail']);
    }

    public function testRevertsDraftChangesAndBlursUnpublishedRecords(): void
    {
        $this->blur(['confirm' => true]);

        $publishedId = $this->idFromFixture(Standard::class, 'published');
        $draft = DB::query("SELECT * FROM \"LocalDataBlurrerTest_Standard\" WHERE \"ID\" = $publishedId")->record();
        $this->assertSame('<p>Published standard</p>', $draft['Content'], 'Draft change reverted to live');
        $this->assertSame(1, (int) DB::query(
            "SELECT COUNT(*) FROM \"LocalDataBlurrerTest_Standard_Versions\" WHERE \"RecordID\" = $publishedId"
        )->value(), 'Old versions removed');

        $unpublishedId = $this->idFromFixture(Standard::class, 'unpublished');
        $unpublished = DB::query("SELECT * FROM \"LocalDataBlurrerTest_Standard\" WHERE \"ID\" = $unpublishedId")->record();
        $this->assertNotEmpty($unpublished, 'Unpublished record kept');
        $this->assertSame('Unpublished content', $unpublished['Title']);
        $this->assertStringContainsString('Unpublished content', $unpublished['Content']);
        $this->assertSame('Draft', $unpublished['Status'], 'Codes and states are not blurred');
        $this->assertSame("unpublished-$unpublishedId", $unpublished['URLSegment']);

        $versions = DB::query(
            "SELECT \"Content\" FROM \"LocalDataBlurrerTest_Standard_Versions\" WHERE \"RecordID\" = $unpublishedId"
        )->column();
        $this->assertNotEmpty($versions);
        foreach ($versions as $content) {
            $this->assertStringNotContainsString('UNRELEASED', (string) $content);
        }
        Versioned::withVersionedMode(function () use ($unpublishedId) {
            Versioned::set_stage(Versioned::DRAFT);
            $this->assertNotNull(Standard::get()->byID($unpublishedId), 'Still loads through the ORM');
        });
    }

    public function testIdentityComesFromTheEnvironment(): void
    {
        Environment::setEnv('LOCAL_DATA_BLURRER_FILE_NAME', 'normannlou');
        $blurrer = Blurrer::create();

        $identity = $blurrer->identity();
        $this->assertSame('Testy{id}', $identity['first_name']);
        $this->assertSame('Example{id}', $identity['last_name']);
        $this->assertSame('ci+{id}@example.com', $identity['email']);
        $this->assertSame('Testy{id} Example{id}', $identity['full_name']);
        $this->assertSame('normannlou', $blurrer->assetsConfig()['placeholder_name']);
    }

    /**
     * @return array{0:int,1:string} exit code and output
     */
    private function blur(array $options): array
    {
        $lines = [];
        $options['skip'] = array_merge($options['skip'] ?? [], ['assets']);
        $status = Blurrer::create()->run($options, function (string $line) use (&$lines) {
            $lines[] = $line;
        });
        return [$status, implode("\n", $lines)];
    }

    private function donation(string $name): array
    {
        $id = $this->idFromFixture(Donation::class, $name);
        return DB::query("SELECT * FROM \"LocalDataBlurrerTest_Donation\" WHERE \"ID\" = $id")->record();
    }

    private function snapshot(): string
    {
        $data = '';
        foreach (['Member', 'LocalDataBlurrerTest_Donation', 'LocalDataBlurrerTest_Standard',
            'LocalDataBlurrerTest_Standard_Live', 'LocalDataBlurrerTest_Standard_Versions'] as $table) {
            foreach (DB::query("SELECT * FROM \"$table\" ORDER BY \"ID\"") as $row) {
                $data .= json_encode($row);
            }
        }
        return $data;
    }
}
