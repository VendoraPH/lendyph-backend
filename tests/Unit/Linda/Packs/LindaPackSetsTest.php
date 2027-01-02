<?php

namespace Tests\Unit\Linda\Packs;

use App\Services\Linda\LindaMatcher;
use App\Services\Linda\Tools\Packs\LindaPacks;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\Linda\LindaTestCase;
use Tests\Unit\Linda\Model\LindaConfig;

/**
 * Each pack's own files in tests/Fixtures/linda/packs, found by themselves:
 * `<pack>.evaluation.php`, its question set (the shape of evaluation.php), and
 * `<pack>.access.php`, its access rows (read by LindaTopicAccessTest).
 */
class LindaPackSetsTest extends LindaTestCase
{
    use LindaConfig;
    use WithSamplePack;

    private const FOLDER = 'tests/Fixtures/linda/packs/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->atManila('2026-11-16 09:00');
        $this->setLindaConfig('fake');
    }

    /** @return array<string, array{string, string}> */
    public static function sets(): array
    {
        $sets = ['sample' => ['sample', 'tests/Fixtures/linda/sample-pack/evaluation.php']];

        foreach (glob(dirname(__DIR__, 4).'/'.self::FOLDER.'*.evaluation.php') ?: [] as $file) {
            $pack = basename($file, '.evaluation.php');
            $sets[$pack] = [$pack, self::FOLDER.basename($file)];
        }

        return $sets;
    }

    #[DataProvider('sets')]
    public function test_every_question_of_a_pack_is_understood_with_only_that_pack_on(string $pack, string $set): void
    {
        $pack === 'sample' ? $this->samplePack() : config()->set('linda.packs', [$pack]);
        $this->assertArrayHasKey($pack, app(LindaPacks::class)->active(), "{$set} is named after no pack");

        $exit = Artisan::call('linda:evaluate', ['--set' => $set]);
        $output = Artisan::output();

        $this->assertSame(0, preg_match_all('/^FAIL/m', $output), $output);
        $this->assertGreaterThanOrEqual(10, preg_match_all('/^PASS/m', $output), $output);
        $this->assertSame(0, $exit, $output);
    }

    public function test_every_pack_with_a_tool_brings_its_own_files(): void
    {
        $expected = [];
        foreach (app(LindaPacks::class)->all() as $name => $pack) {
            if ($pack::tools() !== []) {
                array_push($expected, "{$name}.access.php", "{$name}.evaluation.php");
            }
        }

        $this->assertEqualsCanonicalizing($expected, array_map(basename(...), glob(base_path(self::FOLDER.'*')) ?: []));
    }

    public function test_no_pack_changes_what_the_matcher_already_answers(): void
    {
        $cases = require base_path('tests/Fixtures/linda/evaluation.php');
        $read = fn (): array => array_map(fn (array $case) => LindaMatcher::match($case['question'])?->toArray(), $cases);

        config()->set('linda.packs', []);
        $off = array_filter($read());
        $this->assertGreaterThan(50, count($off));

        config()->set('linda.packs', array_keys(app(LindaPacks::class)->all()));
        $this->assertSame($off, array_intersect_key($read(), $off));

        $this->samplePack();
        $this->assertSame($off, array_intersect_key($read(), $off));
    }
}
