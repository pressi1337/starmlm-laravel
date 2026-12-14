<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Compresses a freshly uploaded video AFTER the upload response is sent.
 *
 * Dispatched with dispatchAfterResponse() from VideoUploadController, so it
 * runs in the same PHP process once the client already has its reply — no
 * queue worker required, and the admin's upload no longer waits on ffmpeg.
 * If an encode is ever missed, `php artisan videos:compress` catches it up.
 */
class CompressUploadedVideo implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $timeout = 7200;

    public function __construct(public string $path)
    {
    }

    public function handle(): void
    {
        @set_time_limit(0);
        @ignore_user_abort(true);

        self::compressInPlace($this->path);
    }

    /**
     * Re-encode a just-merged video in place (720p H.264, AAC, faststart).
     *
     * Deliberately defensive — an upload must never fail because of this:
     *   • no ffmpeg on the server  -> keep the original, report why;
     *   • encode fails / output looks broken -> keep the original;
     *   • result isn't smaller (already compressed) -> keep the original.
     * The filename never changes, so nothing downstream has to know.
     */
    public static function compressInPlace(string $path): array
    {
        $result = [
            'applied'     => false,
            'reason'      => null,
            'original_mb' => null,
            'final_mb'    => null,
        ];

        try {
            $videoExt = ['mp4', 'mov', 'avi', 'mkv', 'webm', 'm4v', 'mpg', 'mpeg', '3gp'];
            if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $videoExt, true)) {
                $result['reason'] = 'not_a_video';
                return $result;
            }

            $originalSize = @filesize($path) ?: 0;
            if ($originalSize <= 0) {
                $result['reason'] = 'empty_file';
                return $result;
            }
            $result['original_mb'] = round($originalSize / 1048576, 1);

            // "ffmpeg" when it's on the system PATH; an absolute path can be
            // set via FFMPEG_PATH for hosts where you can't install packages.
            $ffmpeg = config('services.ffmpeg.path', 'ffmpeg');
            // Clamped to sane bounds so a bad .env value can't wreck output.
            $crf = max(18, min(32, (int) config('services.ffmpeg.crf', 24)));
            $height = max(360, min(1080, (int) config('services.ffmpeg.height', 720)));

            $probe = new Process([$ffmpeg, '-version']);
            $probe->setTimeout(20);
            $probe->run();
            if (!$probe->isSuccessful()) {
                $result['reason'] = 'ffmpeg_not_installed';
                return $result;
            }

            $tmp = $path . '.compressed.mp4';
            @unlink($tmp);

            $process = new Process([
                $ffmpeg, '-y',
                '-i', $path,
                // Cap height at 720p; min() keeps smaller videos from being
                // upscaled. The comma is escaped for ffmpeg's filter parser.
                '-vf', 'scale=-2:min(' . $height . '\,ih)',
                '-c:v', 'libx264',
                '-crf', (string) $crf,
                // "fast" keeps the admin's upload wait reasonable; the size
                // difference vs "medium" is only a few percent.
                '-preset', 'fast',
                '-c:a', 'aac',
                '-b:a', '96k',
                // Index at the front so playback starts without fetching the
                // whole file — a large part of the data saving.
                '-movflags', '+faststart',
                $tmp,
            ]);
            $process->setTimeout(7200);
            $process->run();

            $newSize = is_file($tmp) ? (@filesize($tmp) ?: 0) : 0;

            if (!$process->isSuccessful() || $newSize < 10240) {
                @unlink($tmp);
                Log::warning('Video compression failed; original kept', [
                    'file'  => basename($path),
                    'error' => substr($process->getErrorOutput(), -500),
                ]);
                $result['reason'] = 'encode_failed';
                return $result;
            }

            if ($newSize >= $originalSize) {
                @unlink($tmp);
                $result['reason'] = 'already_optimised';
                $result['final_mb'] = $result['original_mb'];
                return $result;
            }

            // Encoding now runs after the response, so the admin may have
            // removed the video meanwhile — don't resurrect it.
            if (!is_file($path)) {
                @unlink($tmp);
                $result['reason'] = 'deleted_during_encode';
                return $result;
            }

            if (!@rename($tmp, $path)) {
                @unlink($tmp);
                $result['reason'] = 'replace_failed';
                return $result;
            }

            $result['applied'] = true;
            $result['final_mb'] = round($newSize / 1048576, 1);
            $result['reason'] = 'compressed';

            Log::info('Video compressed on upload', [
                'file' => basename($path),
                'from' => $result['original_mb'] . ' MB',
                'to'   => $result['final_mb'] . ' MB',
            ]);

            return $result;
        } catch (\Throwable $e) {
            Log::error('Video compression error; original kept', [
                'file'  => basename($path),
                'error' => $e->getMessage(),
            ]);
            $result['reason'] = 'error';
            return $result;
        }
    }
}
