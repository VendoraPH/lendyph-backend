<?php

namespace App\Http\Requests\Borrower;

use App\Http\Requests\Borrower\Concerns\HasBorrowerRules;
use App\Models\Borrower;
use App\Rules\BranchTakesNew;
use App\Rules\NoDuplicateBorrower;
use App\Services\BorrowerSubmissionTokenService;
use App\Services\BranchAccess;
use App\Services\Branches\BranchWriteGuard;
use App\Services\ValidIdService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreBorrowerRequest extends FormRequest
{
    use HasBorrowerRules;

    /**
     * Memoised result of existingRegistration().
     *
     * The controller needs it to decide whether to insert at all; the lookup
     * runs once per request.
     */
    private ?Borrower $existingRegistration = null;

    private bool $existingRegistrationResolved = false;

    /**
     * Whether a signed-in create takes the new member's valid IDs
     * (takesValidIds()). Only the online application hand-off turns it off.
     */
    private bool $validIdsAccepted = true;

    public function authorize(): bool
    {
        // Anonymous public-registration callers are allowed through here so
        // the response stays at 422 (validation) instead of 403 (auth) when
        // they submit the wrong status. The `status` rule below enforces the
        // pending-only constraint for unauthenticated requests.
        if (! $this->user()) {
            return true;
        }

        return $this->user()->can('borrowers:create');
    }

    /**
     * The borrower a previous attempt at THIS submission already created.
     *
     * Returns a row only when every one of these holds:
     *  - the caller is anonymous — `registration_uuid` belongs to the public
     *    form, and an operator create must never be short-circuited by one;
     *  - the key is a present, non-empty string;
     *  - the row is still `pending` — never an approved, rejected, inactive or
     *    blacklisted member;
     *  - it was created inside the submission-token window;
     *  - the submission describes the SAME PERSON the key was issued for.
     *
     * That window is a security boundary, not an optimisation.
     * BorrowerController::store() re-issues a submission token for whatever
     * this returns, and a submission token grants write access to that
     * borrower's photo and valid-ID uploads. So a leaked key has to buy exactly
     * what a leaked token buys — fifteen minutes against a record nobody has
     * reviewed yet — and never standing access to an approved member's KYC
     * files. Hence the TTL is read from BorrowerSubmissionTokenService rather
     * than restated: the two must not be able to drift apart.
     */
    public function existingRegistration(): ?Borrower
    {
        if (! $this->existingRegistrationResolved) {
            $this->existingRegistration = $this->findExistingRegistration();
            $this->existingRegistrationResolved = true;
        }

        return $this->existingRegistration;
    }

    /**
     * Runs the lookup again after the unique index rejected our insert.
     *
     * Two retries of the same submission can both miss existingRegistration()
     * and race to the insert; the loser has to be told which id won. It
     * deliberately re-runs the SAME narrowed lookup instead of a bare
     * `where('registration_uuid', …)`: a plain re-read would hand back whatever
     * row holds the key — including an approved member — and store() would then
     * mint an upload token for them. There is one definition of a reusable
     * registration and this path must not get a wider one.
     */
    public function refreshExistingRegistration(): ?Borrower
    {
        $this->existingRegistration = $this->findExistingRegistration();
        $this->existingRegistrationResolved = true;

        return $this->existingRegistration;
    }

    /**
     * For the online application hand-off (LoanOrigination\HandOff\
     * ApplicantMember), which builds this request itself: its member is a
     * pending registration whose ID is filed from the application's own
     * documents in the hand-off's next step.
     */
    public function withoutValidIds(): static
    {
        $this->validIdsAccepted = false;

        return $this;
    }

    /**
     * Staff Add Member sends valid IDs (type, number and picture each) with
     * the create, stored with the member: at least one, unless the site has
     * IDs optional (ValidIdService::optionalForNewMembers(), LLMP-5). A public
     * registration (anonymous) uploads its IDs with its submission token
     * instead, and approving it checks them; edits, Data Import and the
     * hand-off take none here.
     */
    public function takesValidIds(): bool
    {
        return $this->validIdsAccepted && $this->user() !== null;
    }

    /**
     * The validated IDs a staff create carries, files included.
     *
     * @return list<array<string, mixed>>
     */
    public function validIds(): array
    {
        return $this->takesValidIds() ? array_values($this->validated(ValidIdService::NEW_MEMBER_FIELD) ?? []) : [];
    }

    public function rules(): array
    {
        $firstNameRules = ['required', 'string', 'max:255'];

        // Staff may skip the duplicate check with "Create Anyway" (forced()).
        // A public registration is never refused as a duplicate (finish run
        // round 2, decision 3): BorrowerRegistration checks it under the lock
        // and saves it linked to the record it may duplicate, so the answer
        // is the same whether or not the person is on file.
        if ($this->user() !== null && ! $this->forced()) {
            $firstNameRules[] = new NoDuplicateBorrower(revealDetails: true, viewer: $this->user());
        }

        // Anonymous public-registration applicants may omit branch_id — the
        // public branch list can be empty or skipped, and an admin assigns the
        // branch during review. Authenticated operators must still pick one.
        //
        // An operator may only place a member in one of their own branches
        // (BranchAccess; any branch with `branches:view_all`).
        $branchRules = $this->user()
            ? ['bail', 'required', app(BranchAccess::class)->constrainBranchExists(Rule::exists('branches', 'id'), $this->user()), BranchTakesNew::activeOnly(BranchWriteGuard::MEMBERS, $this->user())]
            : ['bail', 'nullable', 'exists:branches,id', BranchTakesNew::forPublicRegistration()];

        // A staff create refuses a taken email. A public registration's isn't
        // (finish run round 2, decision 3), so a retry whose first response was
        // lost is never refused on the email its first attempt saved either.
        $rules = array_merge(
            $this->requireMemberFields($this->sharedBorrowerRules(uniqueEmail: $this->user() !== null), creating: true),
            [
                'first_name' => $firstNameRules,
                'last_name' => ['required', 'string', 'max:255'],
                'branch_id' => $branchRules,

                // Client-generated idempotency key. Optional: every caller that
                // predates it, and every operator create, sends nothing and is
                // unaffected.
                //
                // Pinned to version 4. A bare `uuid` accepts every version plus
                // the nil UUID `00000000-...`, and a nil or v1 key is either a
                // constant every caller would collide on or one carrying a MAC
                // address and a timestamp. The key's whole value is that it is
                // unguessable, so only the random version is acceptable — which
                // is also exactly what the browser's crypto.randomUUID() emits.
                'registration_uuid' => ['nullable', 'uuid:4'],
            ],
        );

        // Anonymous callers must submit `pending` — they cannot create active
        // or otherwise-operational borrowers.
        if (! $this->user()) {
            $rules['status'] = ['required', Rule::in(['pending'])];
        }

        if ($this->takesValidIds()) {
            $rules = array_merge($rules, ValidIdService::newMemberRules());
        }

        return $rules;
    }

    /**
     * A staff create may not list one ID twice (ValidIdService::repeatedRows()):
     * refused on the repeated row's number.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        if (! $this->takesValidIds()) {
            return [];
        }

        return [
            function (Validator $validator): void {
                foreach (ValidIdService::repeatedRows($this->input(ValidIdService::NEW_MEMBER_FIELD)) as $row) {
                    $validator->errors()->add(ValidIdService::NEW_MEMBER_FIELD.".{$row}.id_number", ValidIdService::NEW_MEMBER_REPEATED);
                }
            },
        ];
    }

    public function messages(): array
    {
        return array_merge($this->borrowerMessages(), ValidIdService::newMemberMessages());
    }

    /**
     * Whether this create skips the duplicate-member check: `force`, the
     * frontend's "Create Anyway" after staff have seen the match, sent by a
     * signed-in user holding `borrowers:create`. An anonymous caller's `force`
     * is ignored, so a public registration is always checked under the lock
     * and linked to its possible duplicate
     * (BorrowerRegistration::checkDuplicateUnderLock()).
     */
    public function forced(): bool
    {
        return $this->boolean('force') && $this->user()?->can('borrowers:create') === true;
    }

    private function findExistingRegistration(): ?Borrower
    {
        $uuid = $this->input('registration_uuid');

        // is_string() before the query: `registration_uuid` is read as raw
        // input here, so an array or an int would otherwise reach the query
        // builder.
        if ($this->user() || ! is_string($uuid) || $uuid === '') {
            return null;
        }

        $candidate = Borrower::query()
            ->where('registration_uuid', $uuid)
            ->where('status', 'pending')
            ->where('created_at', '>=', now()->subMinutes(BorrowerSubmissionTokenService::TTL_MINUTES))
            ->first();

        return $candidate && $this->describesSamePersonAs($candidate) ? $candidate : null;
    }

    /**
     * Does this submission describe the person the key was issued for?
     *
     * The key on its own is a bearer credential, and honouring it mints a
     * submission token — write access to that borrower's photo and valid-ID
     * uploads. Binding it to the identity means a guessed or leaked key is
     * worthless without the applicant's name and date of birth as well, so it
     * stops being something anybody can simply present.
     *
     * A mismatch returns false rather than failing validation, deliberately: a
     * dedicated "that key is not yours" error would confirm to an anonymous
     * caller that the key exists. Falling through means the request is handled
     * exactly as if the key had never been seen before.
     *
     * First name, last name and birthdate only. Middle name is optional on the
     * public form and frequently re-typed differently between attempts, so
     * including it would reject the genuine retries this whole mechanism exists
     * to rescue.
     */
    private function describesSamePersonAs(Borrower $borrower): bool
    {
        return $this->normalizedName($this->input('first_name')) === $this->normalizedName($borrower->first_name)
            && $this->normalizedName($this->input('last_name')) === $this->normalizedName($borrower->last_name)
            && $this->normalizedDate($this->input('birthdate')) === $borrower->birthdate?->toDateString();
    }

    /**
     * Case, padding and inner-whitespace insensitive, mirroring the comparison
     * BorrowerDuplicateDetector already makes on these same fields. A retry is
     * a human re-typing a form, so " juan " and "Juan" are the same applicant.
     *
     * Non-strings normalise to '' — a name that matches no stored borrower, so
     * a malformed payload fails the binding closed.
     */
    private function normalizedName(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        return (string) preg_replace('/\s+/u', ' ', trim(mb_strtolower($value)));
    }

    /**
     * The submitted birthdate as `Y-m-d`, or null when absent or unparseable.
     *
     * It reads raw input, not the validated data, so it has to survive
     * arbitrary input. Anything it cannot read becomes null, which matches only
     * a borrower whose birthdate is also null — and that request fails the
     * `date` rule on its own merits anyway.
     */
    private function normalizedDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
