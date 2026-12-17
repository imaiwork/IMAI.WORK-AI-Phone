<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use app\common\service\aiPersona\XhsNoteImageUrlHelper;

$heif = 'https://sns.example.com/x?imageView2/2/w/1440/format/heif/q/45';
$expanded = XhsNoteImageUrlHelper::expandRasterDownloadCandidates($heif);

assert(count($expanded) === 3, 'heif should yield jpg + webp + original');
assert(str_contains($expanded[0], 'format/jpg'), 'jpg variant first');
assert(str_contains($expanded[1], 'format/webp'), 'webp variant second');
assert($expanded[2] === $heif, 'original last');

$jpegOnly = XhsNoteImageUrlHelper::expandRasterDownloadCandidates('https://sns.example.com/a/format/jpg/b');
assert($jpegOnly === ['https://sns.example.com/a/format/jpg/b'], 'non-heif unchanged');

$merged = XhsNoteImageUrlHelper::mergeDownloadCandidates([$heif, $heif]);
assert(count($merged) === 3, 'dedupe merge');

echo "xhs_note_image_url_helper: ok\n";