<?php

namespace Webkul\MasterDataManagement\Services;

use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use Webkul\Core\Filesystem\FileStorer;
use Webkul\Core\Rules\FileOrImageValidValue;
use Webkul\MasterDataManagement\Enums\ChangeRequestStatus;
use Webkul\MasterDataManagement\Models\ChangeRequest;
use Webkul\MasterDataManagement\Models\EntityType;
use Webkul\MasterDataManagement\Models\Field;
use Webkul\MasterDataManagement\Models\Record;
use Webkul\MasterDataManagement\Repositories\FieldRepository;

/**
 * The files behind the `file` and `image` values of records, kept on `masterdata.files.disk`.
 */
class RecordFiles
{
    public const string DIRECTORY = 'masterdata/records';

    public const array TYPES = ['file', 'image'];

    /**
     * The folder of uploads whose record does not exist yet.
     */
    protected const string HOLDING_FOLDER = '_new';

    /**
     * The paths the current write may set although the record does not hold them yet.
     *
     * @var list<string>
     */
    protected array $trusted = [];

    public function __construct(
        protected FieldRepository $fieldRepository,
        protected FileStorer $fileStorer,
    ) {}

    /**
     * Run the write with the uploads of the posted values stored and replaced by their paths; the uploads are
     * discarded when the write fails.
     *
     * The admin form only ever uploads or clears a file, so a posted string is dropped and the stored value stays.
     *
     * @param  array<string, mixed>  $input
     * @param  callable(array<string, mixed>): mixed  $write
     *
     * @throws ValidationException
     */
    public function receive(EntityType $type, array $input, callable $write, ?string $recordCode = null): mixed
    {
        if (! is_array($input['values'] ?? null)) {
            return $write($input);
        }

        $uploads = [];

        foreach ($this->fieldRepository->activeFor($type->id)->whereIn('type', self::TYPES) as $field) {
            foreach ($this->sections($field, $input['values']) as $section) {
                $value = data_get($input['values'], $section.'.'.$field->code);

                if (is_array($value) && ($value[0] ?? null) instanceof UploadedFile) {
                    $value = $value[0];
                }

                if ($value instanceof UploadedFile) {
                    $this->validate($field, $section, $value);

                    $uploads[] = [$field, $section, $value];
                } elseif ($value !== null && $value !== '') {
                    Arr::forget($input['values'], $section.'.'.$field->code);
                }
            }
        }

        $stored = [];

        try {
            foreach ($uploads as [$field, $section, $upload]) {
                $stored[] = $path = $this->store($type, $recordCode, $field, $section, $upload);

                data_set($input['values'], $section.'.'.$field->code, $path);
            }

            return $this->trusting($stored, fn () => $write($input));
        } catch (Throwable $exception) {
            $this->delete($stored);

            throw $exception;
        }
    }

    /**
     * Run the write with the paths accepted as file values: uploads just stored, or those of an approved change.
     *
     * @param  list<string>  $paths
     */
    public function trusting(array $paths, Closure $write): mixed
    {
        $before = $this->trusted;

        $this->trusted = [...$before, ...$paths];

        try {
            return $write();
        } finally {
            $this->trusted = $before;
        }
    }

