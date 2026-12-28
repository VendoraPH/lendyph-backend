<?php

namespace Tests\Feature\Linda;

use App\Models\User;
use App\Services\Linda\Answers\Answer;
use App\Services\Linda\Answers\CollectionSummaryAnswer;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaLinks;
use App\Services\Linda\LindaMatcher;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaScope;
use App\Services\Linda\LindaText;
use App\Services\Linda\Tools\LindaTool;
use App\Services\Linda\Tools\LindaToolPeriod;
use App\Services\Linda\Tools\LindaToolRegistry;
use App\Services\Linda\Tools\Packs\LindaPack;
use App\Services\Linda\Tools\Packs\LindaPacks;
use App\Services\MenuVisibility\MenuModules;
use Error;
use Illuminate\Support\Arr;
use ReflectionClass;
use Spatie\Permission\Models\Permission;
use Tests\Unit\Linda\Packs\SampleAnswer;
use Tests\Unit\Linda\Packs\SamplePack;

/**
 * Every tool is whole: its class is registered, it has a LindaIntent case of
 * its own, and it names permissions and a menu module that exist. The checks
 * are run on broken tools too, so a check that stops catching one fails here.
 */
class LindaToolRegistryTest extends LindaTopicTestCase
{
    /** The intents no tool answers: the lookups, how-to, open and unsupported questions. */
    private const NOT_TOOLS = ['loan_details', 'borrower_lookup', 'transaction_lookup', 'how_to', 'open_question', 'unsupported_question'];

