<?php

namespace Tests\Feature\Linda;

use App\Models\User;
use App\Services\Linda\Answers\Answer;
use App\Services\Linda\Answers\CollectionSummaryAnswer;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaScope;
use App\Services\Linda\Tools\LindaTool;
use App\Services\Linda\Tools\LindaToolRegistry;
use App\Services\MenuVisibility\MenuModules;
use Error;
use ReflectionClass;
use Spatie\Permission\Models\Permission;

/**
 * Every tool is whole: its class is registered, it has a LindaIntent case of
 * its own, and it names permissions and a menu module that exist. The checks
 * are run on broken tools too, so a check that stops catching one fails here.
 */
class LindaToolRegistryTest extends LindaTopicTestCase
{
    /** The intents no tool answers: the lookups, how-to, open and unsupported questions. */
    private const NOT_TOOLS = ['loan_details', 'borrower_lookup', 'transaction_lookup', 'how_to', 'open_question', 'unsupported_question'];

    public function test_every_answer_class_is_a_registered_whole_tool(): void
    {
        $classes = self::answerClasses();

        // A floor, so the search can't silently find nothing.
        $this->assertGreaterThanOrEqual(18, count($classes));
        $this->assertSame([], self::problems($classes, LindaToolRegistry::classes()));
    }

    public function test_every_intent_is_a_tool_or_a_known_other_kind(): void
    {
        $withoutTool = array_values(array_filter(LindaIntent::cases(), fn (LindaIntent $intent) => LindaToolRegistry::classFor($intent) === null));

        $this->assertEqualsCanonicalizing(self::NOT_TOOLS, array_map(fn (LindaIntent $intent) => $intent->value, $withoutTool));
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
    }

    public function test_a_tool_with_no_permission_opens_for_nobody(): void
    {
        $this->assertFalse((new ToolWithNoPermission)->allows($this->admin));
        $this->assertFalse((new ToolWithNoPermission)->allows($this->headOffice()));
    }

    /** @return list<class-string<Answer>> every tool class in the Answers and Tools folders */
    private static function answerClasses(): array
    {
        $classes = [];

        foreach (['Answers', 'Tools'] as $folder) {
            foreach (glob(app_path("Services/Linda/{$folder}/*.php")) ?: [] as $file) {
                $class = "App\\Services\\Linda\\{$folder}\\".basename($file, '.php');

                if (is_subclass_of($class, Answer::class) && ! (new ReflectionClass($class))->isAbstract()) {
                    $classes[] = $class;
                }
            }
        }

        return $classes;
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
        }

        return $problems;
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
