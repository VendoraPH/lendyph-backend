<?php

namespace App\Services;

use App\Models\Borrower;
use App\Models\CoMaker;
use App\Models\Document;
use App\Rules\UniqueWalkInIdNumber;
use App\Services\Modules\FeatureSwitches;
use App\Services\Portal\Read\MemberWords;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Valid IDs, for everyone who holds one: borrowers and co-makers.
 *
 * A valid ID has no table of its own. It is a Document on the owner's
 * `documents()` morph with `type = valid_id`, the kind of ID in `label` (or
 * `others` plus `custom_type_name`), the number in `id_number`, and one row per
 * side — `front` and `back` for the paired upload, no side for the legacy
 * single file. The file is on the PRIVATE disk and is only reachable through
 * the expiring signed link Document::url mints; see FileController.
 *
 * Borrowers had this first. Co-makers were given the same model rather than
 * columns of their own, so there is one implementation and it is this one:
 * each controller action decides who may call it — a borrower upload may also
 * arrive on a public-registration submission token, a co-maker upload never
 * can — and then delegates here, through RespondsWithValidIds. What the two URL
 * families accept and answer is therefore the same by construction, which the
 * frontend relies on: it drives co-maker IDs with its borrower client code,
 * changing only the URL.
 *
 * Only two things here branch on the kind of owner: directoryFor(), and the ID
 * number, which a member's valid ID needs (audit finding 15) and a co-maker's
 * may leave out, as the co-maker forms do.
 */
class ValidIdService
{
    /**
     * The `documents.type` every valid ID is stored under.
     */
    public const DOCUMENT_TYPE = 'valid_id';

    /**
     * The private-disk directory an owner's valid-ID files are written to.
     *
     * One directory per owner, so deleting the owner can remove it whole — see
     * BorrowerPurgeService and CoMakerController::destroy(). The `borrower`
     * segment is part of every stored borrower path on every deployment, so it
     * can never be renamed.
     */
    public static function directoryFor(Borrower|CoMaker $owner): string
    {
        $segment = match (true) {
            $owner instanceof Borrower => 'borrower',
            $owner instanceof CoMaker => 'co_maker',
        };

        return "documents/valid_id/{$segment}/{$owner->getKey()}";
    }

    /**
     * The file name endings a valid ID upload takes.
     */
    private const EXTENSIONS = 'extensions:jpg,jpeg,jpe,jfif,png,pdf';

    /**
     * Every refusal of a valid ID upload in words, so no Laravel default
     * ("The front file field must…") reaches the screen.
     */
    public const MESSAGES = [
        'type.required' => 'Choose the ID type.',
        'type.string' => 'The ID type must be text.',
        'type.max' => 'The ID type can be at most 100 characters.',
        'custom_type_name.string' => 'The ID type\'s name must be text.',
        'custom_type_name.max' => 'The ID type\'s name can be at most 100 characters.',
        'custom_type_name.required_if' => 'Enter the ID type\'s name.',
        'id_number.required' => 'Enter the ID number.',
        'id_number.string' => 'The ID number must be text.',
        'id_number.max' => 'The ID number can be at most 100 characters.',
        'file.required_without' => 'Choose a picture of the ID.',
        'file.file' => 'The ID didn\'t upload. Try again with a file of at most 10 MB.',
        'file.uploaded' => 'The ID didn\'t upload. Try again with a file of at most 10 MB.',
        'file.max' => 'The ID can be at most 10 MB.',
        'file.mimes' => 'The ID must be a picture (JPG or PNG) or a PDF.',
        'file.extensions' => 'The ID\'s file name must end in .jpg, .jpeg, .jpe, .jfif, .png or .pdf.',
        'front_file.required_without' => 'Choose a picture of the ID\'s front.',
        'front_file.file' => 'The ID\'s front didn\'t upload. Try again with a file of at most 10 MB.',
        'front_file.uploaded' => 'The ID\'s front didn\'t upload. Try again with a file of at most 10 MB.',
        'front_file.max' => 'The ID\'s front can be at most 10 MB.',
        'front_file.mimes' => 'The ID\'s front must be a picture (JPG or PNG) or a PDF.',
        'front_file.extensions' => 'The file name of the ID\'s front must end in .jpg, .jpeg, .jpe, .jfif, .png or .pdf.',
        'back_file.file' => 'The ID\'s back didn\'t upload. Try again with a file of at most 10 MB.',
        'back_file.uploaded' => 'The ID\'s back didn\'t upload. Try again with a file of at most 10 MB.',
        'back_file.max' => 'The ID\'s back can be at most 10 MB.',
        'back_file.mimes' => 'The ID\'s back must be a picture (JPG or PNG) or a PDF.',
        'back_file.extensions' => 'The file name of the ID\'s back must end in .jpg, .jpeg, .jpe, .jfif, .png or .pdf.',
    ];

