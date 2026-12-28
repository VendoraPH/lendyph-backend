<?php

namespace Tests\Unit\Linda\Model;

use App\Services\Linda\Model\LindaPrompt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\Linda\LindaTestCase;

/**
 * The classifier's instructions and answer format, byte for byte, against the
 * copies in tests/Fixtures/linda/frozen (each file ends with one line break).
 *
 * A change here changes what the provider is sent, what each question costs
 * and how questions are read, so a copy is only replaced on purpose, in the
 * pull request that means to change the instructions.
 */
class LindaPromptFrozenTest extends LindaTestCase
{
    /** @return array<string, array{bool, string}> */
    public static function switches(): array
    {
        return ['open questions off' => [false, 'off'], 'open questions on' => [true, 'on']];
    }

    #[DataProvider('switches')]
    public function test_the_instructions_are_exactly_the_stored_copy(bool $on, string $name): void
    {
        config()->set('linda.open_questions', $on);

        $this->assertSame(self::frozen("system-open-questions-{$name}.txt"), LindaPrompt::system()."\n");
    }

    #[DataProvider('switches')]
    public function test_the_answer_format_is_exactly_the_stored_copy(bool $on, string $name): void
    {
        config()->set('linda.open_questions', $on);

        $this->assertSame(
            self::frozen("schema-open-questions-{$name}.json"),
            json_encode(LindaPrompt::schema(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
        );
    }

    private static function frozen(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/Fixtures/linda/frozen/'.$file);
    }
}
