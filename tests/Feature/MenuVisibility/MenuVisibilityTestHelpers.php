<?php

namespace Tests\Feature\MenuVisibility;

use App\Models\User;
use App\Services\MenuVisibility\MenuVisibility;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

/**
 * Menu Visibility (finish run round 6) in tests: staff with real Sanctum
 * tokens, one request each, and menus hidden through MenuVisibility::save(),
 * as Vendora CRM's settings channel saves them.
 */
trait MenuVisibilityTestHelpers
{
    public function staffWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function superAdmin(): User
    {
        return User::query()->where('username', 'super_admin')->firstOrFail();
    }

    public function tokenFor(User $user): string
    {
        return $user->createToken('auth-token', ['*'], now()->addMinutes(30))->plainTextToken;
    }

    /**
     * One request on a bearer token, with the guards forgotten first, so two
     * tokens in one test never share the user an earlier request resolved.
     */
    public function asToken(string $token, string $method, string $uri, array $data = [], array $server = []): TestResponse
    {
        $this->forgetSignIns();

        return $this->withServerVariables($server)->withToken($token)->json($method, $uri, $data);
    }

    /**
     * One request as its caller: a super admin's token on a staff route
     * (`staff`), the member token the test keeps in `$this->memberToken` on a
     * portal route (`member`), or nobody on a public one (`none`).
     *
     * @param  array{0: string, 1: string, 2: string, 3?: array<string, mixed>}  $request
     */
    public function callAs(array $request): TestResponse
    {
        [$method, $uri, $caller] = $request;

        $this->forgetSignIns();

        $token = match ($caller) {
            'staff' => $this->tokenFor($this->superAdmin()),
            'member' => $this->memberToken,
            default => null,
        };

        return $token === null
            ? $this->json($method, $uri, $request[3] ?? [])
            : $this->withToken($token)->json($method, $uri, $request[3] ?? []);
    }

    /** @param  list<string>  $keys */
    public function hideModules(array $keys, ?User $by = null): void
    {
        app(MenuVisibility::class)->save($keys, $by ?? $this->superAdmin());
    }

    private function forgetSignIns(): void
    {
        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withServerVariables([]);
    }
}
