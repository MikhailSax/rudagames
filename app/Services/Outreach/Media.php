<?php

namespace App\Services\Outreach;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Process\Process;

class Media
{
    public static function limit(): int
    {
        return min(10240, ...array_map(fn ($v) => ini_parse_quantity(ini_get($v)) > 0 ? (int) (ini_parse_quantity(ini_get($v)) / 1024) : 10240, ['upload_max_filesize', 'post_max_size']));
    }

    public static function path(string $id): string
    {
        if ($id === '') {
            throw new InvalidArgumentException('Добавьте файл');
        }
        if (! preg_match('/^[a-f0-9-]{36}\.(jpg|png|mp4)$/D', $id)) {
            throw new InvalidArgumentException('Неверное вложение');
        }

        return 'outreach/'.$id;
    }

    public static function check(string $id, string $type): string
    {
        $path = self::path($id);
        if (($type === 'video') !== str_ends_with($id, '.mp4') || ! Storage::disk('local')->exists($path) || Storage::disk('local')->size($path) > self::limit() * 1024) {
            throw new InvalidArgumentException('Файл недоступен или превышен лимит');
        }

        return $path;
    }

    public static function upload(UploadedFile $file, string $type): array
    {
        $video = $type === 'video';
        $ext = match ($file->getMimeType()) {
            'image/jpeg' => 'jpg','image/png' => 'png','video/mp4' => 'mp4',default => null
        };
        if (! $ext || $video !== ($ext === 'mp4') || $file->getSize() > self::limit() * 1024) {
            throw new InvalidArgumentException('Проверьте тип и размер файла');
        }
        $duration = null;
        if ($video) {
            $probe = new Process([config('outreach.ffprobe'), '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=codec_name,width,height:format=duration', '-of', 'json', $file->getRealPath()]);
            $probe->run();
            $data = json_decode($probe->getOutput(), true);
            $duration = (float) ($data['format']['duration'] ?? 0);
            if (! $probe->isSuccessful() || ($data['streams'][0]['codec_name'] ?? '') !== 'h264' || $duration <= 0 || $duration > 300 || max($data['streams'][0]['width'], $data['streams'][0]['height']) > 1920) {
                throw new InvalidArgumentException('Нужен исправный MP4 H.264 до 5 минут и 1920 пикселей. Проверьте FFprobe.');
            }
            $decode = new Process([config('outreach.ffmpeg'), '-nostdin', '-v', 'error', '-xerror', '-threads', '2', '-i', $file->getRealPath(), '-f', 'null', '-']);
            $decode->run();
            if (! $decode->isSuccessful()) {
                throw new InvalidArgumentException('Повреждённое видео или недоступен FFmpeg');
            }
        } else {
            $size = @getimagesize($file->getRealPath());
            if (! $size || min($size[0], $size[1]) < 1 || $size[0] * $size[1] > 12000000 || max($size[0], $size[1]) > 20 * min($size[0], $size[1]) || ! @imagecreatefromstring($file->get())) {
                throw new InvalidArgumentException('Повреждённое изображение или больше 12 Мп, пропорции до 20:1');
            }
        }
        $id = Str::uuid().'.'.$ext;
        if (! $file->storeAs('outreach', $id, 'local')) {
            throw new InvalidArgumentException('Ошибка сохранения');
        }

        return ['file' => $id, 'original' => $id, 'duration' => $duration, 'start' => 0, 'end' => $duration];
    }

    public static function clip(string $original, float $start, float $end, float $duration): string
    {
        $disk = Storage::disk('local');
        $source = $disk->path(self::check($original, 'video'));
        $probe = new Process([config('outreach.ffprobe'), '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $source]);
        $probe->run();
        if ($start < 0 || $start >= $end || $end > min($duration, (float) $probe->getOutput())) {
            throw new InvalidArgumentException('Проверьте границы фрагмента');
        }
        $id = Str::uuid().'.mp4';
        $process = new Process([config('outreach.ffmpeg'), '-nostdin', '-v', 'error', '-ss', (string) $start, '-i', $source, '-t', (string) ($end - $start), '-map', '0:v:0', '-map', '0:a?', '-c:v', 'libx264', '-preset', 'veryfast', '-threads', '2', '-c:a', 'aac', '-movflags', '+faststart', $disk->path(self::path($id))]);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new InvalidArgumentException('Не удалось подготовить фрагмент. Проверьте FFmpeg');
        }
        self::check($id,'video');

        return $id;
    }
}
