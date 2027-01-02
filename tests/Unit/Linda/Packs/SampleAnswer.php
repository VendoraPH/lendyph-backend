<?php

namespace Tests\Unit\Linda\Packs;

use App\Models\User;
use App\Services\Linda\Answers\Answer;
use App\Services\Linda\LindaIntent;
use App\Services\Linda\LindaLinks;
use App\Services\Linda\LindaPeriod;
use App\Services\Linda\LindaReply;
use App\Services\Linda\LindaScope;
use App\Services\Linda\Tools\LindaTool;
use App\Services\Linda\Tools\LindaToolPeriod;

/**
 * A made-up tool with every part a pack tool may declare. It borrows a
 * reserved topic and lives only in the tests, so no deployment can turn it on.
 */
final class SampleAnswer extends Answer
{
    public static function tool(): LindaTool
    {
        return new LindaTool(
            intent: LindaIntent::SavingsMaturities,
            module: 'savings',
            permissions: ['savings:view', 'reports:view'],
            subject: 'field visit figures',
            promptLine: 'Field visits (a made-up topic for tests), planned or done. "How many field visits are planned next month?", "Ilan ang bisita sa field?", "Pila ang duaw sa field?"',
            period: LindaToolPeriod::ThisMonth,
            inOpenQuestions: true,
            phrases: ['field visits', 'field visit', 'bisita sa field', 'duaw sa field', 'planned', 'pila ang total collections', 'pila ang total collection', 'magkano ang total collections', 'ana sa field'],
            help: 'field visits',
            takesFuture: true,
            choices: [
                'date' => ['by date', 'kada petsa', 'matag petsa'],
                'method' => ['by method', 'kada paraan', 'matag paagi'],
            ],
        );
    }

    public function build(User $user, LindaScope $scope, ?LindaPeriod $period, #[\SensitiveParameter] ?string $question = null): LindaReply
    {
        return $this->reply(
            'Field visits, '.$period?->label.', by '.($this->choice ?? 'nothing').'.',
            [],
            LindaLinks::forPeriod($user, $period, $scope->branchId, 'field_visits', 'field_visit_rules', 'daily_collection'),
        );
    }
}
