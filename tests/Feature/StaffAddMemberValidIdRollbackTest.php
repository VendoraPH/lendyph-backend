<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Borrower;
use App\Models\Document;
use App\Services\ValidIdService;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PDOException;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\SetupLendyPH;

/**
 * Staff Add Member stores the member and its valid IDs together (ClickUp
 * 14zfbg0fyd8): a failed file or row leaves no member, no ID row, no audit row
 * and no file. These run outside the per-test transaction, as production does,
 * so the create's own transaction (GeneratedNumberWrite) is what rolls back.
 */
class StaffAddMemberValidIdRollbackTest extends TestCase
{
    use SetupLendyPH;

    protected bool $wrapsEachTestInTransaction = false;

    private const DEADLOCK = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAndLogin();
        Storage::fake('private');
    }

    /** @return array<string, mixed> */
    private function memberPayload(array $ids): array
    {
        return [
            'first_name' => 'Lorna',
            'last_name' => 'Villanueva',
            'birthdate' => '1988-04-02',
            'gender' => 'female',
            'civil_status' => 'single',
            'contact_number' => '09171234567',
            'street_address' => '12 Rizal St.',
            'city' => 'Butuan',
            'province' => 'Agusan del Norte',
            'branch_id' => $this->branch->id,
            'valid_ids' => $ids,
        ];
    }

    /** @return array<string, int> */
    private function state(): array
    {
        return [
            'members' => Borrower::count(),
            'pledges' => DB::table('share_capital_pledges')->count(),
            'documents' => Document::count(),
            'audit' => AuditLog::count(),
        ];
    }

    public function test_a_row_that_fails_to_save_rolls_the_whole_create_back(): void
    {
        $before = $this->state();
        $created = 0;
        Document::creating(function () use (&$created): void {
            if (++$created === 2) {
                throw new RuntimeException('documents insert failed');
            }
        });

        $this->withoutExceptionHandling();

        try {
            $this->postJson('/api/borrowers', $this->memberPayload([
                ['type' => 'passport', 'id_number' => 'P1', 'front_file' => UploadedFile::fake()->image('a.jpg')],
                ['type' => 'sss', 'id_number' => 'S1', 'front_file' => UploadedFile::fake()->image('b.jpg')],
            ]));
            $this->fail('The create should have failed.');
        } catch (RuntimeException $e) {
            $this->assertSame('documents insert failed', $e->getMessage());
        }

        $this->assertSame($before, $this->state());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    /**
     * The private disk, failing its second write: `false`, as the real disk
     * answers with `'throw' => false`, or an exception.
     */
    private function diskFailingOnSecondWrite(bool $throws): FilesystemAdapter
    {
        $real = Storage::disk('private');
        $failing = new class($real->getDriver(), $real->getAdapter(), $real->getConfig()) extends FilesystemAdapter
        {
            public bool $throws = false;

            private int $writes = 0;

            public function putFileAs($path, $file, $name = null, $options = [])
            {
                if (++$this->writes === 2) {
                    if ($this->throws) {
                        throw new RuntimeException('disk full');
                    }

                    return false;
                }

                return parent::putFileAs($path, $file, $name, $options);
            }
        };
        $failing->throws = $throws;
        Storage::set('private', $failing);

        return $real;
    }

    /** @return array<string, mixed> */
    private function frontAndBack(): array
    {
        return [
            'type' => 'passport',
            'id_number' => 'P1',
            'front_file' => UploadedFile::fake()->image('a.jpg'),
            'back_file' => UploadedFile::fake()->image('b.jpg'),
        ];
    }

    /**
     * The unsaved picture is logged once, naming only the owner and the path
     * it came from: never a file name or path.
     */
    private function assertLoggedOnce(string $source, ?int $ownerId = null): void
    {
        Log::shouldHaveReceived('error')->once()->withArgs(
            function (string $message, array $context) use ($source, $ownerId): bool {
                $this->assertSame(['owner', 'owner_id', 'source'], array_keys($context));
                $this->assertSame('member', $context['owner']);
                $this->assertIsInt($context['owner_id']);
                if ($ownerId !== null) {
                    $this->assertSame($ownerId, $context['owner_id']);
                }
                $this->assertSame($source, $context['source']);
                $this->assertStringNotContainsString('.jpg', $message.json_encode($context));

                return true;
            }
        );
    }

    public function test_a_disk_that_answers_false_fails_the_create_in_words_and_keeps_nothing(): void
    {
        $before = $this->state();
        $real = $this->diskFailingOnSecondWrite(throws: false);
        Log::spy();

        $this->postJson('/api/borrowers', $this->memberPayload([$this->frontAndBack()]))
            ->assertStatus(503)
            ->assertExactJson(['message' => ValidIdService::STORAGE_FAILED]);

        $this->assertLoggedOnce(ValidIdService::SOURCE_STAFF_CREATE);

        $this->assertSame($before, $this->state());
        $this->assertSame([], $real->allFiles());
    }

    public function test_a_disk_that_throws_rolls_the_create_back_and_leaves_no_file(): void
    {
        $before = $this->state();
        $real = $this->diskFailingOnSecondWrite(throws: true);

        $this->withoutExceptionHandling();

        try {
            $this->postJson('/api/borrowers', $this->memberPayload([$this->frontAndBack()]));
            $this->fail('The create should have failed.');
        } catch (RuntimeException $e) {
            $this->assertSame('disk full', $e->getMessage());
        }

        $this->assertSame($before, $this->state());
        $this->assertSame([], $real->allFiles());
    }

    public function test_an_id_added_later_on_a_disk_that_answers_false_is_refused_in_words_and_keeps_nothing(): void
    {
        $member = Borrower::factory()->create(['branch_id' => $this->branch->id]);
        $before = $this->state();
        $real = $this->diskFailingOnSecondWrite(throws: false);
        Log::spy();

        $this->postJson("/api/borrowers/{$member->id}/valid-ids", $this->frontAndBack())
            ->assertStatus(503)
            ->assertExactJson(['message' => ValidIdService::STORAGE_FAILED]);

        $this->assertLoggedOnce(ValidIdService::SOURCE_ADDED_LATER, $member->id);

        $this->assertSame($before, $this->state());
        $this->assertSame([], $real->allFiles());
    }

    public function test_a_public_registrations_id_on_a_disk_that_answers_false_is_refused_in_words_and_keeps_nothing(): void
    {
        $this->app['auth']->forgetGuards();
        $payload = $this->memberPayload([]);
        unset($payload['valid_ids']);
        $registration = $this->postJson('/api/borrowers', [...$payload, 'status' => 'pending'])->assertCreated();
        $memberId = $registration->json('data.id');
        $token = $registration->json('data.submission_token');

        $before = $this->state();
        $real = $this->diskFailingOnSecondWrite(throws: false);
        Log::spy();

        $this->withHeader('X-Submission-Token', $token)
            ->postJson("/api/borrowers/{$memberId}/valid-ids", $this->frontAndBack())
            ->assertStatus(503)
            ->assertExactJson(['message' => ValidIdService::STORAGE_FAILED]);

        $this->assertLoggedOnce(ValidIdService::SOURCE_PUBLIC_REGISTRATION, $memberId);

        $this->assertSame($before, $this->state());
        $this->assertSame([], $real->allFiles());
    }

    public function test_a_create_retried_after_a_deadlock_keeps_only_the_files_its_rows_point_at(): void
    {
        $before = $this->state();
        $fired = 0;
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$fired): void {
            if ($fired >= 1 || ! str_starts_with($query, 'insert into `documents`')) {
                return;
            }
            $fired++;

            [$sqlState, $driverCode, $driverMessage] = self::DEADLOCK;
            $pdo = new PDOException("SQLSTATE[{$sqlState}]: General error: {$driverCode} {$driverMessage}");
            $pdo->errorInfo = self::DEADLOCK;
            (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, $sqlState);

            throw new QueryException(DB::connection()->getName(), $query, $bindings, $pdo);
        });

        $response = $this->postJson('/api/borrowers', $this->memberPayload([
            ['type' => 'passport', 'id_number' => 'P1', 'front_file' => UploadedFile::fake()->image('a.jpg')],
        ]))->assertCreated();

        $this->assertSame(1, $fired);
        $member = Borrower::findOrFail($response->json('data.id'));
        $paths = $member->documents()->pluck('file_path')->all();
        $this->assertCount(1, $paths);
        $this->assertSame($paths, Storage::disk('private')->allFiles());
        $this->assertSame($before['members'] + 1, Borrower::count());
        $this->assertSame($before['documents'] + 1, Document::count());
    }
}