    /**
     * Staff Add Member (POST /borrowers, signed in) carries the new member's
     * valid IDs in the same multipart request, as `valid_ids[n][...]`
     * (ClickUp 14zfbg0fyd8). At least one is required unless the site has IDs
     * optional (optionalForNewMembers()).
     */
    public const NEW_MEMBER_FIELD = 'valid_ids';

    /** The site's switch (Vendora CRM, feature.member_valid_id_optional), off by default. */
    public const OPTIONAL_FEATURE = 'member_valid_id_optional';

    public const NEW_MEMBER_REQUIRED = 'Add at least one valid ID: its type, its number and a picture of it.';

    public const APPROVAL_REQUIRED = 'At least one valid ID must be uploaded before this registration can be approved.';

    /**
     * At most this many IDs ride along with the create; more are added from
     * the member's page afterwards, through POST /borrowers/{id}/valid-ids.
     */
    public const NEW_MEMBER_MAX_IDS = 5;

    public const NEW_MEMBER_MALFORMED = 'Each valid ID needs its type, its number and a picture of it.';

    /**
     * nginx, PHP's post_max_size and the frontend's proxy each stop a request
     * at 25 MB, so the create's ID pictures together stay under 20 MB and
     * leave room for the member's fields. Each file keeps its own 10 MB limit.
     */
    public const NEW_MEMBER_MAX_TOTAL_BYTES = 20 * 1024 * 1024;

    public const NEW_MEMBER_TOO_LARGE = 'The ID pictures add up to more than 20 MB. Use smaller pictures, or add more IDs from the member\'s page once they\'re saved.';

    public const NEW_MEMBER_REPEATED = 'This ID is already listed above.';

    public const SOURCE_STAFF_CREATE = 'staff_create';

    public const SOURCE_ADDED_LATER = 'added_later';

    public const SOURCE_PUBLIC_REGISTRATION = 'public_registration';

    /**
     * A file the disk didn't write (the private disk answers false rather than
     * throwing): nothing of the save is kept.
     */
    public const STORAGE_FAILED = 'We couldn\'t save the ID pictures, so nothing was saved. Please try again.';

    /**
     * Whether a member may be registered with no valid ID: Staff Add Member,
     * the public sign-up and approving a registration (LLMP-5, Arvin
     * 2026-12-15, "Yes, MCC only"). Off, a valid ID is required, as before.
     */
    public static function optionalForNewMembers(): bool
    {
        return app(FeatureSwitches::class)->enabled(self::OPTIONAL_FEATURE);
    }

    /**
     * The rules for the IDs a staff create carries: at least one unless the
     * site has IDs optional, each one sent with its type, its number and a
     * picture of its front (the back is optional), held to the same file
     * checks as the upload endpoint (rules()).
     *
     * @return array<string, list<string>>
     */
    public static function newMemberRules(): array
    {
        $prefix = self::NEW_MEMBER_FIELD.'.*.';
        $file = ['file', 'max:10240', 'mimes:jpg,jpeg,png,pdf', self::EXTENSIONS];
        $count = self::optionalForNewMembers()
            ? ['bail', 'nullable', 'array', 'list']
            : ['bail', 'required', 'array', 'list', 'min:1'];

        return [
            self::NEW_MEMBER_FIELD => [
                ...$count, 'max:'.self::NEW_MEMBER_MAX_IDS,
                static function (string $attribute, mixed $ids, Closure $fail): void {
                    if (self::totalFileBytes($ids) > self::NEW_MEMBER_MAX_TOTAL_BYTES) {
                        $fail(self::NEW_MEMBER_TOO_LARGE);
                    }
                },
            ],
            self::NEW_MEMBER_FIELD.'.*' => ['array'],
            $prefix.'type' => ['required', 'string', 'max:100'],
            $prefix.'custom_type_name' => ['nullable', 'string', 'max:100', 'required_if:'.$prefix.'type,others'],
            $prefix.'id_number' => ['required', 'string', 'max:100'],
            $prefix.'front_file' => ['bail', 'required', ...$file],
            $prefix.'back_file' => ['bail', 'nullable', ...$file],
        ];
    }