    /** The topics kept for the packs' tools: none has a tool while its pack is off. */
    private const RESERVED = ['loan_applications', 'savings_maturities', 'payment_breakdown', 'loan_setting_changes'];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('linda.packs', array_keys(app(LindaPacks::class)->all()));
    }

    public function test_every_answer_class_is_a_registered_whole_tool(): void
    {
        $classes = self::answerClasses();

        // A floor, so the search can't silently find nothing.
        $this->assertGreaterThanOrEqual(18, count($classes));
        $this->assertSame([], self::problems($classes, LindaToolRegistry::classes()));
    }

    public function test_every_intent_is_a_tool_or_a_known_other_kind(): void
    {
        config()->set('linda.packs', []);
        $withoutTool = array_values(array_filter(LindaIntent::cases(), fn (LindaIntent $intent) => LindaToolRegistry::classFor($intent) === null));

        $this->assertEqualsCanonicalizing([...self::NOT_TOOLS, ...self::RESERVED], array_map(fn (LindaIntent $intent) => $intent->value, $withoutTool));
    }

    public function test_every_pack_tool_answers_a_topic_kept_for_a_pack(): void
    {
        $topics = array_map(fn (LindaTool $tool) => $tool->intent->value, LindaToolRegistry::packTools());

        $this->assertSame([], array_values(array_diff($topics, self::RESERVED)));
    }

    public function test_every_pack_page_is_whole(): void
    {
        $this->assertSame([], self::pageProblems(app(LindaPacks::class)->all()));
        $this->assertSame(
            ['daily_collection is one of Linda\'s own pages', 'open_page names no permission', 'typo_page names an unknown permission: loans:veiw', 'typo_page has no path of its own', 'daily_collection is one of Linda\'s own pages'],
            self::pageProblems(['sample' => SamplePack::class, 'broken' => PackWithBrokenPages::class]),
        );
    }

    public function test_every_tool_has_its_hand_written_access_row(): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(fn (string $class) => $class::tool()->intent->value, LindaToolRegistry::classes()),
            array_keys(LindaTopicAccessTest::topics()),
        );
    }

    public function test_the_checks_catch_a_broken_tool(): void
    {
        $registered = [CollectionSummaryAnswer::class];
        $broken = fn (string $class): array => self::problems([CollectionSummaryAnswer::class, $class], [...$registered, $class]);

        $this->assertSame([], self::problems($registered, $registered));
        $this->assertSame(['ToolWithNoCase has no LindaIntent case'], $broken(ToolWithNoCase::class));
        $this->assertSame(['ToolWithNoPermission names no permission'], $broken(ToolWithNoPermission::class));
        $this->assertSame(['ToolWithUnknownNames names an unknown permission: loans:veiw', 'ToolWithUnknownNames names an unknown module: laons'], $broken(ToolWithUnknownNames::class));
        $this->assertSame(['ToolWithATakenCase shares collection_summary with CollectionSummaryAnswer'], $broken(ToolWithATakenCase::class));
        $this->assertSame(['ToolWithATakenCase is not registered'], self::problems([CollectionSummaryAnswer::class, ToolWithATakenCase::class], $registered));
        $this->assertSame([], $broken(SampleAnswer::class));
        $this->assertSame([
            'ToolWithBrokenParts has a phrase that isn\'t cleaned text: Loan  Queue',
            'ToolWithBrokenParts shares the phrase "collections" with the matcher',
            'ToolWithBrokenParts has a phrase that names a period: applied next month',
            'ToolWithBrokenParts has a choice called none',
            'ToolWithBrokenParts has a choice key that isn\'t small letters: Date',
            'ToolWithBrokenParts has a choice key that isn\'t small letters: 30',
            'ToolWithBrokenParts takes a future period but no period',
        ], $broken(ToolWithBrokenParts::class));
        $this->assertSame(
            ['ToolWithATakenPhrase shares the phrase "field visits" with SampleAnswer'],
            self::problems([SampleAnswer::class, ToolWithATakenPhrase::class], [SampleAnswer::class, ToolWithATakenPhrase::class]),
        );
    }

    public function test_a_tool_with_no_permission_opens_for_nobody(): void
    {
        $this->assertFalse((new ToolWithNoPermission)->allows($this->admin));
        $this->assertFalse((new ToolWithNoPermission)->allows($this->headOffice()));
    }

    public function test_a_page_with_no_permission_opens_for_nobody(): void
    {
        $this->brokenPack();

        foreach ([$this->admin, $this->headOffice()] as $user) {
            $this->assertSame([], LindaLinks::for($user, 'open_page'));
            $this->assertSame([], LindaLinks::forPeriod($user, LindaPeriod::named('this_month'), null, 'open_page'));
        }
    }

    public function test_a_faulty_tool_of_a_pack_is_caught_wherever_its_file_is(): void
    {
        $this->brokenPack();

        $this->assertContains('ToolWithBrokenParts has a choice called none', self::problems(self::answerClasses(), LindaToolRegistry::classes()));
    }

    public function test_choice_keys_are_sent_as_text(): void
    {
        $this->brokenPack();

        $this->assertSame(['loan_applications' => ['none', 'Date', '30']], LindaToolRegistry::choices());
    }

    private function brokenPack(): void
    {
        $this->app->instance(LindaPacks::class, new class extends LindaPacks
        {
            public function all(): array
            {
                return ['broken' => PackWithBrokenPages::class];
            }
        });
        config()->set('linda.packs', ['broken']);
    }

    /** @return list<class-string<Answer>> every tool class in the Answers and Tools folders, and every registered one */
    private static function answerClasses(): array
    {
        $classes = LindaToolRegistry::classes();

        foreach (['Answers', 'Tools'] as $folder) {
            foreach (glob(app_path("Services/Linda/{$folder}/*.php")) ?: [] as $file) {
                $class = "App\\Services\\Linda\\{$folder}\\".basename($file, '.php');

                if (is_subclass_of($class, Answer::class) && ! (new ReflectionClass($class))->isAbstract()) {
                    $classes[] = $class;
                }
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * What is missing from each tool, in words.
     *
     * @param  list<class-string<Answer>>  $classes
     * @param  list<class-string<Answer>>  $registered
     * @return list<string>
     */
    private static function problems(array $classes, array $registered): array
    {
        $problems = [];
        $owners = [];
        $phraseOwners = self::matcherPhrases();

        foreach ($classes as $class) {
            $name = class_basename($class);

            if (! in_array($class, $registered, true)) {
                $problems[] = "{$name} is not registered";

                continue;
            }

            try {
                $tool = $class::tool();
            } catch (Error) {
                $problems[] = "{$name} has no LindaIntent case";

                continue;
            }

            if ($tool->permissions === []) {
                $problems[] = "{$name} names no permission";
            }

            foreach ($tool->permissions as $permission) {
                if (! Permission::where('name', $permission)->exists()) {
                    $problems[] = "{$name} names an unknown permission: {$permission}";
                }
            }

            if (! MenuModules::has($tool->module)) {
                $problems[] = "{$name} names an unknown module: {$tool->module}";
            }

            if (isset($owners[$tool->intent->value])) {
                $problems[] = "{$name} shares {$tool->intent->value} with {$owners[$tool->intent->value]}";
            }

            $owners[$tool->intent->value] ??= $name;

            foreach ([$tool->phrases, ...array_values($tool->choices)] as $list) {
                foreach ($list as $phrase) {
                    if ($phrase === '' || LindaText::clean($phrase) !== $phrase) {
                        $problems[] = "{$name} has a phrase that isn't cleaned text: {$phrase}";
                    }
                }
            }

            foreach ($tool->phrases as $phrase) {
                if (isset($phraseOwners[$phrase])) {
                    $problems[] = "{$name} shares the phrase \"{$phrase}\" with {$phraseOwners[$phrase]}";
                }

                $phraseOwners[$phrase] ??= $name;

                // The period is taken out first, so such a phrase would never be found.
                $period = LindaPeriod::extract($phrase, true);

                if ($period['refused'] || $period['period'] !== null) {
                    $problems[] = "{$name} has a phrase that names a period: {$phrase}";
                }
            }

            // "none" is the answer format's own word for no choice.
            if (isset($tool->choices['none'])) {
                $problems[] = "{$name} has a choice called none";
            }

            // LindaTool::choice() reads small letters, and PHP turns a key of digits into a number.
            foreach (array_keys($tool->choices) as $key) {
                if (preg_match('/^[a-z][a-z0-9_]*$/', (string) $key) !== 1) {
                    $problems[] = "{$name} has a choice key that isn't small letters: {$key}";
                }
            }

            if ($tool->takesFuture && $tool->period === LindaToolPeriod::None) {
                $problems[] = "{$name} takes a future period but no period";
            }
        }

        return $problems;
    }

    /** @return array<string, string> every phrase and word in the matcher's own lists */
    private static function matcherPhrases(): array
    {
        $phrases = [];

        foreach ((new ReflectionClass(LindaMatcher::class))->getConstants() as $list) {
            foreach (is_array($list) ? Arr::flatten($list) : [] as $phrase) {
                $phrases[$phrase] = 'the matcher';
            }
        }

        return $phrases;
    }

    /**
     * What is missing from each pack's pages, in words.
     *
     * @param  array<string, class-string<LindaPack>>  $packs
     * @return list<string>
     */
    private static function pageProblems(array $packs): array
    {
        $problems = [];
        $own = (new ReflectionClass(LindaLinks::class))->getConstant('PAGES');
        $taken = array_fill_keys(array_keys($own), true);

        foreach ($packs as $pack) {
            foreach ($pack::pages() as $key => $page) {
                if (isset($taken[$key])) {
                    $problems[] = isset($own[$key]) ? "{$key} is one of Linda's own pages" : "{$key} is in two packs";
                }

                $taken[$key] = true;

                if ($page['needs'] === []) {
                    $problems[] = "{$key} names no permission";
                }

                foreach ($page['needs'] as $permission) {
                    if (! Permission::where('name', $permission)->exists()) {
                        $problems[] = "{$key} names an unknown permission: {$permission}";
                    }
                }

                if (preg_match('#^/[a-z]#', $page['url']) !== 1) {
                    $problems[] = "{$key} has no path of its own";
                }
            }
        }

        return $problems;
    }
}

final class PackWithBrokenPages extends LindaPack
{
    public static function tools(): array
    {
        return [ToolWithBrokenParts::class];
    }

    public static function pages(): array
    {
        return [
            'open_page' => ['label' => 'Open', 'url' => '/loans', 'needs' => []],
            'typo_page' => ['label' => 'Open', 'url' => 'https://example.com', 'needs' => ['loans:veiw']],
            'daily_collection' => ['label' => 'Open', 'url' => '/loans', 'needs' => ['loans:view']],
        ];
    }
}

abstract class BrokenTool extends Answer
{
    public function build(User $user, LindaScope $scope, ?LindaPeriod $period, #[\SensitiveParameter] ?string $question = null): LindaReply
    {
        return $this->reply('', [], []);
    }
}

final class ToolWithNoCase extends BrokenTool
{
    public static function tool(): LindaTool
    {
        return new LindaTool(constant(LindaIntent::class.'::NoSuchTopic'), 'loans', ['loans:view'], 'figures', 'A line.');
    }
}

final class ToolWithBrokenParts extends BrokenTool
{
    public static function tool(): LindaTool
    {
        return new LindaTool(
            LindaIntent::LoanApplications, 'loans', ['loans:view'], 'figures', 'A line.',
            phrases: ['Loan  Queue', 'collections', 'applied next month'], takesFuture: true, choices: ['none' => ['either way'], 'Date' => ['by day'], '30' => ['by thirty']],
        );
    }
}

final class ToolWithATakenPhrase extends BrokenTool
{
    public static function tool(): LindaTool
    {
        return new LindaTool(LindaIntent::LoanApplications, 'loans', ['loans:view'], 'figures', 'A line.', phrases: ['field visits']);
    }
}

final class ToolWithNoPermission extends BrokenTool
{
    public static function tool(): LindaTool
    {
        return new LindaTool(LindaIntent::LoanSummary, 'loans', [], 'figures', 'A line.');
    }
}

final class ToolWithUnknownNames extends BrokenTool
{
    public static function tool(): LindaTool
    {
        return new LindaTool(LindaIntent::LoanSummary, 'laons', ['loans:veiw'], 'figures', 'A line.');
    }
}

final class ToolWithATakenCase extends BrokenTool
{
    public static function tool(): LindaTool
    {
        return new LindaTool(LindaIntent::CollectionSummary, 'payments', ['reports:view'], 'figures', 'A line.');
    }
}