    /**
     * Refuse a record file path the record does not hold, so no record can read, move or erase another's file.
     * Strings outside the record files folder are left alone.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException
     */
    public function ensureAllowed(EntityType $type, array $values, ?Record $record): void
    {
        $allowed = null;

        $errors = [];

        foreach ($this->fieldRepository->activeFor($type->id)->whereIn('type', self::TYPES) as $field) {
            foreach ($this->sections($field, $values) as $section) {
                $path = data_get($values, $section.'.'.$field->code);

                if (! $this->owns($path)) {
                    continue;
                }

                $allowed ??= array_flip([...$this->trusted, ...$this->fieldPaths($type, $record?->values ?? [])]);

                if (! isset($allowed[$path])) {
                    $errors['values.'.$section.'.'.$field->code] = trans('validation.exists', ['attribute' => $field->label ?: $field->code]);
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The record file paths the `file` and `image` fields of the type hold in the values, archived fields included;
     * a path in any other value is only text and gives no claim to the file.
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    public function fieldPaths(EntityType $type, array $values): array
    {
        $paths = [];

        foreach ($this->fieldRepository->allFor($type->id)->whereIn('type', self::TYPES) as $field) {
            foreach ($this->sections($field, $values) as $section) {
                $path = data_get($values, $section.'.'.$field->code);

                if ($this->owns($path)) {
                    $paths[] = $path;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * The paths that lie in the folders of the given records; a null code stands for the not yet created ones.
     *
     * @param  list<string|null>  $recordCodes
     * @param  list<string>  $paths
     * @return list<string>
     */
    public function inFoldersOf(EntityType $type, array $recordCodes, array $paths): array
    {
        $folders = array_map(fn (?string $code): string => $this->folder($type, $code).'/', $recordCodes);

        return array_values(array_filter($paths, fn (string $path): bool => Str::startsWith($path, $folders)));
    }

    /**
     * Copy the held uploads a new record's values point at into the record's folder, and return the values with the
     * new paths. The held copy is removed only once the record is committed, so a rolled back write loses nothing.
     *
     * @param  array<string, mixed>  $values
     * @return array{0: array<string, mixed>, 1: list<string>} The values and the copies made.
     */
    public function claim(EntityType $type, string $recordCode, array $values): array
    {
        $holding = $this->folder($type, null).'/';

        $copies = $held = [];

        foreach ($this->fieldRepository->activeFor($type->id)->whereIn('type', self::TYPES) as $field) {
            foreach ($this->sections($field, $values) as $section) {
                $path = data_get($values, $section.'.'.$field->code);

                if (! $this->owns($path) || ! str_starts_with($path, $holding) || ! $this->disk()->exists($path)) {
                    continue;
                }

                $target = $this->folder($type, $recordCode).'/'.substr($path, strlen($holding));

                if ($this->disk()->copy($path, $target)) {
                    $held[] = $path;

                    $copies[] = $target;

                    data_set($values, $section.'.'.$field->code, $target);
                }
            }
        }

        if ($held !== []) {
            DB::afterCommit(fn () => $this->delete($held));
        }

        return [$values, $copies];
    }

    /**
     * The path of the stored file an active file field of the record holds, or null when there is none to send.
     */
    public function path(Record $record, string $fieldCode, ?string $locale = null): ?string
    {
        $path = $this->valueOf($record->entity_type_id, $record->values ?? [], $fieldCode, $locale);

        return $this->owns($path) && $this->disk()->exists($path) ? $path : null;
    }

    /**
     * The stored file a side (`before` or `after`) of a change request names, or null when there is none to send. An
     * approved create is followed to the record folder its held upload moved to.
     */
    public function requestPath(ChangeRequest $changeRequest, ?Record $record, string $side, string $fieldCode, ?string $locale = null): ?string
    {
        $path = $this->valueOf($changeRequest->entity_type_id, $changeRequest->{$side}['values'] ?? [], $fieldCode, $locale);

        if (! $this->owns($path)) {
            return null;
        }

        if ($this->disk()->exists($path)) {
            return $path;
        }

        $holding = $this->folder($changeRequest->entityType, null).'/';

        if ($changeRequest->status !== ChangeRequestStatus::Approved || ! $record instanceof Record || ! str_starts_with($path, $holding)) {
            return null;
        }

        $claimed = $this->folder($changeRequest->entityType, $record->code).'/'.substr($path, strlen($holding));

        return $this->disk()->exists($claimed) ? $claimed : null;
    }

    /**
     * Send a stored file: what a browser previews inline, anything else as a download.
     */
    public function send(string $path): StreamedResponse
    {
        $headers = ['X-Content-Type-Options' => 'nosniff'];

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if ($extension === 'svg') {
            $headers['Content-Security-Policy'] = 'sandbox';
        }

        return in_array($extension, [...FileOrImageValidValue::IMAGE_ALLOWED_EXTENSIONS, 'pdf', 'svg'], true)
            ? $this->disk()->response($path, basename($path), $headers)
            : $this->disk()->download($path, basename($path), $headers);
    }

    /**
     * The download link of a record's stored file, or null when it holds none in the record files folder.
     */
    public function url(Record $record, string $fieldCode, mixed $path, ?string $locale = null): ?string
    {
        return $this->owns($path)
            ? route('admin.masterdata.records.file', array_filter(['uuid' => $record->uuid, 'fieldCode' => $fieldCode, 'locale' => $locale]))
            : null;
    }

    /**
     * Whether the path points into the record files folder.
     */
    public function owns(mixed $path): bool
    {
        return is_string($path)
            && str_starts_with($path, self::DIRECTORY.'/')
            && ! str_contains($path, '..')
            && ! str_contains($path, '\\');
    }

    public function disk(): Filesystem
    {
        return Storage::disk(config('masterdata.files.disk'));
    }

    /**
     * Every record file path found anywhere in the data.
     *
     * @return list<string>
     */
    public function pathsIn(mixed $data): array
    {
        if (is_string($data)) {
            $decoded = json_decode($data, true);

            if (is_array($decoded)) {
                return $this->pathsIn($decoded);
            }

            return $this->owns($data) ? [$data] : [];
        }

        if (! is_array($data)) {
            return [];
        }

        return array_values(array_unique(array_merge([], ...array_map($this->pathsIn(...), array_values($data)))));
    }

    /**
     * @param  list<string>  $paths
     */
    public function delete(array $paths): void
    {
        if ($paths !== []) {
            $this->disk()->delete($paths);
        }
    }

    /**
     * The extensions an upload of the field may have.
     *
     * @return list<string>
     */
    public function extensions(Field $field): array
    {
        return $field->type === 'image' ? FileOrImageValidValue::IMAGE_ALLOWED_EXTENSIONS : FileOrImageValidValue::FILE_ALLOWED_EXTENSION;
    }

    /**
     * The folder of a record's files. A code that is not safe as a folder name is slugged, with a hash of the code
     * so two codes never share a folder.
     */
    protected function folder(EntityType $type, ?string $recordCode): string
    {
        $name = match (true) {
            $recordCode === null                                                                               => self::HOLDING_FOLDER,
            $recordCode !== self::HOLDING_FOLDER && preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $recordCode) === 1 => $recordCode,
            default                                                                                            => Str::limit(Str::slug($recordCode), 60, '').'-'.substr(hash('sha256', $recordCode), 0, 12),
        };

        return self::DIRECTORY.'/'.$type->code.'/'.$name;
    }

    /**
     * What an active file field of the entity type holds in the values.
     *
     * @param  array<string, mixed>  $values
     */
    protected function valueOf(int $entityTypeId, array $values, string $fieldCode, ?string $locale): mixed
    {
        $field = $this->fieldRepository->activeFor($entityTypeId)->whereIn('type', self::TYPES)->firstWhere('code', $fieldCode);

        if (! $field instanceof Field) {
            return null;
        }

        return $field->value_per_locale
            ? ($values['locale_specific'][$locale][$field->code] ?? null)
            : ($values['common'][$field->code] ?? null);
    }

    /**
     * The sections of the posted values that may hold the field, in dot notation.
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    protected function sections(Field $field, array $values): array
    {
        $sections = $field->value_per_locale
            ? array_map(fn (int|string $locale): string => 'locale_specific.'.$locale, array_keys((array) ($values['locale_specific'] ?? [])))
            : ['common'];

        return array_values(array_filter($sections, function (string $section) use ($field, $values): bool {
            $held = data_get($values, $section);

            return is_array($held) && array_key_exists($field->code, $held);
        }));
    }

    /**
     * @throws ValidationException
     */
    protected function validate(Field $field, string $section, UploadedFile $upload): void
    {
        $key = 'values.'.$section.'.'.$field->code;

        $label = $field->label ?: $field->code;

        if (! $upload->isValid()) {
            throw ValidationException::withMessages([$key => trans('validation.uploaded', ['attribute' => $label])]);
        }

        $validator = Validator::make(
            ['upload' => $upload],
            ['upload' => [new FileOrImageValidValue(isImage: $field->type === 'image', maxKilobytes: (int) config('masterdata.files.max_kb'))]],
            [],
            ['upload' => $label],
        );

        if ($validator->fails()) {
            throw ValidationException::withMessages([$key => $validator->errors()->get('upload')]);
        }
    }

    /**
     * @throws ValidationException
     */
    protected function store(EntityType $type, ?string $recordCode, Field $field, string $section, UploadedFile $upload): string
    {
        $path = $this->fileStorer->store($this->folder($type, $recordCode).'/'.$field->code, $upload, [
            FileStorer::HASHED_FOLDER_NAME_KEY => true,
            'disk'                             => config('masterdata.files.disk'),
        ]);

        if (! is_string($path)) {
            throw ValidationException::withMessages([
                'values.'.$section.'.'.$field->code => trans('validation.uploaded', ['attribute' => $field->label ?: $field->code]),
            ]);
        }

        return $path;
    }
}