    /**
     * The bytes of every ID picture a create carries, front and back.
     */
    private static function totalFileBytes(mixed $ids): int
    {
        $total = 0;
        foreach (is_array($ids) ? $ids : [] as $id) {
            foreach (['front_file', 'back_file'] as $side) {
                $file = is_array($id) ? ($id[$side] ?? null) : null;
                // An upload PHP refused (over its size limit, or a full temp
                // disk) has no file to measure: the per-file rule reports it.
                if ($file instanceof UploadedFile && $file->isValid()) {
                    $total += (int) $file->getSize();
                }
            }
        }

        return $total;
    }

    /**
     * The rows of a create's IDs that repeat an ID listed above them: the same
     * type and number, the number compared as walk-in IDs are (spaces, dashes
     * and case ignored). Listing one ID twice would store two pairs of pictures
     * that grouped() shows as one, hiding the second.
     *
     * @return list<int>
     */
    public static function repeatedRows(mixed $ids): array
    {
        $seen = [];
        $repeated = [];
        foreach (is_array($ids) ? array_values($ids) : [] as $row => $id) {
            $type = is_array($id) && is_string($id['type'] ?? null) ? mb_strtolower(trim($id['type'])) : '';
            $number = is_array($id) && is_string($id['id_number'] ?? null)
                ? UniqueWalkInIdNumber::normalise($id['id_number'])
                : '';
            if ($type === '' || $number === '') {
                continue;
            }
            $key = $type.'|'.$number;
            if (isset($seen[$key])) {
                $repeated[] = $row;
            }
            $seen[$key] = true;
        }

        return $repeated;
    }

    /**
     * newMemberRules()' refusals in words: the upload's own sentences, keyed
     * under `valid_ids.*.`, so the form marks the row's field.
     *
     * @return array<string, string>
     */
    public static function newMemberMessages(): array
    {
        $messages = [
            self::NEW_MEMBER_FIELD.'.required' => self::NEW_MEMBER_REQUIRED,
            self::NEW_MEMBER_FIELD.'.min' => self::NEW_MEMBER_REQUIRED,
            self::NEW_MEMBER_FIELD.'.array' => self::NEW_MEMBER_MALFORMED,
            self::NEW_MEMBER_FIELD.'.list' => self::NEW_MEMBER_MALFORMED,
            self::NEW_MEMBER_FIELD.'.max' => 'Add at most '.self::NEW_MEMBER_MAX_IDS.' valid IDs here. Add more from the member\'s page once they\'re saved.',
            self::NEW_MEMBER_FIELD.'.*.array' => self::NEW_MEMBER_MALFORMED,
            self::NEW_MEMBER_FIELD.'.*.front_file.required' => 'Choose a picture of the ID\'s front.',
        ];

        foreach (self::MESSAGES as $key => $message) {
            if (str_starts_with($key, 'file.')) {
                continue;
            }
            $messages[self::NEW_MEMBER_FIELD.'.*.'.$key] = $message;
        }

        return $messages;
    }

    /**
     * The valid ID upload's rules: a member's ID needs its number, a
     * co-maker's may leave it out. Each file stops at its first refusal
     * (`bail`), so it answers one sentence.
     *
     * `mimes` reads the bytes and `extensions` the file's own name, as the
     * document upload does, so a PDF named id.bat is refused. `jpe` and
     * `jfif` are JPEG names Windows often saves; the stored file takes the
     * extension its bytes read as.
     *
     * @return array<string, list<string>>
     */
    public static function rules(bool $forMember): array
    {
        return [
            'type' => ['required', 'string', 'max:100'],
            'custom_type_name' => ['nullable', 'string', 'max:100', 'required_if:type,others'],
            'id_number' => [$forMember ? 'required' : 'nullable', 'string', 'max:100'],
            'file' => ['bail', 'required_without:front_file', 'file', 'max:10240', 'mimes:jpg,jpeg,png,pdf', self::EXTENSIONS],
            'front_file' => ['bail', 'required_without:file', 'file', 'max:10240', 'mimes:jpg,jpeg,png,pdf', self::EXTENSIONS],
            'back_file' => ['bail', 'nullable', 'file', 'max:10240', 'mimes:jpg,jpeg,png,pdf', self::EXTENSIONS],
        ];
    }

