<?php

namespace app\common\service;

/** Validate the entire mini-program archive before replacing any existing code. */
class MnpCodeArchiveService
{
    private const MAX_ENTRIES = 20000;
    private const MAX_FILE_BYTES = 33554432;
    private const MAX_TOTAL_BYTES = 209715200;
    private const MAX_ZIP_BYTES = 67108864;
    private const EXTENSIONS = [
        'js', 'mjs', 'cjs', 'json', 'wxml', 'wxss', 'wxs', 'html', 'css', 'map',
        'ts', 'vue', 'uvue', 'nvue', 'uts', 'scss', 'sass', 'less', 'yaml', 'yml',
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico', 'bmp', 'avif',
        'ttf', 'woff', 'woff2', 'otf', 'eot', 'mp3', 'wav', 'ogg', 'm4a',
        'aac', 'mp4', 'webm', 'wasm', 'bin', 'txt', 'md', 'pdf',
    ];

    /** Check existing ancestors too: a symlink in the workspace must not redirect writes. */
    public static function assertWorkspace(string $path): void
    {
        if ($path === '' || $path[0] !== '/' || strpos($path, "\0") !== false) {
            throw new \RuntimeException('小程序工作区路径无效');
        }
        $current = '';
        foreach (explode('/', trim($path, '/')) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new \RuntimeException('小程序工作区路径无效');
            }
            $current .= '/' . $part;
            if (is_link($current) || (file_exists($current) && !is_dir($current))) {
                throw new \RuntimeException('小程序工作区不能包含符号链接或文件');
            }
        }
    }

    public static function replace(string $archivePath, string $workspace): void
    {
        $workspace = rtrim($workspace, '/');
        self::assertWorkspace($workspace);
        if (!is_dir($workspace) || is_link($archivePath) || !is_file($archivePath)
            || filesize($archivePath) > self::MAX_ZIP_BYTES) {
            throw new \RuntimeException('小程序压缩包或工作区无效，压缩包不能超过64MB');
        }
        $lockPath = $workspace . '/.mnp-upload.lock';
        if (is_link($lockPath)) {
            throw new \RuntimeException('小程序上传锁路径无效');
        }
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new \RuntimeException('无法创建小程序上传锁');
        }
        $zip = new \ZipArchive();
        $opened = false;
        $stage = null;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new \RuntimeException('小程序代码正在上传，请稍后重试');
            }
            if ($zip->open($archivePath, \ZipArchive::CHECKCONS) !== true) {
                throw new \RuntimeException('无法打开ZIP文件');
            }
            $opened = true;
            $entries = self::validate($zip);
            $stage = $workspace . '/.mnp-stage-' . bin2hex(random_bytes(12));
            if (!mkdir($stage, 0700)) {
                throw new \RuntimeException('无法创建小程序临时目录');
            }
            foreach ($entries as $entry) {
                [$index, $path, $directory, $size] = $entry;
                $dest = $stage . '/' . $path;
                if ($directory) {
                    self::mkdir($dest);
                    continue;
                }
                self::mkdir(dirname($dest));
                $input = $zip->getStream($zip->getNameIndex($index));
                if ($input === false) {
                    throw new \RuntimeException('无法读取ZIP文件内容');
                }
                $output = null;
                try {
                    $output = fopen($dest, 'xb');
                    if ($output === false) {
                        throw new \RuntimeException('无法写入小程序文件');
                    }
                    // The extra byte detects a forged uncompressed size without unbounded extraction.
                    $copied = stream_copy_to_stream($input, $output, $size + 1);
                    if ($copied !== $size) {
                        throw new \RuntimeException('ZIP文件大小与声明不一致');
                    }
                    chmod($dest, 0644);
                } finally {
                    fclose($input);
                    if (is_resource($output)) fclose($output);
                }
            }
            $target = $workspace . '/mp-weixin';
            self::assertWorkspace($target);
            $previous = $workspace . '/.mnp-previous-' . bin2hex(random_bytes(12));
            $hadPrevious = is_dir($target);
            if ($hadPrevious && !rename($target, $previous)) {
                throw new \RuntimeException('无法备份原小程序代码');
            }
            if (!rename($stage, $target)) {
                if ($hadPrevious && !rename($previous, $target)) {
                    throw new \RuntimeException('替换失败，原代码保留在工作区备份目录');
                }
                throw new \RuntimeException('无法替换小程序代码');
            }
            $stage = null;
            chmod($target, 0755);
            if ($hadPrevious) self::removeTree($previous);
        } finally {
            if ($opened) $zip->close();
            if ($stage !== null) self::removeTree($stage);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function validate(\ZipArchive $zip): array
    {
        if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
            throw new \RuntimeException('ZIP文件数量无效或超过20000个');
        }
        $entries = [];
        $paths = [];
        $total = 0;
        $hasApp = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = $zip->getNameIndex($i);
            if ($stat === false || $name === false || $name === '' || strlen($name) > 1024
                || preg_match('/[\x00-\x1f\x7f\\\\:]/', $name) || $name[0] === '/') {
                throw new \RuntimeException('ZIP包含不安全的文件路径');
            }
            $directory = substr($name, -1) === '/';
            $parts = explode('/', $directory ? substr($name, 0, -1) : $name);
            foreach ($parts as $part) {
                if ($part === '' || $part === '.' || $part === '..' || rtrim($part, " .") !== $part) {
                    throw new \RuntimeException('ZIP包含越界或不规范的文件路径');
                }
            }
            $opsys = $attributes = 0;
            if (!$zip->getExternalAttributesIndex($i, $opsys, $attributes)) {
                throw new \RuntimeException('无法读取ZIP文件属性');
            }
            $type = ($attributes >> 16) & 0170000;
            if ($opsys === \ZipArchive::OPSYS_UNIX && $type !== 0
                && $type !== ($directory ? 0040000 : 0100000)) {
                throw new \RuntimeException('ZIP不允许符号链接或特殊文件');
            }
            // Finder metadata is never deployed, but its paths and attributes were still checked.
            if ($parts[0] === '__MACOSX' || end($parts) === '.DS_Store') continue;
            if ($parts[0] === 'mp-weixin') array_shift($parts);
            if (!$parts) {
                if ($directory) continue;
                throw new \RuntimeException('ZIP根目录无效');
            }
            foreach ($parts as $part) {
                if ($part[0] === '.') {
                    throw new \RuntimeException('ZIP不允许隐藏配置文件');
                }
            }
            $path = implode('/', $parts);
            $key = strtolower($path);
            if (isset($paths[$key])) {
                throw new \RuntimeException('ZIP包含重复文件路径');
            }
            $paths[$key] = $directory;
            if (!$directory && (preg_match('/\.(?:php[0-9]*|phtml|pht|phar|cgi|pl|py|sh|exe|dll|so)(?:\.|$)/i', basename($path))
                || !in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EXTENSIONS, true))) {
                throw new \RuntimeException('ZIP包含不允许的小程序文件类型');
            }
            $size = (int)$stat['size'];
            $total += $size;
            if ($size < 0 || $size > self::MAX_FILE_BYTES || $total > self::MAX_TOTAL_BYTES) {
                throw new \RuntimeException('ZIP解压后大小超限');
            }
            if (!$directory && $path === 'app.json') $hasApp = true;
            $entries[] = [$i, $path, $directory, $size];
        }
        foreach ($paths as $path => $directory) {
            $parent = dirname($path);
            while ($parent !== '.') {
                if (array_key_exists($parent, $paths) && !$paths[$parent]) {
                    throw new \RuntimeException('ZIP文件与目录路径冲突');
                }
                $parent = dirname($parent);
            }
        }
        if (!$hasApp) {
            throw new \RuntimeException('压缩包缺少小程序根目录app.json');
        }
        return $entries;
    }

    private static function mkdir(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0755, true) && !is_dir($path)) {
            throw new \RuntimeException('无法创建小程序目录');
        }
    }

    /** Never follow symlinks when removing staging or old project directories. */
    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $item) {
                self::removeTree($item->getPathname());
            }
            rmdir($path);
        }
    }
}
