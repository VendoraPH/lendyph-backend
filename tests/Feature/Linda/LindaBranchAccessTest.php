<?php

namespace Tests\Feature\Linda;

use App\Http\Middleware\EnsureLindaSeesAllBranches;
use App\Http\Requests\Linda\UpdateLindaSettingsRequest;
use App\Models\LindaQuestion;
use App\Models\LindaSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\BranchAccess;
use App\Services\Linda\Model\FakeModel;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;

/**
 * Linda needs access to all branches: `linda:use` without it gets one fixed
 * 403, with no lookup, no model call and no question log row. Every Linda route
 * carries that check or the settings' own. LindaChatRouteTest covers the
 * request limits.
 */
class LindaBranchAccessTest extends LindaAnswersTestCase
{
    private const URL = '/api/linda/chat';

    private const REFUSAL = 'Linda is available only to accounts that can see all branches.';

    /** Everything Linda's topics and lookups ask for, apart from the branches. */
    private const PERMISSIONS = ['reports:view', 'loans:view', 'borrowers:view', 'payments:view', 'linda:use'];

    private FakeModel $fake;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('linda.enabled', true);
        config()->set('linda.driver', 'fake');
        config()->set('linda.model', 'claude-haiku-5-5');
        config()->set('linda.monthly_cap', '1000.00');
        config()->set('linda.usd_to_php', '62.00');
        $this->fake = new FakeModel;
        $this->app->instance(FakeModel::class, $this->fake);
    }

    public function test_a_branch_only_user_gets_the_same_refusal_whatever_was_asked(): void
    {
        $own = $this->member($this->branch, 'Ana', 'Cruz');
        $other = $this->member($this->far, 'Rosa', 'Malaya');
        $loan = $this->releaseTo($other, 60000);
        $user = $this->branchUser(self::PERMISSIONS);
        $bodies = [];

        foreach ([
            'own member, by name' => 'Is Ana Cruz overdue?',
            'own member, by code' => "Balance of {$own->borrower_code}",
            'another branch\'s member, by name' => 'Is Rosa Malaya overdue?',
            'another branch\'s member, by code' => "Balance of {$other->borrower_code}",
            'a made-up name' => 'Is Zenaida Walangtao overdue?',
            'another branch\'s loan' => "Status of {$loan->loan_account_number}",
            'a fixed topic' => 'How much have we collected this month?',
            'a question for the model' => 'How much interest did we earn this month?',
            'help' => 'What can you do?',
            'not a valid question' => '',
        ] as $case => $question) {
            $response = $this->actingAs($user)->postJson(self::URL, ['message' => $question])->assertForbidden();

            $this->assertSame(self::REFUSAL, $response->json('message'), $case);
            $bodies[$case] = $response->getContent();
        }

        $this->assertCount(1, array_unique($bodies));
        $this->assertSame([], $this->fake->requests);
        $this->assertSame([], $this->fake->writeRequests);
        $this->assertSame(0, LindaQuestion::query()->count());
    }

    public function test_several_branches_or_none_are_refused_too(): void
    {
        foreach ([
            'two branches' => $this->userWith(self::PERMISSIONS, $this->branch, $this->far),
            'no branch' => $this->userWith(self::PERMISSIONS),
        ] as $case => $user) {
            $response = $this->actingAs($user)->postJson(self::URL, ['message' => 'How many active loans do we have?'])->assertForbidden();

            $this->assertSame(self::REFUSAL, $response->json('message'), $case);
        }

        $this->assertSame(0, LindaQuestion::query()->count());
    }

    public function test_every_account_that_sees_all_branches_is_answered(): void
    {
        $admin = User::factory()->inBranches($this->branch)->create();
        $admin->assignRole('admin');

        $bySecondRole = $this->branchUser(self::PERMISSIONS);
        $bySecondRole->assignRole(Role::create(['name' => 'all_branches', 'guard_name' => 'web'])->givePermissionTo(BranchAccess::VIEW_ALL));

        $directly = $this->branchUser(self::PERMISSIONS);
        $directly->givePermissionTo(BranchAccess::VIEW_ALL);

        foreach ([
            'super admin' => $this->admin,
            'admin' => $admin,
            'by one role' => $this->headOffice(self::PERMISSIONS),
            'by a second role' => $bySecondRole,
            'directly' => $directly,
        ] as $case => $user) {
            $this->assertSame(
                'loan_summary',
                $this->actingAs($user->fresh())->postJson(self::URL, ['message' => 'How many active loans do we have?'])->json('data.intent'),
                $case,
            );
        }

        $this->assertSame(5, LindaQuestion::query()->where('outcome', 'answered')->count());
    }

    public function test_all_branches_without_linda_use_is_refused_as_before(): void
    {
        $this->actingAs($this->headOffice())->postJson(self::URL, ['message' => 'How many active loans do we have?'])
            ->assertForbidden()
            ->assertJsonPath('message', 'This action is unauthorized.');

        $this->assertSame(0, LindaQuestion::query()->count());
    }

    public function test_while_linda_is_off_a_branch_only_user_is_told_so(): void
    {
        config()->set('linda.enabled', false);

        $this->actingAs($this->branchUser(self::PERMISSIONS))->postJson(self::URL, ['message' => 'Hi'])
            ->assertStatus(501)
            ->assertJsonPath('error_code', 'linda_off');
    }

    /**
     * Asked of each registered route, so one added later without either check
     * fails here. The caller holds both Linda permissions, so only the branch
     * check can refuse.
     */
    public function test_every_linda_route_needs_access_to_all_branches(): void
    {
        $user = $this->branchUser([...self::PERMISSIONS, 'linda:settings']);
        $checked = [];

        foreach (Router::getRoutes()->getRoutes() as $route) {
            if (! $this->isLindas($route)) {
                continue;
            }

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $label = $method.' '.$route->uri();
                $response = $this->actingAs($user)->json($method, '/'.preg_replace('/\{[^}]+\}/', '999999', $route->uri()), [
                    'message' => 'How many active loans do we have?',
                    'model' => 'claude-sonnet-5-5',
                ]);

                $this->assertSame(403, $response->getStatusCode(), "{$label} doesn't check for access to all branches.");
                $this->assertContains($response->json('message'), [EnsureLindaSeesAllBranches::REFUSAL, UpdateLindaSettingsRequest::COMPANY_WIDE_REFUSAL], $label);
                $checked[] = $label;
            }
        }

        $this->assertEqualsCanonicalizing(
            ['POST api/linda/chat', 'GET api/linda/settings', 'PUT api/linda/settings'],
            array_values(array_intersect($checked, ['POST api/linda/chat', 'GET api/linda/settings', 'PUT api/linda/settings'])),
        );
        $this->assertSame(0, LindaQuestion::query()->count());
        $this->assertSame(0, LindaSetting::query()->count());
    }

    /** A route under /linda, or one a Linda controller answers from elsewhere. */
    private function isLindas(Route $route): bool
    {
        return preg_match('#(^|/)linda(/|$)#', $route->uri()) === 1
            || str_contains($route->getActionName(), 'Controllers\\Api\\Linda\\');
    }
}
