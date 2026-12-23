<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class SelfAttendanceEvidence
{
    public const SESSION_KEY = 'employee_self_attendance_capture';

    public function issue(User $user, Employee $employee, array $input): array
    {
        return [
            'token' => bin2hex(random_bytes(32)),
            'user_id' => (int) $user->id,
            'employee_id' => (int) $employee->id,
            'company_id' => (int) $employee->company_id,
            'direction' => $input['direction'],
            'attendance_date' => $input['attendance_date'],
            'shift_id' => (int) $input['shift_id'],
            'expires_at' => CarbonImmutable::now('UTC')->timestamp + (int) config('employee-self-attendance.challenge_seconds', 180),
        ];
    }

    public function assertChallenge(?array $challenge, User $user, Employee $employee, array $input): void
    {
        if (!$challenge || !hash_equals((string) ($challenge['token'] ?? ''), (string) ($input['capture_token'] ?? ''))
            || ($challenge['expires_at'] ?? 0) <= CarbonImmutable::now('UTC')->timestamp
            || ($challenge['user_id'] ?? null) !== (int) $user->id
            || ($challenge['employee_id'] ?? null) !== (int) $employee->id
            || ($challenge['company_id'] ?? null) !== (int) $employee->company_id
            || ($challenge['direction'] ?? null) !== $input['direction']
            || ($challenge['attendance_date'] ?? null) !== $input['attendance_date']
            || ($challenge['shift_id'] ?? null) !== (int) $input['shift_id']
        ) {
            throw ValidationException::withMessages(['selfie' => 'This capture session expired or changed. Open attendance again and take a fresh selfie and location.']);
        }
    }

    /** Decode and re-encode; never save the original or client filename/metadata. */
    public function compress(UploadedFile $file): string
    {
        if (!extension_loaded('gd') || !function_exists('imagecreatefromjpeg')) {
            throw ValidationException::withMessages(['selfie' => 'The server requires the PHP GD extension. Contact your administrator.']);
        }
        $info = @getimagesize($file->getPathname());
        if (!$info || $info[2] !== IMAGETYPE_JPEG || $info[0] < 160 || $info[1] < 160
            || $info[0] > 1280 || $info[1] > 1280 || $file->getSize() > 524288) {
            throw ValidationException::withMessages(['selfie' => 'Invalid camera image. Take another selfie (JPEG, maximum 1280 pixels and 512 KiB upload).']);
        }
        $source = @imagecreatefromjpeg($file->getPathname());
        if (!$source) {
            throw ValidationException::withMessages(['selfie' => 'The JPEG could not be decoded. Take another selfie.']);
        }
        try {
            $target = (int) config('employee-self-attendance.max_selfie_bytes', 102400);
            $maxEdge = min(640, max(320, (int) config('employee-self-attendance.max_edge', 640)));
            foreach (array_unique([$maxEdge, min(480, $maxEdge), min(320, $maxEdge)]) as $edge) {
                $scale = min(1, $edge / max($info[0], $info[1]));
                $w = max(1, (int) round($info[0] * $scale));
                $h = max(1, (int) round($info[1] * $scale));
                if ($w < 160 || $h < 160) {
                    continue;
                }
                $image = imagecreatetruecolor($w, $h);
                if (!$image) {
                    break;
                }
                try {
                    if (!imagecopyresampled($image, $source, 0, 0, 0, 0, $w, $h, $info[0], $info[1])) {
                        continue;
                    }
                    foreach ([82, 72, 62, 52, 42] as $quality) {
                        ob_start();
                        try {
                            $ok = imagejpeg($image, null, $quality);
                            $bytes = ob_get_contents();
                        } finally {
                            ob_end_clean();
                        }
                        if ($ok && is_string($bytes) && strlen($bytes) > 0 && strlen($bytes) <= $target) {
                            return $bytes;
                        }
                    }
                } finally {
                    imagedestroy($image);
                }
            }
        } finally {
            imagedestroy($source);
        }
        throw ValidationException::withMessages(['selfie' => 'Could not compress the camera image safely. Please retake it.']);
    }

    public function path(): string
    {
        return 'self-attendance/'.bin2hex(random_bytes(24)).'.jpg';
    }

    public function save(string $path, string $jpeg): void
    {
        if (!Storage::disk('local')->put($path, $jpeg, ['visibility' => 'private'])) {
            throw ValidationException::withMessages(['selfie' => 'Private image storage is unavailable. No punch was saved. Try again or contact HR.']);
        }
    }

    /** Failed submissions must not delete images referenced by a committed punch. */
    public function discardUnreferenced(string $path): void
    {
        try {
            if (!DB::table('employee_self_attendance_punches')->where('selfie_path', $path)->exists()) {
                Storage::disk('local')->delete($path);
            }
        } catch (\Throwable $error) {
            // If commit status is uncertain, preserve file for controlled later recovery.
            report($error);
        }
    }

    public function imageResponse(?string $path)
    {
        abort_unless(is_string($path) && preg_match('/\Aself-attendance\/[a-f0-9]{48}\.jpg\z/', $path), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);
        return $disk->response($path, 'attendance-selfie.jpg', [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