    /**
     * Validate a valid-ID upload and store it against $owner.
     *
     * Two request shapes, mutually exclusive: the legacy single `file`, stored
     * as one document with no side, or `front_file` with an optional
     * `back_file`, stored as one document per side. The rows are written in one
     * transaction, and if it fails the files already written are deleted again
     * — the filesystem has no rollback of its own.
     *
     * @return array{legacy: bool, documents: list<Document>}
     *
     * @throws ValidationException
     */
    public function store(Request $request, Borrower|CoMaker $owner): array
    {
        // Mutual exclusion: legacy single-file shape vs new front/back shape
        if ($request->hasFile('file') && $request->hasFile('front_file')) {
            throw ValidationException::withMessages([
                'file' => 'Send one picture of the ID, or its front and back, not both.',
            ]);
        }

        $request->validate(self::rules($owner instanceof Borrower), self::MESSAGES);

        $type = $request->input('type');
        $customTypeName = $request->input('custom_type_name');
        $idNumber = $request->input('id_number');
        $isLegacy = $request->hasFile('file');
        $directory = self::directoryFor($owner);
        // Upload routes take a staff sign-in or a public registration's
        // submission token (AllowAuthOrSubmissionToken); only staff have a user.
        $source = $request->user() === null ? self::SOURCE_PUBLIC_REGISTRATION : self::SOURCE_ADDED_LATER;
        $storedPaths = [];
        $documents = [];

        try {
            DB::transaction(function () use ($owner, $request, $directory, $type, $customTypeName, $idNumber, $isLegacy, $source, &$storedPaths, &$documents) {
                if ($isLegacy) {
                    $documents[] = $this->storeFile($owner, $directory, $request->file('file'), $type, $customTypeName, $idNumber, null, $storedPaths, $source);
                } else {
                    $documents[] = $this->storeFile($owner, $directory, $request->file('front_file'), $type, $customTypeName, $idNumber, 'front', $storedPaths, $source);
                    if ($request->hasFile('back_file')) {
                        $documents[] = $this->storeFile($owner, $directory, $request->file('back_file'), $type, $customTypeName, $idNumber, 'back', $storedPaths, $source);
                    }
                }
            });
        } catch (\Throwable $e) {
            // Roll back any files written to disk before the DB failure
            foreach ($storedPaths as $path) {
                Storage::disk('private')->delete($path);
            }
            throw $e;
        }

        return ['legacy' => $isLegacy, 'documents' => $documents];
    }

    /**
     * Store a new member's valid IDs (validated by newMemberRules()) inside
     * the create's own transaction, with one `uploaded` audit row per ID that
     * names the member in words and the ID by its type, never its file name.
     *
     * The filesystem has no rollback, so every path written is appended to
     * $storedPaths as it's written: the caller deletes them if the create
     * fails, here or after this returns.
     *
     * @param  list<array<string, mixed>>  $ids
     * @param  list<string>  $storedPaths
     * @return list<Document>
     */
    public function storeForNewMember(Borrower $member, array $ids, array &$storedPaths): array
    {
        $directory = self::directoryFor($member);
        $documents = [];

        foreach ($ids as $id) {
            $type = (string) $id['type'];
            $customTypeName = $type === 'others' ? ($id['custom_type_name'] ?? null) : null;
            $idNumber = (string) $id['id_number'];

            $documents[] = $this->storeFile($member, $directory, $id['front_file'], $type, $customTypeName, $idNumber, 'front', $storedPaths, self::SOURCE_STAFF_CREATE);
            if (($id['back_file'] ?? null) instanceof UploadedFile) {
                $documents[] = $this->storeFile($member, $directory, $id['back_file'], $type, $customTypeName, $idNumber, 'back', $storedPaths, self::SOURCE_STAFF_CREATE);
            }

            AuditLogService::log(
                'uploaded',
                $member,
                description: 'Valid ID ('.self::typeInWords($type, $customTypeName).") uploaded for Member #{$member->id}",
            );
        }

        return $documents;
    }

    /**
     * An ID's type as the member forms name it ("Passport"), the name staff
     * typed for an "others" ID, or the stored key when it's none of those.
     */
    private static function typeInWords(string $type, ?string $customTypeName): string
    {
        if ($type === 'others') {
            $name = trim((string) $customTypeName);

            return $name !== '' ? $name : 'Other ID';
        }

        return MemberWords::ID_TYPE[$type] ?? $type;
    }

