<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserActivityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Central IT Admin audit logger recording all user actions and reversible state snapshots. */
class UserActivityLogger
{
    public const REQUEST_LOGGED_ATTRIBUTE = 'glps_activity_logged';

    /** @var array<string, bool> */
    private static array $tableExistsCache = [];

    public static function record(
        string $module,
        string $action,
        string $description,
        ?Model $subject = null,
        ?string $subjectLabel = null,
        ?array $beforeState = null,
        ?array $afterState = null,
        ?string $undoHandler = null,
        ?array $undoPayload = null,
        ?User $actor = null,
        ?Request $request = null,
        bool $markRequestLogged = true,
    ): ?UserActivityLog {
        try {
            $connection = DB::getDefaultConnection();
            $cacheKey = $connection.':'.(string) config("database.connections.{$connection}.database");
            if (! array_key_exists($cacheKey, self::$tableExistsCache)) {
                self::$tableExistsCache[$cacheKey] = Schema::hasTable('user_activity_logs');
            }
            if (! self::$tableExistsCache[$cacheKey]) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        $req = $request ?? (app()->bound('request') ? request() : null);
        $authUser = Auth::user();
        $user = $actor ?? $req?->user() ?? ($authUser instanceof User ? $authUser : null);

        if ($markRequestLogged && $req instanceof Request) {
            $req->attributes->set(self::REQUEST_LOGGED_ATTRIBUTE, true);
        }

        $sanitizedBefore = self::sanitize($beforeState);
        $sanitizedAfter = self::sanitize($afterState);

        return UserActivityLog::create([
            'user_id' => $user?->id,
            'user_name' => $user?->name ?: 'System',
            'user_role' => $user?->role,
            'module' => $module,
            'action' => $action,
            'description' => Str::limit(trim($description), 1000, '...'),
            'subject_type' => $subject ? $subject::class : null,
            'subject_id' => $subject && is_numeric($subject->getKey()) ? (int) $subject->getKey() : null,
            'subject_label' => $subjectLabel !== null ? Str::limit(trim($subjectLabel), 180, '...') : null,
            'method' => $req instanceof Request ? strtoupper($req->method()) : null,
            'route_name' => $req instanceof Request ? $req->route()?->getName() : null,
            'ip_address' => $req instanceof Request ? $req->ip() : null,
            'before_state' => $sanitizedBefore,
            'after_state' => $sanitizedAfter,
            'undo_handler' => $undoHandler,
            'undo_payload' => $undoPayload,
            'is_undoable' => filled($undoHandler),
        ]);
    }

    public static function wasLoggedForRequest(?Request $request = null): bool
    {
        $req = $request ?? (app()->bound('request') ? request() : null);

        return $req instanceof Request && (bool) $req->attributes->get(self::REQUEST_LOGGED_ATTRIBUTE, false);
    }

    /** Copy a stored file to an archive location before destructive deletion so IT Admin can restore it. */
    public static function archiveFile(?string $disk, ?string $path): ?array
    {
        if (! filled($disk) || ! filled($path)) {
            return null;
        }

        try {
            $storage = Storage::disk($disk);
            if (! $storage->exists($path)) {
                return null;
            }
            $ext = pathinfo($path, PATHINFO_EXTENSION);
            $archivePath = 'admin-activity-undo/'.now()->format('Y/m').'/'.Str::uuid().($ext !== '' ? '.'.$ext : '');
            $contents = $storage->get($path);
            if ($contents === null) {
                return null;
            }
            $storage->put($archivePath, $contents);

            return [
                'disk' => $disk,
                'original_path' => $path,
                'archive_path' => $archivePath,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Restore a previously archived file back to its original path. */
    public static function restoreArchivedFile(?array $archive): bool
    {
        if (! is_array($archive) || empty($archive['disk']) || empty($archive['original_path']) || empty($archive['archive_path'])) {
            return false;
        }

        try {
            $storage = Storage::disk((string) $archive['disk']);
            if ($storage->exists((string) $archive['original_path'])) {
                return true;
            }
            if (! $storage->exists((string) $archive['archive_path'])) {
                return false;
            }
            $contents = $storage->get((string) $archive['archive_path']);
            if ($contents === null) {
                return false;
            }

            return (bool) $storage->put((string) $archive['original_path'], $contents);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Remove secret keys from logged before/after payloads. */
    private static function sanitize(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }

        $hidden = ['password', 'current_password', 'password_confirmation', 'remember_token', '_token', '_method'];
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), $hidden, true)) {
                $clean[$key] = '[redacted]';

                continue;
            }
            if (is_array($value)) {
                $clean[$key] = self::sanitize($value);
            } elseif ($value instanceof UploadedFile) {
                $clean[$key] = [
                    'file' => $value->getClientOriginalName(),
                    'size' => $value->isValid() ? $value->getSize() : null,
                ];
            } elseif ($value instanceof \SplFileInfo) {
                $clean[$key] = $value->getFilename();
            } elseif ($value instanceof \DateTimeInterface) {
                $clean[$key] = $value->format('Y-m-d H:i:s');
            } elseif ($value instanceof \BackedEnum) {
                $clean[$key] = $value->value;
            } elseif ($value instanceof \UnitEnum) {
                $clean[$key] = $value->name;
            } elseif ($value instanceof \JsonSerializable) {
                $serialized = $value->jsonSerialize();
                $clean[$key] = is_array($serialized) ? self::sanitize($serialized) : $serialized;
            } elseif ($value instanceof \Stringable) {
                $clean[$key] = (string) $value;
            } elseif (is_resource($value) || is_object($value)) {
                $clean[$key] = '['.get_debug_type($value).']';
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
