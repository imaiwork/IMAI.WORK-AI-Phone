<?php

namespace app\common\service\customMix;

use app\common\service\UploadService;

/**
 * 阿里云口播会把成片剪短：用原素材 URL + 贴纸重合成整段；口播 + 模板 BGM 全程。
 */
class CustomMixOutputExtend
{
    public static function probeHttpDuration(string $url): ?float
    {
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return null;
        }
        $probe = 'ffprobe';
        foreach (['ffprobe', 'ffprobe6'] as $c) {
            if (trim((string)shell_exec(escapeshellcmd($c) . ' -version 2>&1')) !== '') {
                $probe = $c;
                break;
            }
        }
        $cmd = sprintf(
            '%s -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 %s 2>/dev/null',
            escapeshellcmd($probe),
            escapeshellarg($url)
        );
        $raw = trim((string)shell_exec($cmd));
        return $raw !== '' && is_numeric($raw) ? (float)$raw : null;
    }

    public static function remuxWithMaterial(
        string $shortUrl,
        string $materialUrl,
        string $stickerUrl,
        int $targetSec,
        string $saveName,
        string $bgmUrl = '',
        float $bgmVolume = 0.2
    ): ?string {
        $targetSec = max(1, $targetSec);
        $bin = self::ffmpegBin();
        if ($bin === '' || $materialUrl === '' || $stickerUrl === '') {
            return null;
        }
        $bgmVolume = max(0.0, min(1.0, $bgmVolume));
        $out = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cm_out_' . md5($saveName . (string)microtime(true)) . '.mp4';
        $hasShort = $shortUrl !== '' && preg_match('#^https?://#i', $shortUrl);
        $hasBgm = $bgmUrl !== '' && preg_match('#^https?://#i', $bgmUrl);
        $cmd = self::buildFfmpegCommand($bin, $materialUrl, $stickerUrl, $hasShort ? $shortUrl : '', $hasBgm ? $bgmUrl : '', $hasShort, $hasBgm, $targetSec, $bgmVolume, $out);
        if ($cmd === '') {
            return null;
        }
        $log = shell_exec($cmd);
        try {
            if (!is_file($out) || filesize($out) < 2048) {
                \think\facade\Log::write('自定义混剪 ffmpeg 重合成失败: ' . mb_substr((string)$log, 0, 1200));
                return null;
            }
            $relative = 'uploads/video/' . date('Ymd') . '/' . preg_replace('/[^\w\-]/', '', $saveName) . '_full.mp4';
            $up = UploadService::uploadFileToOSS($out, $relative);
            if (empty($up['result']) || empty($up['url'])) {
                return null;
            }
            return (string)$up['url'];
        } finally {
            @is_file($out) && @unlink($out);
        }
    }

    public static function padToSeconds(string $sourceUrl, int $targetSec, string $saveName): ?string
    {
        return null;
    }

    private static function buildFfmpegCommand(
        string $bin,
        string $mat,
        string $stk,
        string $shortUrl,
        string $bgmUrl,
        bool $hasShort,
        bool $hasBgm,
        int $targetSec,
        float $bgmVolume,
        string $out
    ): string {
        $w = 1080;
        $h = 1920;
        $t = (string)$targetSec;
        $vol = round($bgmVolume, 3);
        $fc = "[0:v]scale={$w}:{$h}:force_original_aspect_ratio=decrease,pad={$w}:{$h}:(ow-iw)/2:(oh-ih)/2,setsar=1,trim=0:{$t},setpts=PTS-STARTPTS[bg];";
        $fc .= "[1:v]scale={$w}:{$h}[stk];[bg][stk]overlay=0:0:format=auto:shortest=0[v]";
        $base = escapeshellcmd($bin) . ' -y -threads 1 -nostdin';
        if ($hasShort && $hasBgm) {
            $fc .= ";[2:a]atrim=0:{$t},asetpts=PTS-STARTPTS,apad=whole_dur={$t}[vox];";
            $fc .= "[3:a]volume={$vol},atrim=0:{$t},asetpts=PTS-STARTPTS[mbgm];";
            $fc .= '[vox][mbgm]amix=inputs=2:duration=longest:dropout_transition=0[a]';
            return sprintf(
                '%s -i %s -i %s -i %s -stream_loop 4 -i %s -filter_complex %s -map "[v]" -map "[a]" -t %d -c:v libx264 -preset ultrafast -crf 26 -c:a aac -b:a 128k -movflags +faststart %s 2>&1',
                $base,
                escapeshellarg($mat),
                escapeshellarg($stk),
                escapeshellarg($shortUrl),
                escapeshellarg($bgmUrl),
                escapeshellarg($fc),
                $targetSec,
                escapeshellarg($out)
            );
        }
        if ($hasShort) {
            $fc .= ";[2:a]atrim=0:{$t},asetpts=PTS-STARTPTS,apad=whole_dur={$t}[a]";
            return sprintf(
                '%s -i %s -i %s -i %s -filter_complex %s -map "[v]" -map "[a]" -t %d -c:v libx264 -preset ultrafast -crf 26 -c:a aac -b:a 128k -movflags +faststart %s 2>&1',
                $base,
                escapeshellarg($mat),
                escapeshellarg($stk),
                escapeshellarg($shortUrl),
                escapeshellarg($fc),
                $targetSec,
                escapeshellarg($out)
            );
        }
        if ($hasBgm) {
            $fc .= ";[2:a]volume={$vol},atrim=0:{$t},asetpts=PTS-STARTPTS[a]";
            return sprintf(
                '%s -i %s -i %s -stream_loop 4 -i %s -filter_complex %s -map "[v]" -map "[a]" -t %d -c:v libx264 -preset ultrafast -crf 26 -c:a aac -b:a 128k -movflags +faststart %s 2>&1',
                $base,
                escapeshellarg($mat),
                escapeshellarg($stk),
                escapeshellarg($bgmUrl),
                escapeshellarg($fc),
                $targetSec,
                escapeshellarg($out)
            );
        }
        return sprintf(
            '%s -i %s -i %s -filter_complex %s -map "[v]" -an -t %d -c:v libx264 -preset ultrafast -crf 26 -movflags +faststart %s 2>&1',
            $base,
            escapeshellarg($mat),
            escapeshellarg($stk),
            escapeshellarg($fc),
            $targetSec,
            escapeshellarg($out)
        );
    }

    private static function ffmpegBin(): string
    {
        foreach (['ffmpeg6', 'ffmpeg'] as $bin) {
            $v = shell_exec(escapeshellcmd($bin) . ' -version 2>&1');
            if (is_string($v) && stripos($v, 'ffmpeg') !== false) {
                return $bin;
            }
        }
        return '';
    }
}