    /**
     * 503 in words: the disk didn't write an ID picture. Every caller stores
     * inside a transaction and deletes the files already written, so nothing
     * of the save is kept.
     */
    public static function storageFailed(): HttpResponseException
    {
        return new HttpResponseException(response()->json(['message' => self::STORAGE_FAILED], 503));
    }

    /**
     * The owner's valid IDs, one entry per ID rather than one per file.
     *
     * Documents sharing (label, id_number) are one ID, so a front and a back
     * pair up. An entry's `id` is its front document's id, which is the value
     * delete() takes.
     *
     * @return Collection<int, array{id: int, type: string|null, custom_type_name: string|null, id_number: string|null, front_url: string, back_url: string|null, created_at: Carbon|null}>
     */
    public function grouped(Borrower|CoMaker $owner): Collection
    {
        $documents = $owner->documents()
            ->where('type', self::DOCUMENT_TYPE)
            ->orderBy('id')
            ->get();

        $groups = $documents->groupBy(fn (Document $doc) => $doc->label.'|'.($doc->id_number ?? ''));

        return $groups->map(function ($group) {
            $front = $group->firstWhere('side', 'front')
                ?? $group->firstWhere('side', null)
                ?? $group->first();
            $back = $group->firstWhere('side', 'back');

            return [
                'id' => $front->id,
                'type' => $front->label,
                'custom_type_name' => $front->custom_type_name,
                'id_number' => $front->id_number,
                'front_url' => $front->url,
                'back_url' => $back?->url,
                'created_at' => $front->created_at,
            ];
        })->values();
    }

    /**
     * Delete one of the owner's valid IDs: the document named, and every
     * document sharing its (label, id_number) — i.e. its other side.
     *
     * Only ever the owner's own valid IDs. The lookup goes through the owner's
     * `documents()` morph, so it is scoped by the morph TYPE as well as the id
     * — borrower and co-maker ids are separate sequences and routinely collide
     * — and by `type = valid_id`. Anything else is a 404 indistinguishable
     * from an id that does not exist: another owner's ID, a co-maker's ID asked
     * for under its borrower's URL or the reverse, or an ordinary document of
     * the same owner.
     *
     * @throws ModelNotFoundException<Document>
     */
    public function delete(Borrower|CoMaker $owner, int $validIdId): void
    {
        $anchor = $owner->documents()
            ->where('type', self::DOCUMENT_TYPE)
            ->whereKey($validIdId)
            ->firstOrFail();

        $pair = $owner->documents()
            ->where('type', self::DOCUMENT_TYPE)
            ->where('label', $anchor->label)
            ->where(function ($q) use ($anchor) {
                if ($anchor->id_number === null) {
                    $q->whereNull('id_number');
                } else {
                    $q->where('id_number', $anchor->id_number);
                }
            })
            ->get();

        DB::transaction(function () use ($pair) {
            foreach ($pair as $doc) {
                Storage::disk('private')->delete($doc->file_path);
                $doc->delete();
            }
        });
    }

    /**
     * @param  list<string>  $storedPaths  every path written so far, removed again if the transaction fails
     */
    private function storeFile(Borrower|CoMaker $owner, string $directory, UploadedFile $file, string $type, ?string $customTypeName, ?string $idNumber, ?string $side, array &$storedPaths, string $source): Document
    {
        $path = $file->store($directory, 'private');

        // The private disk is set not to throw, so a full or unwritable disk
        // answers false. Saving the row anyway would keep an ID with no picture.
        if (! is_string($path) || $path === '') {
            // A full or unwritable disk is otherwise silent: the 503 isn't
            // reported. Ids only, never the file's name or path.
            Log::error('A valid ID picture was not saved: the private disk refused the write.', [
                'owner' => $owner instanceof Borrower ? 'member' : 'co_maker',
                'owner_id' => $owner->getKey(),
                'source' => $source,
            ]);

            throw self::storageFailed();
        }
        $storedPaths[] = $path;

        return $owner->documents()->create([
            'type' => self::DOCUMENT_TYPE,
            'label' => $type,
            'custom_type_name' => $customTypeName,
            'id_number' => $idNumber,
            'side' => $side,
            'file_path' => $path,
            'original_filename' => Document::cleanOriginalFilename($file->getClientOriginalName()),
            'mime_type' => $file->getMimeType(),
            'file_size' => $file->getSize(),
        ]);
    }
}
